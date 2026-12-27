<?php

namespace App\Services\Telegram;

use App\Http\Contracts\TelegramServiceInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

abstract class AbstractTelegramService implements TelegramServiceInterface
{
    protected string $token;
    protected string $chatId;
    protected string $apiUrl;
    protected string $proxyUrl;

    public function __construct()
    {
        if (app()->environment('testing') && true === config('fiontech.test_mode')) {
            $this->token = 'TEST_ONLY';
            $this->chatId = 'TEST_RECIPIENT';
            $this->apiUrl = 'http://127.0.0.1:18724/botTEST_ONLY';
            $this->proxyUrl = '';

            return;
        }

        $this->token = config('services.telegram.bot_token');
        $this->chatId = config('services.telegram.chat_id');
        $this->apiUrl = "https://api.telegram.org/bot{$this->token}";
        $this->proxyUrl = config('services.telegram.proxy_url');
    }

    public function ping(): bool
    {
        try {
            $response = $this->http()->get("{$this->apiUrl}/getMe");

            return $response->successful() && $response->json('ok', false);
        } catch (\Exception) {
            return false;
        }
    }

    abstract public function sendMessage(string $text, ?string $chatId = null): bool;

    abstract public function getVersion(): string;

    /**
     * HTTP-клиент для запросов к Telegram Bot API.
     *
     * - proxy: обход блокировки api.telegram.org (tgwsapiproxy)
     * - force_ip_resolve: v4 — в окружении нет рабочего IPv6,
     *   без этого cURL тратит время на попытки IPv6 и падает по таймауту.
     */
    protected function http(): PendingRequest
    {
        $options = ['force_ip_resolve' => 'v4'];

        if ($this->proxyUrl) {
            $options['proxy'] = $this->proxyUrl;
        }

        return Http::withOptions($options)->timeout(10);
    }

    protected function formatContactRequest(array $data): string
    {
        $channel = match ($data['contact_method']) {
            'call' => 'Позвонить',
            'telegram' => 'Написать в Telegram',
            'max' => 'Написать в MAX',
        };
        $contact = 'telegram' === $data['contact_method'] ? $data['telegram'] : $data['phone'];
        $lines = [
            '📩 <b>Новая заявка с сайта</b>',
            '',
            '<b>Имя:</b> '.e($data['username']),
            '<b>Способ ответа:</b> '.$channel,
            '<b>Контакт:</b> '.e($contact),
        ];
        if (!empty($data['email'])) {
            $lines[] = '<b>Email:</b> '.e($data['email']);
        }
        $lines[] = '';
        $lines[] = '<b>Сообщение:</b>';
        $lines[] = e($data['message']);

        return implode("\n", $lines);
    }
}
