<?php

namespace App\Services\Fiontech;

use Illuminate\Database\Query\Builder;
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
        if (!$created && ('active' === $record->status || ('pending' === $record->status && !$this->expired($record))
            || ('unsubscribed' === $record->status && $record->mail_consented_at > $now->copy()->subMinutes(5)->toDateTimeString()))) {
            return null;
        }
        $this->preserveUnsubscribeLinks($record);
        $token = bin2hex(random_bytes(32));
        DB::table('fiontech_deliveries')->where('subscription_id', $record->id)->whereIn('status', ['pending', 'processing'])->update(['status' => 'cancelled', 'secret' => null]);
        DB::table('fiontech_subscriptions')->where('id', $record->id)->update([
            'email' => Crypt::encryptString($email), 'status' => 'pending', 'mail_version' => $version, 'mail_consented_at' => $now,
            'confirm_hash' => hash('sha256', $token), 'confirm_secret' => Crypt::encryptString($token),
            'expires_at' => null, 'advertising_version' => null, 'advertising_consented_at' => null,
            'revoked_at' => null, 'mail_renewal' => null, 'unsubscribe_hash' => null, 'test_unsubscribe_hash' => null, 'updated_at' => $now,
        ]);
        $this->recordEvent($record->id, 'mail-data', $version, 'accept', $test ? 'artisan-test' : 'contact-form');

        return DB::table('fiontech_deliveries')->insertGetId(['kind' => $test ? 'test-confirmation' : 'confirmation', 'subscription_id' => $record->id, 'available_at' => $now]);
    }

    public function status(string $token, string $action): ?object
    {
        $record = 'confirm' === $action
            ? DB::table('fiontech_subscriptions')->where('confirm_hash', hash('sha256', $token))->first()
            : $this->unsubscribeQuery($token)->first();
        if (!$record || ('confirm' === $action && 'pending' === $record->status && ($this->expired($record) || !ConsentDocuments::enabled('subscription')))) {
            return null;
        }

        return $record;
    }

    public function confirmationStep(object $record): ?string
    {
        if (!ConsentDocuments::enabled('subscription') || !in_array($record->status, ['pending', 'unsubscribed'], true) || $this->expired($record)) {
            return null;
        }

        return $record->mail_version !== ConsentDocuments::version('mail-data') || ('unsubscribed' === $record->status && !$record->mail_renewal)
            ? 'permission' : 'advertising';
    }

    public function renewalProof(object $record): ?string
    {
        if (!$record->mail_renewal) {
            return null;
        }

        return hash_hmac('sha256', 'fiontech-renew:'.$record->mail_renewal.':'.ConsentDocuments::version('advertising'), config('app.key'));
    }

    public function renew(string $token, string $mailVersion): bool
    {
        return DB::transaction(function () use ($token, $mailVersion) {
            $record = DB::table('fiontech_subscriptions')->where('confirm_hash', hash('sha256', $token))->lockForUpdate()->first();
            if (!$record || null === $this->confirmationStep($record) || $mailVersion !== ConsentDocuments::version('mail-data')) {
                return false;
            }
            if ('permission' === $this->confirmationStep($record)) {
                $version = ConsentDocuments::archive('mail-data');
                DB::table('fiontech_subscriptions')->where('id', $record->id)->update([
                    'mail_version' => $version, 'mail_consented_at' => now(), 'mail_renewal' => bin2hex(random_bytes(32)), 'updated_at' => now(),
                ]);
                $this->recordEvent($record->id, 'mail-data', $version, 'accept', 'confirmation-page');
            }

            return true;
        });
    }

    public function confirm(string $token, string $version, ?string $renewal = null): ?string
    {
        return DB::transaction(function () use ($token, $version, $renewal) {
            $record = DB::table('fiontech_subscriptions')->where('confirm_hash', hash('sha256', $token))->lockForUpdate()->first();
            if (!$record || 'advertising' !== $this->confirmationStep($record) || $version !== ConsentDocuments::version('advertising')) {
                return null;
            }
            $proof = $this->renewalProof($record);
            if (null !== $proof && !hash_equals($proof, $renewal ?? '')) {
                return null;
            }
            ConsentDocuments::archive('advertising');
            $this->preserveUnsubscribeLinks($record);
            $unsubscribe = bin2hex(random_bytes(32));
            DB::table('fiontech_subscriptions')->where('id', $record->id)->update([
                'mail_renewal' => null,
                'revoked_at' => null, 'status' => 'active', 'advertising_version' => $version, 'advertising_consented_at' => now(),
                'confirm_secret' => null, 'expires_at' => null,
                'unsubscribe_hash' => hash('sha256', $unsubscribe), 'test_unsubscribe_hash' => null, 'updated_at' => now(),
            ]);
            DB::table('fiontech_deliveries')->where('subscription_id', $record->id)->whereIn('status', ['pending', 'processing'])->update(['status' => 'cancelled', 'secret' => null]);
            $this->recordEvent($record->id, 'advertising', $version, 'accept', 'confirmation-page');

            if ($this->isTestSubscription($record->id)) {
                NewsDigest::enqueue($record->id, $unsubscribe);
            }

            return $unsubscribe;
        });
    }

    public function sendTestNews(string $email): ?int
    {
        return DB::transaction(function () use ($email) {
            $record = DB::table('fiontech_subscriptions')->where('email_hash', self::emailHash($email))->lockForUpdate()->first();
            if (!$record || 'active' !== $record->status || !$record->unsubscribe_hash
                || !$record->mail_version || !$record->advertising_version) {
                return null;
            }
            if (!$this->isTestSubscription($record->id)) {
                return null;
            }
            // Keep existing unsubscribe links usable without retaining the original token.
            $token = hash_hmac('sha256', 'fiontech-test-news:'.$record->unsubscribe_hash, config('app.key'));
            DB::table('fiontech_subscriptions')->where('id', $record->id)->update(['test_unsubscribe_hash' => hash('sha256', $token)]);

            return NewsDigest::enqueue($record->id, $token);
        });
    }

    public function unsubscribe(string $value, bool $byEmail = false, string $source = 'unsubscribe-page'): bool
    {
        return null !== $this->revoke($value, $byEmail, $source);
    }

    // null means the link cannot be verified. false means it was already used.
    public function revoke(string $value, bool $byEmail = false, string $source = 'unsubscribe-page'): ?bool
    {
        return DB::transaction(function () use ($value, $byEmail, $source) {
            $query = $byEmail ? DB::table('fiontech_subscriptions')->where('email_hash', self::emailHash($value)) : $this->unsubscribeQuery($value);
            $record = $query->lockForUpdate()->first();
            if (!$record) {
                return null;
            }
            if ('unsubscribed' === $record->status && !$record->mail_renewal) {
                return false;
            }
            DB::table('fiontech_subscriptions')->where('id', $record->id)->update([
                'status' => 'unsubscribed', 'revoked_at' => now(), 'mail_renewal' => null,
                'confirm_hash' => 'pending' === $record->status ? null : $record->confirm_hash,
                'confirm_secret' => null, 'expires_at' => null, 'updated_at' => now(),
            ]);
            DB::table('fiontech_deliveries')->where('subscription_id', $record->id)->whereIn('status', ['pending', 'processing'])->update(['status' => 'cancelled', 'secret' => null]);
            $this->recordEvent($record->id, 'subscription', null, 'revoke', $byEmail ? 'artisan' : $source);

            return true;
        });
    }

    private function isTestSubscription(int $id): bool
    {
        return 'test-confirmation' === DB::table('fiontech_deliveries')->where('subscription_id', $id)
            ->whereIn('kind', ['confirmation', 'test-confirmation'])->latest('id')->value('kind')
        ;
    }

    private function unsubscribeQuery(string $token): Builder
    {
        $hash = hash('sha256', $token);

        return DB::table('fiontech_subscriptions')->where('unsubscribe_hash', $hash)->orWhere('test_unsubscribe_hash', $hash)
            ->orWhereExists(fn (Builder $links) => $links->from('fiontech_unsubscribe_links')
                ->where('token_hash', $hash)->whereColumn('subscription_id', 'fiontech_subscriptions.id'))
        ;
    }

    private function preserveUnsubscribeLinks(object $record): void
    {
        foreach (array_filter([$record->unsubscribe_hash, $record->test_unsubscribe_hash]) as $hash) {
            DB::table('fiontech_unsubscribe_links')->insertOrIgnore(['token_hash' => $hash, 'subscription_id' => $record->id]);
        }
    }

    private function expired(object $record): bool
    {
        // Only invitations issued before the open-ended consent have a deadline.
        return null !== $record->expires_at && $record->expires_at <= now()->toDateTimeString();
    }

    private function recordEvent(int $id, string $purpose, ?string $version, string $action, string $source): void
    {
        DB::table('fiontech_subscription_events')->insert([
            'subscription_id' => $id, 'purpose' => $purpose, 'version' => $version, 'action' => $action, 'source' => $source, 'occurred_at' => now(),
        ]);
    }
}
