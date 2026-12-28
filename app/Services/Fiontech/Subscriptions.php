<?php

namespace App\Services\Fiontech;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class Subscriptions
{
    public static function emailHash(string $email): string
    {
        return hash_hmac('sha256', mb_strtolower(trim($email)), config('app.key'));
    }

    // Called inside the contact intake transaction.
    public function request(string $email, bool $test = false): ?int
    {
        if (!ConsentDocuments::enabled('subscription')) {
            return null;
        }
        $hash = self::emailHash($email);
        $now = now();
        $version = ConsentDocuments::archive('mail-data');
        $created = DB::table('fiontech_subscriptions')->insertOrIgnore([
            'email_hash' => $hash, 'email' => Crypt::encryptString($email), 'status' => 'pending',
            'mail_version' => $version, 'mail_consented_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $record = DB::table('fiontech_subscriptions')->where('email_hash', $hash)->lockForUpdate()->first();
        if ($test && !$created && !in_array($record->status, ['expired', 'unsubscribed'], true)) {
            return null;
        }
        if (!$created && $record->mail_version === $version && (('active' === $record->status && $record->advertising_version === ConsentDocuments::version('advertising'))
            || ('pending' === $record->status && !$this->expired($record))
            || ('unsubscribed' === $record->status && $record->mail_consented_at > $now->copy()->subMinutes(5)->toDateTimeString()))) {
            return null;
        }
        $token = bin2hex(random_bytes(32));
        DB::table('fiontech_deliveries')->where('subscription_id', $record->id)->whereIn('status', ['pending', 'processing'])->update(['status' => 'cancelled', 'secret' => null]);
        DB::table('fiontech_subscriptions')->where('id', $record->id)->update([
            'email' => Crypt::encryptString($email), 'status' => 'pending', 'mail_version' => $version, 'mail_consented_at' => $now,
            'confirm_hash' => hash('sha256', $token), 'confirm_secret' => Crypt::encryptString($token),
            'expires_at' => null, 'advertising_version' => null, 'advertising_consented_at' => null,
            'revoked_at' => null, 'unsubscribe_hash' => null, 'updated_at' => $now,
        ]);
        $this->recordEvent($record->id, 'mail-data', $version, 'accept');

        return DB::table('fiontech_deliveries')->insertGetId(['kind' => $test ? 'test-confirmation' : 'confirmation', 'subscription_id' => $record->id, 'available_at' => $now]);
    }

    public function status(string $token, string $action): ?object
    {
        $column = 'confirm' === $action ? 'confirm_hash' : 'unsubscribe_hash';
        $record = DB::table('fiontech_subscriptions')->where($column, hash('sha256', $token))->first();
        if (!$record || ('pending' === $record->status && ($this->expired($record) || !ConsentDocuments::enabled('subscription')))) {
            return null;
        }

        return $record;
    }

    public function confirm(string $token, string $version, ?string $mailVersion = null): ?string
    {
        return DB::transaction(function () use ($token, $version, $mailVersion) {
            $record = DB::table('fiontech_subscriptions')->where('confirm_hash', hash('sha256', $token))->lockForUpdate()->first();
            if (!ConsentDocuments::enabled('subscription') || !$record || !in_array($record->status, ['pending', 'unsubscribed'], true)
                || $this->expired($record) || $version !== ConsentDocuments::version('advertising')) {
                return null;
            }
            $renew = 'unsubscribed' === $record->status || $record->mail_version !== ConsentDocuments::version('mail-data');
            if ($renew && $mailVersion !== ConsentDocuments::version('mail-data')) {
                return null;
            }
            if ($renew) {
                $this->recordEvent($record->id, 'mail-data', ConsentDocuments::archive('mail-data'), 'accept');
            }
            ConsentDocuments::archive('advertising');
            $unsubscribe = bin2hex(random_bytes(32));
            DB::table('fiontech_subscriptions')->where('id', $record->id)->update([
                'mail_version' => ConsentDocuments::version('mail-data'), 'mail_consented_at' => $renew ? now() : $record->mail_consented_at,
                'revoked_at' => null, 'status' => 'active', 'advertising_version' => $version, 'advertising_consented_at' => now(),
                'confirm_secret' => null, 'expires_at' => null,
                'unsubscribe_hash' => hash('sha256', $unsubscribe), 'updated_at' => now(),
            ]);
            DB::table('fiontech_deliveries')->where('subscription_id', $record->id)->whereIn('status', ['pending', 'processing'])->update(['status' => 'cancelled', 'secret' => null]);
            $this->recordEvent($record->id, 'advertising', $version, 'accept');

            $test = DB::table('fiontech_deliveries')->where('subscription_id', $record->id)
                ->whereIn('kind', ['confirmation', 'test-confirmation'])->latest('id')->value('kind')
            ;
            if ('test-confirmation' === $test) {
                $id = DB::table('fiontech_deliveries')->insertGetId([
                    'kind' => 'test-news', 'subscription_id' => $record->id, 'available_at' => now(),
                    'secret' => Crypt::encryptString($unsubscribe),
                ]);
                DB::afterCommit(fn () => ContactIntake::dispatch($id));
            }

            return $unsubscribe;
        });
    }

    public function unsubscribe(string $value, bool $byEmail = false): bool
    {
        return DB::transaction(function () use ($value, $byEmail) {
            $record = DB::table('fiontech_subscriptions')->where($byEmail ? 'email_hash' : 'unsubscribe_hash', $byEmail ? self::emailHash($value) : hash('sha256', $value))->lockForUpdate()->first();
            if (!$record) {
                return false;
            }
            if ('unsubscribed' !== $record->status) {
                DB::table('fiontech_subscriptions')->where('id', $record->id)->update([
                    'status' => 'unsubscribed', 'revoked_at' => now(), 'confirm_hash' => 'active' === $record->status ? $record->confirm_hash : null, 'confirm_secret' => null, 'expires_at' => null, 'updated_at' => now(),
                ]);
                DB::table('fiontech_deliveries')->where('subscription_id', $record->id)->whereIn('status', ['pending', 'processing'])->update(['status' => 'cancelled', 'secret' => null]);
                $this->recordEvent($record->id, 'subscription', null, 'revoke');
            }

            return true;
        });
    }

    private function expired(object $record): bool
    {
        // Only invitations issued before the open-ended consent have a deadline.
        return null !== $record->expires_at && $record->expires_at <= now()->toDateTimeString();
    }

    private function recordEvent(int $id, string $purpose, ?string $version, string $action): void
    {
        DB::table('fiontech_subscription_events')->insert([
            'subscription_id' => $id, 'purpose' => $purpose, 'version' => $version, 'action' => $action, 'occurred_at' => now(),
        ]);
    }
}
