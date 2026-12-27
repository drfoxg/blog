<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramMessage;
use App\Services\Telegram\V1\TelegramService as TelegramV1;
use App\Services\Telegram\V2\TelegramService as TelegramV2;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
class ContactRequestTest extends TestCase
{
    private const ENDPOINT = '/api/v2/feedback';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'fiontech.test_mode' => false,
            'services.telegram.bot_token' => 'TEST_ONLY',
            'services.telegram.chat_id' => 'TEST_RECIPIENT',
            'services.telegram.proxy_url' => '',
            'api_version.version' => 'v2',
            'cache.default' => 'array',
            'queue.default' => 'sync',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'cors.allowed_origins' => ['http://127.0.0.1:18722'],
        ]);
        Http::preventStrayRequests();
    }

    public function testLegacyContractAndAntispamUnchanged(): void
    {
        Queue::fake();
        $legacy = ['username' => 'Synthetic User', 'email' => 'synthetic@example.test', 'message' => 'Test'];
        $this->postJson('/api/v1/feedback', $legacy)->assertOk()->assertJson(['success' => true]);
        $this->postJson('/api/v2/feedback', $legacy)->assertStatus(422)->assertJsonValidationErrors('phone');
        $this->postJson('/api/v2/feedback', $legacy + ['phone' => '+79000000000'])->assertOk()->assertJson(['success' => true]);
        $this->postJson('/api/v1/feedback', array_replace($legacy, ['message' => 'https://example.test/']))->assertOk()->assertJson(['success' => true]);
        Queue::assertPushed(SendTelegramMessage::class, 2);
    }

    public function testThrottleAndCors(): void
    {
        Queue::fake();
        $this->options(self::ENDPOINT, [], ['Origin' => 'http://127.0.0.1:18722', 'Access-Control-Request-Method' => 'POST', 'Access-Control-Request-Headers' => 'content-type'])->assertHeader('Access-Control-Allow-Origin', 'http://127.0.0.1:18722');
        $this->options(self::ENDPOINT, [], ['Origin' => 'https://untrusted.example.test', 'Access-Control-Request-Method' => 'POST'])->assertHeader('Access-Control-Allow-Origin', 'http://127.0.0.1:18722');
        for ($i = 0; $i < 5; ++$i) {
            $this->postJson(self::ENDPOINT, $this->payload())->assertOk();
        }
        $this->postJson(self::ENDPOINT, $this->payload())->assertStatus(429);
        Queue::assertPushed(SendTelegramMessage::class, 5);
    }

    public function testNotificationFormatInBothExistingTransports(): void
    {
        foreach ([new TelegramV1(), new TelegramV2()] as $service) {
            foreach (['call' => 'Позвонить', 'telegram' => 'Написать в Telegram', 'max' => 'Написать в MAX'] as $method => $label) {
                $data = $this->payload(['contact_method' => $method, 'phone' => '+79000000000', 'email' => 'synthetic@example.test']);
                $text = $service->formatMessage($data);
                self::assertStringContainsString($label, $text);
                self::assertStringContainsString('&lt;b&gt;text&lt;/b&gt;', $text);
                self::assertStringContainsString('synthetic@example.test', $text);
                self::assertStringContainsString('telegram' === $method ? 'synthetic_user' : '+79000000000', $text);
            }
        }
    }

    public function testApiDatabaseQueueWorkerAndFakeTelegramTransport(): void
    {
        $this->prepareDatabaseQueue();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true], 200)]);
        $this->postJson(self::ENDPOINT, $this->payload())->assertOk();
        self::assertSame(1, DB::table('jobs')->count());
        Http::assertNothingSent();
        app('queue.worker')->runNextJob('database', 'default', new WorkerOptions());
        self::assertSame(0, DB::table('jobs')->count());
        Http::assertSent(fn ($request) => 'TEST_RECIPIENT' === $request['chat_id'] && str_contains($request['text'], '@synthetic_user') && str_contains($request['text'], '&lt;b&gt;text&lt;/b&gt;'));
        Http::assertSentCount(1);
    }

    public function testFalseTransportRetriesAndFinalFailure(): void
    {
        $this->prepareDatabaseQueue();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => false], 200)]);
        $this->postJson(self::ENDPOINT, $this->payload())->assertOk();
        // WorkCommand normally registers this listener before starting the worker.
        Event::listen(JobFailed::class, function (JobFailed $event): void {
            app('queue.failer')->log($event->connectionName, $event->job->getQueue(), $event->job->getRawBody(), $event->exception);
        });
        $options = new WorkerOptions(maxTries: 3);
        for ($i = 0; $i < 3; ++$i) {
            app('queue.worker')->runNextJob('database', 'default', $options);
            DB::table('jobs')->update(['available_at' => time() - 1]);
        }
        self::assertSame(0, DB::table('jobs')->count());
        self::assertSame(1, DB::table('failed_jobs')->count());
        self::assertStringContainsString('Telegram transport rejected message', DB::table('failed_jobs')->value('exception'));
        Http::assertSentCount(3);
    }

    public function testTransportExceptionIsSanitized(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => false], 500)]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Telegram transport failed');
        (new SendTelegramMessage($this->payload()))->handle(new TelegramV1());
    }

    private function payload(array $overrides = []): array
    {
        return array_replace([
            'username' => 'Synthetic User',
            'message' => 'Synthetic task <b>text</b>',
            'email' => 'synthetic@example.test',
            'tg' => '@synthetic_user',
            'phone' => '+79000000000',
            'contact_method' => 'telegram',
            'telegram' => 'synthetic_user',
            'company' => '',
        ], $overrides);
    }

    private function queuedData(SendTelegramMessage $job): array
    {
        return (new \ReflectionProperty($job, 'data'))->getValue($job);
    }

    private function prepareDatabaseQueue(): void
    {
        config(['queue.default' => 'database', 'queue.failed.driver' => 'database-uuids', 'queue.failed.database' => 'sqlite']);
        $migration = require database_path('migrations/0001_01_01_000002_create_jobs_table.php');
        $migration->up();
    }
}
