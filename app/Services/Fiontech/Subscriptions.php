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
    public function request(string $email): ?int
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
        if (!$created && $record->mail_version === $version && (('active' === $record->status && $record->advertising_version === ConsentDocuments::version('advertising'))
            || ('pending' === $record->status && $record->expires_at > $now->toDateTimeString())
            || ('unsubscribed' === $record->status && $record->mail_consented_at > $now->copy()->subMinutes(5)->toDateTimeString()))) {
            return null;
        }
        $token = bin2hex(random_bytes(32));
        DB::table('fiontech_deliveries')->where('subscription_id', $record->id)->whereIn('status', ['pending', 'processing'])->update(['status' => 'cancelled']);
        DB::table('fiontech_subscriptions')->where('id', $record->id)->update([
            'email' => Crypt::encryptString($email), 'status' => 'pending', 'mail_version' => $version, 'mail_consented_at' => $now,
            'confirm_hash' => hash('sha256', $token), 'confirm_secret' => Crypt::encryptString($token),
            'expires_at' => $now->copy()->addHours(24), 'advertising_version' => null, 'advertising_consented_at' => null,
            'revoked_at' => null, 'unsubscribe_hash' => null, 'updated_at' => $now,
        ]);
        $this->recordEvent($record->id, 'mail-data', $version, 'accept');

        return DB::table('fiontech_deliveries')->insertGetId(['kind' => 'confirmation', 'subscription_id' => $record->id, 'available_at' => $now]);
    }

    public function confirm(string $token, string $version): ?string
    {
        return DB::transaction(function () use ($token, $version) {
            $record = DB::table('fiontech_subscriptions')->where('confirm_hash', hash('sha256', $token))->lockForUpdate()->first();
            if (!ConsentDocuments::enabled('subscription') || !$record || 'pending' !== $record->status || $record->expires_at <= now()->toDateTimeString()
                || $version !== ConsentDocuments::version('advertising') || $record->mail_version !== ConsentDocuments::version('mail-data')) {
                return null;
            }
            ConsentDocuments::archive('advertising');
            $unsubscribe = bin2hex(random_bytes(32));
            DB::table('fiontech_subscriptions')->where('id', $record->id)->update([
                'status' => 'active', 'advertising_version' => $version, 'advertising_consented_at' => now(),
                'confirm_hash' => null, 'confirm_secret' => null, 'expires_at' => null,
                'unsubscribe_hash' => hash('sha256', $unsubscribe), 'updated_at' => now(),
            ]);
            DB::table('fiontech_deliveries')->where('subscription_id', $record->id)->whereIn('status', ['pending', 'processing'])->update(['status' => 'cancelled']);
            $this->recordEvent($record->id, 'advertising', $version, 'accept');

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
                    'status' => 'unsubscribed', 'revoked_at' => now(), 'confirm_hash' => null, 'confirm_secret' => null, 'expires_at' => null, 'updated_at' => now(),
                ]);
                DB::table('fiontech_deliveries')->where('subscription_id', $record->id)->whereIn('status', ['pending', 'processing'])->update(['status' => 'cancelled']);
                $this->recordEvent($record->id, 'subscription', null, 'revoke');
            }

            return true;
        });
    }

    private function recordEvent(int $id, string $purpose, ?string $version, string $action): void
    {
        DB::table('fiontech_subscription_events')->insert([
            'subscription_id' => $id, 'purpose' => $purpose, 'version' => $version, 'action' => $action, 'occurred_at' => now(),
        ]);
    }
}
