<?php

namespace App\Jobs;

use App\Http\Contracts\TelegramServiceInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SendTelegramMessage implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * Количество попыток.
     */
    public int $tries = 3;

    /**
     * Интервал между попытками (секунды).
     */
    public array $backoff = [10, 60, 300];

    /**
     * Таймаут выполнения.
     */
    public int $timeout = 30;

    public function __construct(
        private array $data = []
    ) {}

    public function handle(TelegramServiceInterface $telegram): void
    {
        try {
            $sent = $telegram->sendMessage($telegram->formatMessage($this->data));
        } catch (\Throwable $exception) {
            // HTTP-исключения могут содержать адрес с токеном и текст запроса.
            throw new \RuntimeException('Telegram transport failed');
        }

        if (!$sent) {
            throw new \RuntimeException('Telegram transport rejected message');
        }

        Log::info('Telegram message sent');
    }

    /**
     * Все попытки провалились.
     */
    public function failed(\Throwable $exception): void
    {
        Log::error('Telegram send failed permanently');
    }
}
