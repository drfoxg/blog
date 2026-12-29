<?php

namespace App\Jobs;

use App\Http\Contracts\TelegramServiceInterface;
use App\Services\Fiontech\ConsentDocuments;
use App\Services\Fiontech\LinkOrigins;
use App\Services\Fiontech\NewsDigest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class DeliverFiontechNotification implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use Queueable;

    public int $uniqueFor = 180;
    public int $tries = 1;
    public int $timeout = 30;

    public function __construct(public int $deliveryId) {}

    public function uniqueId(): string
    {
        return (string) $this->deliveryId;
    }

    public function handle(): void
    {
        $claim = bin2hex(random_bytes(32));
        $row = DB::transaction(function () use ($claim) {
            $row = DB::table('fiontech_deliveries')->where('id', $this->deliveryId)->lockForUpdate()->first();
            if (!$row || $row->attempts >= 3 || $row->available_at > now()->toDateTimeString()
                || !('pending' === $row->status || ('processing' === $row->status && $row->locked_until <= now()->toDateTimeString()))) {
                return null;
            }
            if (!ConsentDocuments::enabled('telegram' === $row->kind ? 'telegram' : 'mail')) {
                return null;
            }
            if (in_array($row->kind, ['confirmation', 'test-confirmation', 'test-news'], true) && !ConsentDocuments::enabled('subscription')) {
                return null;
            }
            DB::table('fiontech_deliveries')->where('id', $row->id)->update([
                'status' => 'processing', 'attempts' => $row->attempts + 1, 'claim' => $claim, 'locked_until' => now()->addMinutes(2),
            ]);

            return $row;
        });
        if (!$row) {
            return;
        }

        try {
            if ('telegram' === $row->kind) {
                if (!app(TelegramServiceInterface::class)->sendMessage('Новая заявка на сайте Fiontech')) {
                    throw new \RuntimeException('Transport rejected notification');
                }
            } elseif ('mail' === $row->kind) {
                $contact = DB::table('fiontech_contacts')->find($row->contact_id);
                $data = json_decode(Crypt::decryptString($contact->payload), true, 512, JSON_THROW_ON_ERROR);
                $channel = match ($data['contact_method']) {
                    'call' => 'Позвонить', 'telegram' => 'Написать в Telegram', 'max' => 'Написать в MAX'
                };
                $text = 'Имя: '.$data['username']."\nСпособ ответа: ".$channel."\nКонтакт: ".($data['telegram'] ?? $data['phone'])."\n";
                if (!empty($data['email'])) {
                    $text .= 'Email: '.$data['email']."\n";
                }
                $this->mail(config('fiontech.mail_to'), 'Новая заявка на сайте Fiontech', $text."\n".$data['message']);
            } else {
                if ('test-news' === $row->kind) {
                    $this->sendNewsletter($row, $claim);

                    return;
                }
                $subscription = DB::table('fiontech_subscriptions')->find($row->subscription_id);
                if (!$subscription || 'pending' !== $subscription->status || (null !== $subscription->expires_at && $subscription->expires_at <= now()->toDateTimeString()) || !$subscription->confirm_secret) {
                    $this->finish($claim, ['status' => 'cancelled']);

                    return;
                }
                $token = Crypt::decryptString($subscription->confirm_secret);
                $site = $this->frontend();
                $url = $site.'/subscription/confirm/#'.$token;
                $this->mail(
                    Crypt::decryptString($subscription->email),
                    'Подтвердите подписку на письма Fiontech',
                    null,
                    ['site' => $site, 'url' => $url, 'email' => config('fiontech.mail_to'), 'year' => now()->year]
                );
                DB::table('fiontech_subscriptions')->where('id', $subscription->id)->where('confirm_hash', $subscription->confirm_hash)->update(['confirm_secret' => null]);
            }
            $this->finish($claim, ['status' => 'sent', 'sent_at' => now()]);
        } catch (\Throwable) {
            $this->finish($claim, ['status' => $row->attempts + 1 >= 3 ? 'failed' : 'pending', 'available_at' => now()->addMinutes(5 * ($row->attempts + 1))]);
            Log::warning('Fiontech notification delivery failed');
        }
    }

    private function sendNewsletter(object $row, string $claim): void
    {
        // Serialize delivery with withdrawal and re-subscription for this address.
        DB::transaction(function () use ($row, $claim) {
            $subscription = DB::table('fiontech_subscriptions')->where('id', $row->subscription_id)->lockForUpdate()->first();
            $row = DB::table('fiontech_deliveries')->where('id', $row->id)->where('claim', $claim)->where('status', 'processing')->lockForUpdate()->first();
            if (!$row) {
                return;
            }
            if (!$subscription || 'active' !== $subscription->status || !$row->secret
                || !$subscription->advertising_version || !$subscription->mail_version) {
                $this->finish($claim, ['status' => 'cancelled']);

                return;
            }
            $payload = Crypt::decryptString($row->secret);
            // A delivery queued before this release contains only the old token.
            $news = str_starts_with($payload, '{') ? json_decode($payload, true, 512, JSON_THROW_ON_ERROR) : ['token' => $payload, 'item' => NewsDigest::items()[0]];
            $token = $news['token'];
            $hash = hash('sha256', $token);
            if (!hash_equals($subscription->unsubscribe_hash ?? '', $hash) && !hash_equals($subscription->test_unsubscribe_hash ?? '', $hash)) {
                $this->finish($claim, ['status' => 'cancelled']);

                return;
            }
            $site = $this->frontend();
            $url = $site.'/subscription/unsubscribe/#'.$token;
            $backend = LinkOrigins::trusted(config('app.url'), 'https://blog.sulfurfun.ru')
                ?? throw new \RuntimeException('Untrusted unsubscribe origin');
            $ticket = Crypt::encryptString('unsubscribe:'.$token);
            $oneClick = $backend.'/api/v2/subscription/one-click?ticket='.rawurlencode($ticket);
            $recipient = Crypt::decryptString($subscription->email);
            $this->mail(
                $recipient,
                'Новость из мира AI: '.$news['item']['title'].' | Fiontech',
                null,
                ['site' => $site, 'url' => $url, 'email' => config('fiontech.mail_to'), 'year' => now()->year, 'recipient' => $recipient, 'item' => $news['item']],
                oneClick: $oneClick
            );
            $this->finish($claim, ['status' => 'sent', 'sent_at' => now()]);
        });
    }

    private function frontend(): string
    {
        return LinkOrigins::trusted(config('app.frontend_url'), 'https://fiontech.ru')
            ?? throw new \RuntimeException('Untrusted subscription link origin');
    }

    private function mail(string $to, string $subject, ?string $body, array $data = [], ?string $oneClick = null): void
    {
        $from = config('fiontech.mail_from');
        $driver = config('mail.default');
        if (!$from || !$to || !in_array($driver, ConsentDocuments::testMode() ? ['array', 'smtp'] : ['smtp'], true)) {
            throw new \RuntimeException('Mail transport unavailable');
        }
        if (ConsentDocuments::testMode() && 'smtp' === $driver && (!in_array(config('mail.mailers.smtp.host'), ['127.0.0.1', 'localhost'], true) || config('mail.mailers.smtp.url'))) {
            throw new \RuntimeException('Nonlocal test mail transport blocked');
        }
        $address = function ($message) use ($from, $to, $subject, $oneClick) {
            $message->from($from)->to($to)->subject($subject);
            if (null !== $oneClick) {
                $headers = $message->getSymfonyMessage()->getHeaders();
                $headers->addTextHeader('Precedence', 'bulk');
                $headers->addTextHeader('List-Unsubscribe', '<'.$oneClick.'>');
                $headers->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            }
        };
        $view = null === $oneClick ? 'mail.subscription' : 'mail.news';
        $sent = null === $body
            ? Mail::send(['html' => $view, 'text' => $view.'-text'], $data, $address)
            : Mail::raw($body, $address);
        if (null === $sent) {
            throw new \RuntimeException('Mail not accepted');
        }
    }

    private function finish(string $claim, array $data): void
    {
        if ('pending' !== $data['status']) {
            $data['secret'] = null;
        }
        DB::table('fiontech_deliveries')->where('id', $this->deliveryId)->where('claim', $claim)->where('status', 'processing')->update($data + ['claim' => null, 'locked_until' => null]);
    }
}
