<?php

namespace App\Jobs;

use App\Http\Contracts\TelegramServiceInterface;
use App\Services\Fiontech\ConsentDocuments;
use App\Services\Fiontech\LinkOrigins;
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
            if ('confirmation' === $row->kind && !ConsentDocuments::enabled('subscription')) {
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
                $subscription = DB::table('fiontech_subscriptions')->find($row->subscription_id);
                if (!$subscription || 'pending' !== $subscription->status || $subscription->expires_at <= now()->toDateTimeString() || !$subscription->confirm_secret) {
                    $this->finish($claim, ['status' => 'cancelled']);

                    return;
                }
                $origin = LinkOrigins::trusted(config('app.url'), 'https://blog.sulfurfun.ru');
                if (null === $origin) {
                    throw new \RuntimeException('Untrusted subscription link origin');
                }
                $token = Crypt::decryptString($subscription->confirm_secret);
                $url = $origin.'/api/v2/subscription/confirm#'.$token;
                $text = "На сайте Fiontech запросили подписку на рекламные письма для этого адреса. Чтобы ознакомиться с условиями и подтвердить подписку, откройте страницу по ссылке. Ссылка действует 24 часа.\n\nОткрыть условия подписки: ".$url."\n\nЕсли вы не запрашивали подписку, ничего делать не нужно. Без подтверждения рекламных писем не будет.";
                $this->mail(Crypt::decryptString($subscription->email), 'Подтвердите подписку на письма Fiontech', $text);
                DB::table('fiontech_subscriptions')->where('id', $subscription->id)->where('confirm_hash', $subscription->confirm_hash)->update(['confirm_secret' => null]);
            }
            $this->finish($claim, ['status' => 'sent', 'sent_at' => now()]);
        } catch (\Throwable) {
            $this->finish($claim, ['status' => $row->attempts + 1 >= 3 ? 'failed' : 'pending', 'available_at' => now()->addMinutes(5 * ($row->attempts + 1))]);
            Log::warning('Fiontech notification delivery failed');
        }
    }

    private function mail(string $to, string $subject, string $body): void
    {
        $from = config('fiontech.mail_from');
        $driver = config('mail.default');
        if (!$from || !$to || !in_array($driver, ConsentDocuments::testMode() ? ['array', 'smtp'] : ['smtp'], true)) {
            throw new \RuntimeException('Mail transport unavailable');
        }
        if (ConsentDocuments::testMode() && 'smtp' === $driver && (!in_array(config('mail.mailers.smtp.host'), ['127.0.0.1', 'localhost'], true) || config('mail.mailers.smtp.url'))) {
            throw new \RuntimeException('Nonlocal test mail transport blocked');
        }
        $sent = Mail::raw($body, fn ($message) => $message->from($from)->to($to)->subject($subject));
        if (null === $sent) {
            throw new \RuntimeException('Mail not accepted');
        }
    }

    private function finish(string $claim, array $data): void
    {
        DB::table('fiontech_deliveries')->where('id', $this->deliveryId)->where('claim', $claim)->where('status', 'processing')->update($data + ['claim' => null, 'locked_until' => null]);
    }
}
