<?php

namespace App\Services\Fiontech;

use App\Jobs\DeliverFiontechNotification;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ContactIntake
{
    public function accept(array $data): void
    {
        $ids = DB::transaction(function () use ($data) {
            $payload = array_intersect_key($data, array_flip(['username', 'message', 'contact_method', 'email', 'phone', 'telegram']));
            $payload = array_filter($payload, fn ($value) => null !== $value && '' !== $value);
            ksort($payload);
            $fingerprint = hash_hmac('sha256', json_encode([$payload, $data['contact_consent_version'], $data['mail_data_consent'] ?? false, $data['mail_data_consent_version'] ?? null], JSON_THROW_ON_ERROR), config('app.key'));
            $version = ConsentDocuments::archive('contact');
            $now = now();
            $inserted = DB::table('fiontech_contacts')->insertOrIgnore([
                'request_key' => $data['request_key'], 'fingerprint' => $fingerprint,
                'payload' => Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR)),
                'consent_version' => $version, 'consented_at' => $now, 'last_contact_at' => $now,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $contact = DB::table('fiontech_contacts')->where('request_key', $data['request_key'])->lockForUpdate()->first();
            if (!$contact || !hash_equals($contact->fingerprint, $fingerprint)) {
                throw new ConflictHttpException('Request key already used');
            }
            if (!$inserted) {
                return DB::table('fiontech_deliveries')->where('contact_id', $contact->id)->where('status', 'pending')->pluck('id')->all();
            }
            $ids = [];
            foreach (['mail', 'telegram'] as $kind) {
                $ids[] = DB::table('fiontech_deliveries')->insertGetId(['kind' => $kind, 'contact_id' => $contact->id, 'available_at' => $now]);
            }
            if (($data['mail_data_consent'] ?? false) === true) {
                $id = app(Subscriptions::class)->request($payload['email']);
                if (null !== $id) {
                    $ids[] = $id;
                }
            }

            return $ids;
        });
        foreach ($ids as $id) {
            self::dispatch($id);
        }
    }

    public static function dispatch(int $id, ?string $kind = null): bool
    {
        try {
            $kind ??= DB::table('fiontech_deliveries')->where('id', $id)->value('kind');
            if (!$kind || !ConsentDocuments::enabled('telegram' === $kind ? 'telegram' : 'mail')
                || (in_array($kind, ['confirmation', 'test-confirmation', 'test-news'], true) && !ConsentDocuments::enabled('subscription'))) {
                return false;
            }
            $job = new DeliverFiontechNotification($id);
            $lock = new UniqueLock(Cache::store());
            if (!$lock->acquire($job)) {
                return false;
            }

            try {
                Bus::dispatch($job);
            } catch (\Throwable $error) {
                $lock->release($job);

                throw $error;
            }

            return true;
        } catch (\Throwable) {
            // The committed outbox row remains recoverable.
            Log::warning('Fiontech notification dispatch unavailable');

            return false;
        }
    }
}
