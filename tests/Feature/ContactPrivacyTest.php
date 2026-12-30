<?php

namespace Tests\Feature;

use App\Jobs\DeliverFiontechNotification;
use App\Jobs\SendTelegramMessage;
use App\Services\Fiontech\ConsentDocuments;
use App\Services\Fiontech\NewsDigest;
use App\Services\Fiontech\Subscriptions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
class ContactPrivacyTest extends TestCase
{
    private string $documentDirectory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->documentDirectory = storage_path('framework/testing/fiontech-'.Str::uuid());
        mkdir($this->documentDirectory, 0o700, true);
        foreach (['contact', 'mail-data', 'advertising', 'analytics'] as $purpose) {
            file_put_contents($this->documentDirectory.'/'.$purpose.'-consent.html', '<!doctype html><html><body><main><h1>Synthetic consent</h1></main></body></html>');
        }
        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'fiontech.documents_path' => $this->documentDirectory,
            'fiontech.test_mode' => true,
            'fiontech.contact_enabled' => true,
            'fiontech.subscription_enabled' => true,
            'fiontech.analytics_enabled' => true,
            'fiontech.mail_enabled' => true,
            'fiontech.telegram_enabled' => true,
            'fiontech.mail_to' => 'owner@example.test',
            'fiontech.mail_from' => 'sender@example.test',
            'app.url' => 'http://127.0.0.1:18725',
            'app.frontend_url' => 'https://fiontech.ru',
            'services.telegram.bot_token' => 'TEST_ONLY',
            'services.telegram.chat_id' => 'TEST_RECIPIENT',
            'services.telegram.proxy_url' => '',
            'api_version.version' => 'v2',
        ]);
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array', 'queue.default' => 'sync', 'mail.default' => 'array']);
        (require database_path('migrations/2026_12_20_000000_create_fiontech_contact_tables.php'))->up();
        (require database_path('migrations/2026_12_28_000000_add_fiontech_delivery_secret.php'))->up();
        (require database_path('migrations/2026_12_28_010000_create_fiontech_news_cursor.php'))->up();
        (require database_path('migrations/2026_12_29_000000_archive_subscription_legal_basis.php'))->up();
        (require database_path('migrations/2026_12_29_010000_create_fiontech_erasure_cases.php'))->up();
        (require database_path('migrations/2026_12_30_000000_preserve_fiontech_unsubscribe_links.php'))->up();
        $this->registerTestBasis('mail-data');
        $this->registerTestBasis('advertising');
        Http::preventStrayRequests();
        Queue::fake();
    }

    protected function tearDown(): void
    {
        foreach (['contact', 'mail-data', 'advertising', 'analytics'] as $purpose) {
            unlink($this->documentDirectory.'/'.$purpose.'-consent.html');
        }
        rmdir($this->documentDirectory);
        parent::tearDown();
    }

    public function testFullWithdrawalRemovesOnlyRequestedDataAndRequiresExternalVerification(): void
    {
        $disk = Storage::fake('local');
        $email = 'synthetic@example.test';
        $payload = $this->payload(['mail_data_consent' => true, 'mail_data_consent_version' => ConsentDocuments::version('mail-data')]);
        $this->postJson('/api/v2/contact-request', $payload)->assertStatus(202);
        $this->postJson('/api/v2/contact-request', array_replace($payload, ['email' => 'other@example.test', 'request_key' => (string) Str::uuid()]))->assertStatus(202);
        $this->artisan('fiontech:consent-export', ['email' => $email])->assertSuccessful();
        $this->artisan('fiontech:consent-export other@example.test')->assertSuccessful();
        $this->artisan('fiontech:erase', ['email' => $email])->assertSuccessful();
        self::assertSame(2, DB::table('fiontech_contacts')->count());
        $args = ['email' => $email, '--apply' => true, '--received-at' => now('UTC')->toDateTimeString()];
        $this->artisan('fiontech:erase', $args)->assertSuccessful();
        $this->artisan('fiontech:erase', $args)->assertSuccessful();
        self::assertSame(1, DB::table('fiontech_contacts')->count());
        self::assertSame('other@example.test', Crypt::decryptString(DB::table('fiontech_subscriptions')->value('email')));
        self::assertSame(1, DB::table('fiontech_subscription_events')->count());
        self::assertSame(3, DB::table('fiontech_deliveries')->count());
        $folders = $disk->directories('consent-exports');
        self::assertCount(1, $folders);
        self::assertSame('other@example.test', json_decode($disk->get($folders[0].'/metadata.json'), true)['email']);
        $case = DB::table('fiontech_erasure_cases')->sole();
        $this->artisan('fiontech:erase', ['--close' => $case->id])->assertFailed();
        $this->artisan('fiontech:erase', ['--close' => $case->id, '--external-verified' => true])->assertSuccessful();
        $this->travel(31)->days();
        self::assertNull(DB::table('fiontech_erasure_cases')->value('subject_hash'));
        self::assertSame(1, DB::table('fiontech_contacts')->count());
    }

    public function testExportUsesHistoricalDocumentsAndOnlyRequestedSubscriber(): void
    {
        $disk = Storage::fake('local');
        $subs = app(Subscriptions::class);
        DB::transaction(fn () => $subs->request('first@example.test', true));
        $record = DB::table('fiontech_subscriptions')->first();
        $subs->confirm(Crypt::decryptString($record->confirm_secret), ConsentDocuments::version('advertising'));
        DB::transaction(fn () => $subs->request('other@example.test'));
        $original = ConsentDocuments::text('mail-data');
        file_put_contents($this->documentDirectory.'/mail-data-consent.html', 'changed on disk');
        $this->artisan('fiontech:consent-export FIRST@example.test --history')->assertSuccessful();
        self::assertSame([], $disk->allFiles());
        $this->artisan('fiontech:consent-export FIRST@example.test')->assertSuccessful();
        $folders = $disk->directories('consent-exports');
        self::assertCount(1, $folders);
        $meta = json_decode($disk->get($folders[0].'/metadata.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('first@example.test', $meta['email']);
        self::assertSame(['artisan-test', 'confirmation-page'], array_column($meta['events'], 'source'));
        self::assertCount(2, $meta['documents']);
        self::assertSame($original, $disk->get($folders[0].'/'.$meta['documents'][0]['file']));
        self::assertSame([['law' => 'test']], $meta['documents'][0]['laws']);
        $this->artisan('fiontech:consent-export absent@example.test')->assertFailed();
        self::assertCount(1, $disk->directories('consent-exports'));
    }

    public function testConsentIsRequiredAndIdempotencyIsEnforced(): void
    {
        $this->postJson('/api/v2/contact-request', $this->payload(['contact_consent' => false]))->assertStatus(422);
        $this->postJson('/api/v2/contact-request', $this->payload(['contact_consent_version' => 'old']))->assertStatus(422);
        $this->postJson('/api/v2/contact-request', $this->payload(['mail_data_consent' => 'false']))->assertStatus(422);
        $data = $this->payload();
        $this->postJson('/api/v2/contact-request', $data)->assertStatus(202);
        $this->postJson('/api/v2/contact-request', $data)->assertStatus(202);
        self::assertSame(1, DB::table('fiontech_contacts')->count());
        self::assertSame(2, DB::table('fiontech_deliveries')->count());
        self::assertSame(0, DB::table('fiontech_subscriptions')->count());
        self::assertStringNotContainsString('SYNTHETIC_MARKER', DB::table('fiontech_contacts')->value('payload'));
        self::assertSame('SYNTHETIC_MARKER', json_decode(Crypt::decryptString(DB::table('fiontech_contacts')->value('payload')), true)['username']);
        $this->artisan('fiontech:deliver-pending')->assertExitCode(0);
        self::assertSame(0, cache('fiontech:scheduler:deliver')['queued']);
        Queue::assertPushed(DeliverFiontechNotification::class, 2);
        foreach (Queue::pushed(DeliverFiontechNotification::class) as $job) {
            self::assertStringNotContainsString('SYNTHETIC_MARKER', serialize($job));
        }
    }

    public function testSubscriptionIsIndependentExplicitAndRevocable(): void
    {
        $payload = $this->payload(['mail_data_consent' => true, 'mail_data_consent_version' => ConsentDocuments::version('mail-data')]);
        $this->postJson('/api/v2/contact-request', array_replace($payload, ['email' => '']))->assertStatus(422);
        $this->postJson('/api/v2/contact-request', array_replace($payload, ['mail_data_consent_version' => 'old']))->assertStatus(422);
        $this->postJson('/api/v2/contact-request', $payload)->assertStatus(202);
        $row = DB::table('fiontech_subscriptions')->first();
        self::assertSame('pending', $row->status);
        $token = Crypt::decryptString($row->confirm_secret);
        $this->get('/api/v2/subscription/confirm')->assertRedirect('https://fiontech.ru/subscription/confirm/')->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('Cache-Control', 'no-store, private');
        self::assertSame('pending', DB::table('fiontech_subscriptions')->value('status'));
        $response = $this->postJson('/api/v2/subscription/confirm', ['token' => $token, 'version' => ConsentDocuments::version('advertising')])->assertOk();
        self::assertSame('active', DB::table('fiontech_subscriptions')->value('status'));
        $unsubscribe = $response->json('unsubscribe');
        $this->postJson('/api/v2/subscription/confirm', ['token' => $token, 'version' => ConsentDocuments::version('advertising')])->assertStatus(422);
        $this->get('/api/v2/subscription/unsubscribe')->assertRedirect('https://fiontech.ru/subscription/unsubscribe/');
        self::assertSame('active', DB::table('fiontech_subscriptions')->value('status'));
        $this->postJson('/api/v2/subscription/unsubscribe', ['token' => $unsubscribe])->assertOk();
        $this->postJson('/api/v2/subscription/unsubscribe', ['token' => $unsubscribe])->assertOk();
        self::assertSame('unsubscribed', DB::table('fiontech_subscriptions')->value('status'));
        self::assertSame(1, DB::table('fiontech_contacts')->count());
        $this->travel(6)->minutes();
        $this->postJson('/api/v2/contact-request', array_replace($payload, ['request_key' => (string) Str::uuid()]))->assertStatus(202);
        self::assertSame('pending', DB::table('fiontech_subscriptions')->value('status'));
        self::assertTrue(app(Subscriptions::class)->unsubscribe('synthetic@example.test', true));
        self::assertSame('unsubscribed', DB::table('fiontech_subscriptions')->value('status'));
        self::assertSame(5, DB::table('fiontech_subscription_events')->count());
        self::assertSame(0, DB::table('fiontech_deliveries')->where('kind', 'test-news')->count());
        $this->artisan('fiontech:news-test', ['email' => 'synthetic@example.test', '--yes' => true])->assertExitCode(1);
    }

    public function testSubscriptionDisabledAndExpired(): void
    {
        $data = $this->payload(['mail_data_consent' => true, 'mail_data_consent_version' => ConsentDocuments::version('mail-data')]);
        config(['fiontech.subscription_enabled' => false]);
        $this->postJson('/api/v2/contact-request', $data)->assertStatus(422);
        self::assertSame(0, DB::table('fiontech_subscriptions')->count());
        config(['fiontech.subscription_enabled' => true]);
        $this->postJson('/api/v2/contact-request', $data)->assertStatus(202);
        $token = Crypt::decryptString(DB::table('fiontech_subscriptions')->value('confirm_secret'));
        DB::table('fiontech_subscriptions')->update(['expires_at' => now()->addDay()]);
        $this->travel(25)->hours();
        $this->postJson('/api/v2/subscription/confirm', ['token' => $token, 'version' => ConsentDocuments::version('advertising')])->assertStatus(422);
        $this->artisan('fiontech:expire-pending')->assertExitCode(0);
        self::assertSame('expired', DB::table('fiontech_subscriptions')->value('status'));
        self::assertNull(DB::table('fiontech_subscriptions')->value('confirm_secret'));
        self::assertNull(DB::table('fiontech_subscriptions')->value('confirm_hash'));
        self::assertSame(1, DB::table('fiontech_subscription_events')->count());
        $this->artisan('fiontech:expire-pending')->assertExitCode(0);
        self::assertSame(0, cache('fiontech:scheduler:expire')['expired']);
        self::assertSame(1, DB::table('fiontech_contacts')->count());
    }

    public function testAnalyticsReceiptIsVersionedSeparateAndRevocable(): void
    {
        $version = ConsentDocuments::version('analytics');
        $this->postJson('/api/v2/analytics-consent', ['action' => 'accept', 'version' => 'old'])->assertStatus(422);
        $receipt = $this->postJson('/api/v2/analytics-consent', ['action' => 'accept', 'version' => $version])->assertStatus(201)->json('receipt');
        $this->postJson('/api/v2/analytics-consent', ['action' => 'verify', 'version' => $version, 'receipt' => $receipt])->assertJson(['accepted' => true]);
        $this->postJson('/api/v2/analytics-consent', ['action' => 'revoke', 'version' => $version, 'receipt' => str_repeat('a', 64)])->assertOk();
        $this->postJson('/api/v2/analytics-consent', ['action' => 'verify', 'version' => $version, 'receipt' => $receipt])->assertJson(['accepted' => true]);
        $this->postJson('/api/v2/analytics-consent', ['action' => 'revoke', 'version' => $version, 'receipt' => $receipt])->assertOk();
        $this->postJson('/api/v2/analytics-consent', ['action' => 'verify', 'version' => $version, 'receipt' => $receipt])->assertJson(['accepted' => false]);
        self::assertSame(0, DB::table('fiontech_contacts')->count());
    }

    public function testDeliveryIsSeparateAndTelegramContainsOnlyConstant(): void
    {
        Http::fake(['http://127.0.0.1:18724/*' => Http::response(['ok' => true], 200)]);
        $this->postJson('/api/v2/contact-request', $this->payload())->assertStatus(202);
        foreach (DB::table('fiontech_deliveries')->pluck('id') as $id) {
            (new DeliverFiontechNotification($id))->handle();
        }
        self::assertSame(2, DB::table('fiontech_deliveries')->where('status', 'sent')->count());
        Http::assertSent(fn ($r) => 'Новая заявка на сайте Fiontech' === $r['text']);
        Http::assertSentCount(1);
        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        self::assertCount(1, $messages);
        $mail = $messages->first()->getOriginalMessage();
        self::assertSame('owner@example.test', $mail->getTo()[0]->getAddress());
        self::assertStringContainsString('SYNTHETIC_MARKER', $mail->getTextBody());
        foreach (DB::table('fiontech_deliveries')->pluck('id') as $id) {
            (new DeliverFiontechNotification($id))->handle();
        }
        Http::assertSentCount(1);
        self::assertCount(1, $messages);
    }

    public function testDatabaseCommitSurvivesQueueFailureAndLegacyRemains(): void
    {
        Bus::shouldReceive('dispatch')->andThrow(new \RuntimeException('synthetic failure'));
        $this->postJson('/api/v2/contact-request', $this->payload())->assertStatus(202);
        self::assertSame(1, DB::table('fiontech_contacts')->count());
        self::assertSame(2, DB::table('fiontech_deliveries')->where('status', 'pending')->count());
    }

    public function testOldV1V2StillUseOldContract(): void
    {
        $data = ['username' => 'synthetic', 'email' => 'synthetic@example.test', 'message' => 'test'];
        $this->postJson('/api/v1/feedback', $data)->assertOk();
        $this->postJson('/api/v2/feedback', $data)->assertStatus(422);
        $this->postJson('/api/v2/feedback', $data + ['phone' => '+79000000000'])->assertOk();
        Queue::assertPushed(SendTelegramMessage::class, 2);
    }

    public function testChannelsAndMissingConsent(): void
    {
        foreach (['call', 'telegram', 'max'] as $i => $method) {
            $data = $this->payload(['contact_method' => $method, 'phone' => '+7 (900) 000-00-00', 'email' => null]);
            unset($data['contact_consent']);
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.($i + 1)])->postJson('/api/v2/contact-request', $data)->assertStatus(422);
            $data['contact_consent'] = true;
            $this->postJson('/api/v2/contact-request', $data)->assertStatus(202);
        }
        self::assertSame(3, DB::table('fiontech_contacts')->count());
        foreach (DB::table('fiontech_contacts')->pluck('payload') as $record) {
            $data = json_decode(Crypt::decryptString($record), true);
            self::assertArrayNotHasKey('telegram' === $data['contact_method'] ? 'phone' : 'telegram', $data);
        }
    }

    public function testQueueWorkerFailuresDoNotResendSuccessfulChannel(): void
    {
        Http::fake(['http://127.0.0.1:18724/*' => Http::sequence()->push(['ok' => false], 200)->push(['ok' => true], 200)]);
        $this->postJson('/api/v2/contact-request', $this->payload())->assertStatus(202);
        $mail = DB::table('fiontech_deliveries')->where('kind', 'mail')->value('id');
        $telegram = DB::table('fiontech_deliveries')->where('kind', 'telegram')->value('id');
        (new DeliverFiontechNotification($mail))->handle();
        (new DeliverFiontechNotification($telegram))->handle();
        self::assertSame('pending', DB::table('fiontech_deliveries')->find($telegram)->status);
        self::assertSame('sent', DB::table('fiontech_deliveries')->find($mail)->status);
        DB::table('fiontech_deliveries')->where('id', $telegram)->update(['available_at' => now()->subSecond()]);
        (new DeliverFiontechNotification($mail))->handle();
        (new DeliverFiontechNotification($telegram))->handle();
        self::assertSame('sent', DB::table('fiontech_deliveries')->find($telegram)->status);
        self::assertCount(1, Mail::mailer()->getSymfonyTransport()->messages());
        Http::assertSentCount(2);
    }

    public function testDisabledMailAndDatabaseFailure(): void
    {
        config(['mail.default' => 'log']);
        $this->postJson('/api/v2/contact-request', $this->payload())->assertStatus(202);
        $id = DB::table('fiontech_deliveries')->where('kind', 'mail')->value('id');
        (new DeliverFiontechNotification($id))->handle();
        self::assertSame('pending', DB::table('fiontech_deliveries')->find($id)->status);
        config(['mail.default' => 'array']);
        DB::table('fiontech_deliveries')->where('id', $id)->update(['available_at' => now()->subSecond()]);
        (new DeliverFiontechNotification($id))->handle();
        self::assertSame('sent', DB::table('fiontech_deliveries')->find($id)->status);
        Schema::drop('fiontech_contacts');
        $this->postJson('/api/v2/contact-request', $this->payload())->assertStatus(503);
    }

    public function testBothTransportsSendNeutralAndConfirmationOnlyToSubscriber(): void
    {
        Http::fake(['http://127.0.0.1:18724/*' => Http::response(['ok' => true], 200)]);
        $payload = $this->payload(['mail_data_consent' => true, 'mail_data_consent_version' => ConsentDocuments::version('mail-data'), 'subscription_status' => 'active', 'advertising_consent' => true]);
        $this->postJson('/api/v2/contact-request', $payload)->assertStatus(202);
        self::assertSame('pending', DB::table('fiontech_subscriptions')->value('status'));
        config(['api_version.version' => 'v1']);
        foreach (DB::table('fiontech_deliveries')->pluck('id') as $id) {
            (new DeliverFiontechNotification($id))->handle();
        }
        Http::assertSent(fn ($r) => 'Новая заявка на сайте Fiontech' === $r['text']);
        $mail = Mail::mailer()->getSymfonyTransport()->messages()->map(fn ($m) => $m->getOriginalMessage());
        self::assertCount(2, $mail);
        $confirmation = $mail->first(fn ($m) => 'Подтвердите подписку на письма Fiontech' === $m->getSubject());
        self::assertSame('synthetic@example.test', $confirmation->getTo()[0]->getAddress());
        self::assertStringNotContainsString('SYNTHETIC_MARKER', $confirmation->getTextBody());
        self::assertStringContainsString('https://fiontech.ru/subscription/confirm/#', $confirmation->getTextBody());
        config(['api_version.version' => 'v2']);
        $this->postJson('/api/v2/contact-request', $this->payload(['email' => null]))->assertStatus(202);
        foreach (DB::table('fiontech_deliveries')->where('status', 'pending')->pluck('id') as $id) {
            (new DeliverFiontechNotification($id))->handle();
        }
        Http::assertSentCount(2);
    }

    public function testActiveSubscriptionIsUntouchedByContactAndDocumentRevision(): void
    {
        $data = $this->payload(['mail_data_consent' => true, 'mail_data_consent_version' => ConsentDocuments::version('mail-data')]);
        $this->postJson('/api/v2/contact-request', $data)->assertStatus(202);
        $token = Crypt::decryptString(DB::table('fiontech_subscriptions')->value('confirm_secret'));
        $this->postJson('/api/v2/subscription/confirm', ['token' => $token, 'version' => ConsentDocuments::version('advertising')])->assertOk();
        $before = (array) DB::table('fiontech_subscriptions')->first();
        $this->postJson('/api/v2/contact-request', $this->payload())->assertStatus(202);
        self::assertSame($before, (array) DB::table('fiontech_subscriptions')->first());
        config(['fiontech.versions.mail-data' => 'next-version']);
        $this->registerTestBasis('mail-data');
        $this->postJson('/api/v2/contact-request', array_replace($data, ['request_key' => (string) Str::uuid(), 'mail_data_consent_version' => 'next-version']))->assertStatus(202);
        self::assertSame($before, (array) DB::table('fiontech_subscriptions')->first());
        $this->postJson('/api/v2/subscription/confirm', ['token' => $token, 'version' => ConsentDocuments::version('advertising')])->assertStatus(422);
    }

    public function testAnalyticsExpiryAndProductionGate(): void
    {
        $version = ConsentDocuments::version('analytics');
        $receipt = $this->postJson('/api/v2/analytics-consent', ['action' => 'accept', 'version' => $version])->assertStatus(201)->json('receipt');
        $this->travel(181)->days();
        $this->postJson('/api/v2/analytics-consent', ['action' => 'verify', 'version' => $version, 'receipt' => $receipt])->assertJson(['accepted' => false]);
        config(['fiontech.test_mode' => false]);
        $this->postJson('/api/v2/analytics-consent', ['action' => 'accept', 'version' => $version])->assertStatus(403);
        $this->postJson('/api/v2/contact-request', $this->payload())->assertStatus(503);
        self::assertSame(0, DB::table('fiontech_contacts')->count());
    }

    #[DataProvider('subscriptionOrigins')]
    public function testSubscriptionOriginsAreIndependent(string $backend, string $frontend): void
    {
        config(['app.url' => $backend, 'app.frontend_url' => $frontend]);
        $document = <<<'HTML'
            <!doctype html><html><body><main>
            <a href="/">Home</a><a href="/privacy/">Policy</a>
            <a href='/privacy/?a=1&amp;b=2#cookies'>Cookies</a>
            <a href="#cookies">Anchor</a><a href="//example.test/x">Protocol relative</a>
            <a href="https://example.test/x">Absolute</a><a href="mailto:synthetic@example.test">Mail</a>
            <a href="tel:123">Phone</a><a data-href="/untouched" href="/privacy/">Data</a>
            <form action="/api/v2/subscription/confirm"></form>
            </main></body></html>
            HTML;
        file_put_contents($this->documentDirectory.'/advertising-consent.html', $document);
        $this->registerTestBasis('advertising');
        $data = $this->payload(['mail_data_consent' => true, 'mail_data_consent_version' => ConsentDocuments::version('mail-data')]);
        $this->withHeaders(['Host' => 'visitor.example.test', 'X-Forwarded-Host' => 'visitor.example.test', 'Referer' => 'https://visitor.example.test/'])
            ->postJson('/api/v2/contact-request', $data)->assertStatus(202)
        ;
        $id = DB::table('fiontech_deliveries')->where('kind', 'confirmation')->value('id');
        (new DeliverFiontechNotification($id))->handle();
        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        self::assertCount(1, $messages);
        $body = $messages->first()->getOriginalMessage()->getTextBody();
        self::assertTrue((bool) preg_match('~https?://[^\s]+~', $body, $matches), 'Confirmation URL missing');
        $url = parse_url($matches[0]);
        self::assertSame(rtrim($frontend, '/').'/subscription/confirm/', preg_replace('/#.*$/', '', $matches[0]));
        self::assertArrayNotHasKey('query', $url);
        self::assertTrue((bool) preg_match('/^[a-f0-9]{64}$/D', $url['fragment'] ?? ''), 'Expected confirmation token in fragment');
        $token = $url['fragment'];
        self::assertSame('sent', DB::table('fiontech_deliveries')->find($id)->status);

        $origin = rtrim($frontend, '/');
        $this->get('/api/v2/subscription/confirm')->assertRedirect($origin.'/subscription/confirm/')
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('Cache-Control', 'no-store, private')
        ;
        $this->postJson('/api/v2/subscription/status', ['token' => $token, 'action' => 'confirm'])
            ->assertOk()->assertJson(['status' => 'pending', 'sha256' => hash('sha256', $document)])
        ;
        self::assertSame('pending', DB::table('fiontech_subscriptions')->value('status'));
        self::assertSame($document, ConsentDocuments::text('advertising'));
        $this->postJson('/api/v2/subscription/confirm', ['token' => $token, 'version' => 'old'])->assertStatus(422);
        $unsubscribe = $this->postJson('/api/v2/subscription/confirm', ['token' => $token, 'version' => ConsentDocuments::version('advertising')])->assertOk()->json('unsubscribe');
        self::assertSame(hash('sha256', $document), DB::table('fiontech_consent_documents')->where('purpose', 'advertising')->value('sha256'));
        config(['fiontech.subscription_enabled' => false]);
        $this->get('/api/v2/subscription/unsubscribe')->assertRedirect($origin.'/subscription/unsubscribe/')
            ->assertHeader('Referrer-Policy', 'no-referrer')
        ;
        self::assertSame('active', DB::table('fiontech_subscriptions')->value('status'));
        $this->postJson('/api/v2/subscription/unsubscribe', ['token' => $unsubscribe])->assertOk();
        $this->postJson('/api/v2/subscription/unsubscribe', ['token' => $unsubscribe])->assertOk();
        self::assertSame('unsubscribed', DB::table('fiontech_subscriptions')->value('status'));
    }

    public static function subscriptionOrigins(): array
    {
        return [
            'production pair' => ['https://blog.sulfurfun.ru', 'https://fiontech.ru'],
            'backend changed' => ['http://127.0.0.1:18725/', 'https://fiontech.ru/'],
            'frontend changed' => ['https://blog.sulfurfun.ru/', 'http://127.0.0.1:18725/'],
        ];
    }

    #[DataProvider('invalidOrigins')]
    public function testInvalidSubscriptionOriginKeepsContactAndUnsubscribeAvailable(?string $origin): void
    {
        config(['app.url' => $origin, 'app.frontend_url' => $origin]);
        $data = $this->payload(['mail_data_consent' => true, 'mail_data_consent_version' => ConsentDocuments::version('mail-data')]);
        $this->postJson('/api/v2/contact-request', $data)->assertStatus(202);
        $id = DB::table('fiontech_deliveries')->where('kind', 'confirmation')->value('id');
        (new DeliverFiontechNotification($id))->handle();
        self::assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
        self::assertSame('pending', DB::table('fiontech_deliveries')->find($id)->status);
        $this->postJson('/api/v2/contact-request', $this->payload(['email' => null]))->assertStatus(202);
        self::assertSame(2, DB::table('fiontech_contacts')->count());
        $this->get('/api/v2/subscription/unsubscribe')->assertRedirect('https://fiontech.ru/subscription/unsubscribe/');
        $token = Crypt::decryptString(DB::table('fiontech_subscriptions')->value('confirm_secret'));
        $unsubscribe = $this->postJson('/api/v2/subscription/confirm', ['token' => $token, 'version' => ConsentDocuments::version('advertising')])->assertOk()->json('unsubscribe');
        config(['fiontech.subscription_enabled' => false]);
        $this->postJson('/api/v2/subscription/unsubscribe', ['token' => $unsubscribe])->assertOk();
    }

    public static function invalidOrigins(): array
    {
        return [
            [null], [''], ['https://blog.sulfurfun.ru'], ['https://untrusted.example.test'], ['https://user@blog.sulfurfun.ru'],
            ['https://blog.sulfurfun.ru?x=1'], ['https://blog.sulfurfun.ru#anything'],
            ['https://blog.sulfurfun.ru/path'], ['http://blog.sulfurfun.ru'], ['https://blog.sulfurfun.ru//'],
        ];
    }

    public function testBackendOriginIsNotValidFrontendNavigation(): void
    {
        config(['app.frontend_url' => 'https://blog.sulfurfun.ru']);
        file_put_contents($this->documentDirectory.'/advertising-consent.html', '<html><main><a href="/privacy/">Policy</a></main></html>');
        $this->registerTestBasis('advertising');
        $this->get('/api/v2/subscription/confirm')->assertRedirect('https://fiontech.ru/subscription/confirm/');
        $this->get('/api/v2/subscription/unsubscribe')->assertRedirect('https://fiontech.ru/subscription/unsubscribe/');
    }

    public function testSubscriptionCommandAndMultipartLifecycle(): void
    {
        $email = 'subscriber@example.test';
        $this->artisan('fiontech:subscription-test', ['email' => $email])->assertExitCode(1);
        $this->artisan('fiontech:subscription-test', ['email' => 'bad', '--yes' => true])->assertExitCode(1);
        $this->artisan('fiontech:subscription-test', ['email' => $email, '--yes' => true])->assertExitCode(0);
        $this->artisan('fiontech:subscription-test', ['email' => $email, '--yes' => true])->assertExitCode(1);
        self::assertSame(0, DB::table('fiontech_contacts')->count());
        Queue::assertPushed(DeliverFiontechNotification::class, 1);
        $id = DB::table('fiontech_deliveries')->value('id');
        (new DeliverFiontechNotification($id))->handle();
        $transport = Mail::mailer()->getSymfonyTransport();
        $mail = $transport->messages()->first()->getOriginalMessage();
        self::assertSame($email, $mail->getTo()[0]->getAddress());
        self::assertSame('Подтвердите подписку на письма Fiontech', $mail->getSubject());
        self::assertStringContainsString('multipart/alternative', $mail->toString());
        $html = $mail->getHtmlBody();
        $text = $mail->getTextBody();
        self::assertLessThan(50000, strlen($html));
        foreach ([$html, $text] as $body) {
            foreach (['Подтвердите подписку', 'Открыть условия подписки', 'Ссылка действует бессрочно', 'Если вы не запрашивали подписку', 'Без вашего подтверждения'] as $phrase) {
                self::assertStringContainsString($phrase, $body);
            }
            self::assertStringNotContainsString('{{', $body);
        }
        self::assertStringNotContainsString('24 часа', $html.$text);
        self::assertStringContainsString('display:none', $html);
        self::assertStringContainsString('alt="Fiontech"', $html);
        self::assertSame(1, preg_match('~https://fiontech.ru/subscription/confirm/#([a-f0-9]{64})~', $text, $match));
        self::assertStringContainsString('href="'.$match[0].'"', $html);
        $token = $match[1];
        $status = ['action' => 'confirm', 'token' => $token];
        $this->postJson('/api/v2/subscription/status', $status)->assertOk()->assertJson(['status' => 'pending']);
        self::assertCount(1, $transport->messages());
        $this->travel(2)->years();
        $this->artisan('fiontech:expire-pending')->assertExitCode(0);
        $this->postJson('/api/v2/subscription/status', $status)->assertOk()->assertJson(['status' => 'pending']);
        $confirm = ['token' => $token, 'version' => ConsentDocuments::version('advertising')];
        $unsubscribe = $this->postJson('/api/v2/subscription/confirm', $confirm)->assertOk()->json('unsubscribe');
        $this->postJson('/api/v2/subscription/confirm', $confirm)->assertStatus(422);
        $this->artisan('fiontech:subscription-test', ['email' => $email, '--yes' => true])->assertExitCode(1);
        Queue::assertPushed(DeliverFiontechNotification::class, 2);
        $news = DB::table('fiontech_deliveries')->where('kind', 'test-news')->sole();
        self::assertStringNotContainsString($unsubscribe, $news->secret);
        (new DeliverFiontechNotification($news->id))->handle();
        (new DeliverFiontechNotification($news->id))->handle();
        self::assertNull(DB::table('fiontech_deliveries')->find($news->id)->secret);
        self::assertCount(2, $transport->messages());
        $letter = $transport->messages()->last()->getOriginalMessage();
        self::assertSame($email, $letter->getTo()[0]->getAddress());
        self::assertStringContainsString('https://fiontech.ru/subscription/unsubscribe/#'.$unsubscribe, $letter->getTextBody());
        $this->travel(2)->years();
        $this->postJson('/api/v2/subscription/status', $status)->assertOk()->assertExactJson(['status' => 'active']);
        $this->postJson('/api/v2/subscription/status', ['action' => 'unsubscribe', 'token' => $unsubscribe])->assertOk()->assertJson(['status' => 'active']);
        $this->postJson('/api/v2/subscription/unsubscribe', ['token' => $unsubscribe])->assertOk();
        $this->postJson('/api/v2/subscription/status', $status)->assertOk()->assertJson(['status' => 'unsubscribed']);
        $this->postJson('/api/v2/subscription/confirm', $confirm)->assertStatus(422);
        self::assertSame(3, DB::table('fiontech_subscription_events')->count());
        $this->postJson('/api/v2/subscription/status', $status)->assertOk()->assertJson(['step' => 'permission']);
        $this->postJson('/api/v2/subscription/renew', ['token' => $token, 'mail_version' => 'old'])->assertStatus(422);
        $renew = ['token' => $token, 'mail_version' => ConsentDocuments::version('mail-data')];
        $this->postJson('/api/v2/subscription/renew', $renew)->assertOk();
        $this->postJson('/api/v2/subscription/renew', $renew)->assertOk();
        self::assertSame(4, DB::table('fiontech_subscription_events')->count());
        self::assertSame('unsubscribed', DB::table('fiontech_subscriptions')->value('status'));
        $this->postJson('/api/v2/subscription/confirm', $confirm)->assertStatus(422);
        $proof = $this->postJson('/api/v2/subscription/status', $status)->assertOk()->assertJson(['step' => 'advertising'])->json('renewal');
        $new = $this->postJson('/api/v2/subscription/confirm', $confirm + ['renewal' => $proof])->assertOk()->json('unsubscribe');
        self::assertNotSame($unsubscribe, $new);
        $this->postJson('/api/v2/subscription/status', $status)->assertOk()->assertExactJson(['status' => 'active']);
        self::assertSame(5, DB::table('fiontech_subscription_events')->count());
        Queue::assertPushed(DeliverFiontechNotification::class, 3);
        self::assertSame(1, DB::table('fiontech_deliveries')->where('kind', 'test-news')->where('status', 'pending')->count());
    }

    public function testNewsRotationAndManualTestDelivery(): void
    {
        $args = ['email' => 'synthetic@example.test', '--yes' => true];
        $this->artisan('fiontech:news-test', $args)->assertExitCode(1);
        $this->artisan('fiontech:subscription-test', $args)->assertExitCode(0);
        $this->artisan('fiontech:news-test', $args)->assertExitCode(1);
        $token = Crypt::decryptString(DB::table('fiontech_subscriptions')->value('confirm_secret'));
        $original = app(Subscriptions::class)->confirm($token, ConsentDocuments::version('advertising'));
        $this->artisan('fiontech:news-test', ['email' => $args['email']])->assertExitCode(1);
        $items = NewsDigest::items();
        self::assertCount(30, $items);
        self::assertCount(5, array_unique(array_column($items, 'url')));
        self::assertCount(30, array_unique(array_column($items, 'text')));
        for ($i = 1; $i <= 30; ++$i) {
            $this->artisan('fiontech:news-test', $args)->assertExitCode(0);
        }
        $rows = DB::table('fiontech_deliveries')->where('kind', 'test-news')->orderBy('id')->get();
        self::assertCount(31, $rows);
        foreach ($rows as $i => $row) {
            $payload = json_decode(Crypt::decryptString($row->secret), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($items[$i % 30], $payload['item']);
        }
        $this->postJson('/api/v2/subscription/status', ['action' => 'unsubscribe', 'token' => $original])->assertOk();
        $job = new DeliverFiontechNotification($rows[1]->id);
        config(['app.url' => 'https://invalid.example.test']);
        $job->handle();
        self::assertSame($rows[1]->secret, DB::table('fiontech_deliveries')->find($rows[1]->id)->secret);
        $this->travel(6)->minutes();
        config(['app.url' => 'https://blog.sulfurfun.ru']);
        $job->handle();
        $letter = Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        self::assertStringContainsString('multipart/alternative', $letter->toString());
        foreach ([$letter->getTextBody(), $letter->getHtmlBody()] as $body) {
            foreach (['Новость из мира AI', $items[1]['title'], $items[1]['text'], $items[1]['url'], 'Отписаться от рассылки', 'synthetic@example.test', 'owner@example.test', 'https://fiontech.ru/privacy/'] as $value) {
                self::assertStringContainsString($value, $body);
            }
        }
        self::assertSame(1, preg_match('~subscription/unsubscribe/#([a-f0-9]{64})~', $letter->getTextBody(), $match));
        $this->postJson('/api/v2/subscription/unsubscribe', ['token' => $match[1]])->assertOk();
        $this->artisan('fiontech:news-test', $args)->assertExitCode(1);
        self::assertSame('unsubscribed', DB::table('fiontech_subscriptions')->value('status'));
    }

    public function testOneClickHeadersAndUnsubscribeAreScopedToNews(): void
    {
        config(['app.url' => 'https://blog.sulfurfun.ru']);
        $this->artisan('fiontech:subscription-test', ['email' => 'synthetic@example.test', '--yes' => true])->assertExitCode(0);
        $token = Crypt::decryptString(DB::table('fiontech_subscriptions')->value('confirm_secret'));
        (new DeliverFiontechNotification(DB::table('fiontech_deliveries')->value('id')))->handle();
        $unsubscribe = app(Subscriptions::class)->confirm($token, ConsentDocuments::version('advertising'));
        (new DeliverFiontechNotification(DB::table('fiontech_deliveries')->where('kind', 'test-news')->value('id')))->handle();
        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        self::assertCount(2, $messages);
        $confirmation = $messages->first()->getOriginalMessage()->getHeaders();
        foreach (['Precedence', 'List-Unsubscribe', 'List-Unsubscribe-Post'] as $name) {
            self::assertFalse($confirmation->has($name));
        }
        $news = $messages->last()->getOriginalMessage();
        $headers = $news->getHeaders();
        self::assertSame('bulk', $headers->get('Precedence')->getBodyAsString());
        self::assertSame('List-Unsubscribe=One-Click', $headers->get('List-Unsubscribe-Post')->getBodyAsString());
        $link = $headers->get('List-Unsubscribe')->getBodyAsString();
        self::assertStringContainsString('List-Unsubscribe: '.$link, $news->toString());
        self::assertStringContainsString('List-Unsubscribe-Post: List-Unsubscribe=One-Click', $news->toString());
        self::assertMatchesRegularExpression('~^<https://blog[.]sulfurfun[.]ru/api/v2/subscription/one-click[?]ticket=[^>]+>$~D', $link);
        self::assertStringNotContainsString($unsubscribe, $link);
        self::assertStringNotContainsString('synthetic@example.test', $link);
        self::assertStringContainsString('https://fiontech.ru/subscription/unsubscribe/#'.$unsubscribe, $news->getTextBody());
        $path = substr($link, 1, -1);
        $payload = ['List-Unsubscribe' => 'One-Click'];
        $this->get($path)->assertStatus(405)->assertHeader('Cache-Control', 'no-store, private');
        $this->post($path)->assertStatus(400);
        $this->postJson($path, $payload)->assertStatus(400);
        $this->post($path, ['List-Unsubscribe' => 'wrong'])->assertStatus(400);
        $this->post($path.'x', $payload)->assertStatus(400);
        $this->post('/api/v2/subscription/one-click?ticket[]=bad', $payload)->assertStatus(400);
        $this->post($path, ['List-Unsubscribe' => ['One-Click']])->assertStatus(400);
        $this->post('/api/v2/subscription/one-click?ticket='.rawurlencode(Crypt::encryptString($token)), $payload)->assertStatus(400);
        self::assertSame('active', DB::table('fiontech_subscriptions')->value('status'));
        $this->post($path, $payload)->assertNoContent()->assertHeader('Cache-Control', 'no-store, private');
        $this->post($path, $payload, ['Content-Type' => 'multipart/form-data; boundary=test'])->assertNoContent();
        self::assertSame('unsubscribed', DB::table('fiontech_subscriptions')->value('status'));
        self::assertSame(1, DB::table('fiontech_subscription_events')->where('action', 'revoke')->count());
        $subscriptions = app(Subscriptions::class);
        self::assertTrue($subscriptions->renew($token, ConsentDocuments::version('mail-data')));
        $proof = $subscriptions->renewalProof($subscriptions->status($token, 'confirm'));
        self::assertNotNull($subscriptions->confirm($token, ConsentDocuments::version('advertising'), $proof));
        $this->post($path, $payload)->assertNoContent();
        self::assertSame('unsubscribed', DB::table('fiontech_subscriptions')->value('status'));
        self::assertSame(2, DB::table('fiontech_subscription_events')->where('action', 'revoke')->count());
    }

    public function testSubscriptionResetIsScopedAndRequiresExplicitDeletion(): void
    {
        $email = 'synthetic@example.test';
        $data = $this->payload(['mail_data_consent' => true, 'mail_data_consent_version' => ConsentDocuments::version('mail-data')]);
        $this->postJson('/api/v2/contact-request', $data)->assertStatus(202);
        $id = DB::table('fiontech_subscriptions')->value('id');
        $token = Crypt::decryptString(DB::table('fiontech_subscriptions')->value('confirm_secret'));
        $job = new DeliverFiontechNotification(DB::table('fiontech_deliveries')->where('subscription_id', $id)->value('id'));
        $job->handle();
        app(Subscriptions::class)->confirm($token, ConsentDocuments::version('advertising'));
        $this->artisan('fiontech:subscription-test', ['email' => 'other@example.test', '--yes' => true])->assertExitCode(0);
        $this->artisan('fiontech:subscription-reset', ['email' => $email])->assertExitCode(0);
        $this->artisan('fiontech:subscription-reset', ['email' => '*', '--yes' => true])->assertExitCode(1);
        self::assertSame(2, DB::table('fiontech_subscriptions')->count());
        self::assertSame(2, DB::table('fiontech_subscription_events')->where('subscription_id', $id)->count());
        $this->artisan('fiontech:subscription-reset', ['email' => strtoupper($email), '--yes' => true])->assertExitCode(0);
        self::assertSame(0, DB::table('fiontech_subscription_events')->where('subscription_id', $id)->count());
        self::assertSame(0, DB::table('fiontech_deliveries')->where('subscription_id', $id)->count());
        self::assertSame(1, DB::table('fiontech_contacts')->count());
        self::assertSame(2, DB::table('fiontech_deliveries')->whereNotNull('contact_id')->count());
        self::assertSame(Subscriptions::emailHash('other@example.test'), DB::table('fiontech_subscriptions')->sole()->email_hash);
        $this->artisan('fiontech:subscription-reset', ['email' => $email, '--yes' => true])->assertExitCode(0);
        $this->artisan('fiontech:subscription-test', ['email' => $email, '--yes' => true])->assertExitCode(0);
        self::assertSame(2, DB::table('fiontech_subscriptions')->count());
        self::assertNull(app(Subscriptions::class)->status($token, 'confirm'));
    }

    public function testSubscriptionResetBlocksInFlightDeliveryAndInvalidatesQueuedJob(): void
    {
        $args = ['email' => 'subscriber@example.test', '--yes' => true];
        $this->artisan('fiontech:subscription-test', $args)->assertExitCode(0);
        $id = DB::table('fiontech_deliveries')->value('id');
        DB::table('fiontech_deliveries')->where('id', $id)->update(['status' => 'processing']);
        $this->artisan('fiontech:subscription-reset', $args)->assertExitCode(1);
        self::assertSame(1, DB::table('fiontech_subscriptions')->count());
        DB::table('fiontech_deliveries')->where('id', $id)->update(['status' => 'pending']);
        $this->artisan('fiontech:subscription-reset', $args)->assertExitCode(0);
        (new DeliverFiontechNotification($id))->handle();
        self::assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
    }

    public function testUnsubscribeCancelsQueuedTestNews(): void
    {
        $this->artisan('fiontech:subscription-test', ['email' => 'synthetic@example.test', '--yes' => true])->assertExitCode(0);
        $token = Crypt::decryptString(DB::table('fiontech_subscriptions')->value('confirm_secret'));
        $unsubscribe = app(Subscriptions::class)->confirm($token, ConsentDocuments::version('advertising'));
        app(Subscriptions::class)->unsubscribe($unsubscribe);
        $news = DB::table('fiontech_deliveries')->where('kind', 'test-news')->sole();
        self::assertSame('cancelled', $news->status);
        self::assertNull($news->secret);
        (new DeliverFiontechNotification($news->id))->handle();
        self::assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
    }

    public function testOldNewsletterLinkCanCancelTheNextSubscription(): void
    {
        config(['app.url' => 'https://blog.sulfurfun.ru']);
        $args = ['email' => 'synthetic@example.test', '--yes' => true];
        $this->artisan('fiontech:subscription-test', $args)->assertExitCode(0);
        $this->issueNewsletter();
        $link = $this->newsletterToken();
        $this->postJson('/api/v2/subscription/unsubscribe', ['token' => $link])->assertOk();
        $this->travel(6)->minutes();
        $this->artisan('fiontech:subscription-test', $args)->assertExitCode(0);
        $this->issueNewsletter();
        self::assertNotSame($link, $this->newsletterToken());
        $this->postJson('/api/v2/subscription/status', ['action' => 'unsubscribe', 'token' => $link])
            ->assertOk()->assertJson(['status' => 'active'])
        ;
        $this->postJson('/api/v2/subscription/unsubscribe', ['token' => $link])->assertOk();
        self::assertSame('unsubscribed', DB::table('fiontech_subscriptions')->value('status'));
    }

    public function testOlderManualNewsletterCancelsPendingInvitationWithoutTouchingAnotherAddress(): void
    {
        config(['app.url' => 'https://blog.sulfurfun.ru']);
        $email = 'synthetic@example.test';
        $args = ['email' => $email, '--yes' => true];
        $this->artisan('fiontech:subscription-test', $args)->assertExitCode(0);
        $confirmation = Crypt::decryptString(DB::table('fiontech_subscriptions')->value('confirm_secret'));
        $this->issueNewsletter();
        $first = $this->newsletterToken();
        $this->artisan('fiontech:news-test', $args)->assertExitCode(0);
        (new DeliverFiontechNotification(DB::table('fiontech_deliveries')->latest('id')->value('id')))->handle();
        $second = $this->newsletterToken();
        self::assertNotSame($first, $second);

        // A simulated upgrade with links that were issued before the migration.
        $migration = require database_path('migrations/2026_12_30_000000_preserve_fiontech_unsubscribe_links.php');
        $migration->down();
        $migration->up();
        self::assertSame(2, DB::table('fiontech_unsubscribe_links')->count());
        $this->postJson('/api/v2/subscription/unsubscribe', ['token' => $confirmation])->assertStatus(422);
        $this->postJson('/api/v2/subscription/confirm', ['token' => $second, 'version' => ConsentDocuments::version('advertising')])->assertStatus(422);

        $this->postJson('/api/v2/subscription/unsubscribe', ['token' => $first])->assertOk();
        $this->travel(6)->minutes();
        $this->artisan('fiontech:subscription-test', $args)->assertExitCode(0);
        $this->artisan('fiontech:subscription-test', ['email' => 'other@example.test', '--yes' => true])->assertExitCode(0);
        $target = DB::table('fiontech_subscriptions')->where('email_hash', Subscriptions::emailHash($email));
        $newConfirmation = Crypt::decryptString($target->value('confirm_secret'));
        $this->get('/api/v2/subscription/unsubscribe')->assertRedirect();
        $this->postJson('/api/v2/subscription/status', ['action' => 'unsubscribe', 'token' => $second])->assertOk()->assertJson(['status' => 'pending']);
        self::assertSame('pending', $target->value('status'));
        $this->postJson('/api/v2/subscription/unsubscribe', ['token' => $second])->assertOk()->assertJson(['changed' => true]);
        $this->postJson('/api/v2/subscription/unsubscribe', ['token' => $second])->assertOk()->assertJson(['changed' => false]);
        $this->postJson('/api/v2/subscription/confirm', ['token' => $newConfirmation, 'version' => ConsentDocuments::version('advertising')])->assertStatus(422);
        self::assertSame('pending', DB::table('fiontech_subscriptions')->where('email_hash', Subscriptions::emailHash('other@example.test'))->value('status'));
        self::assertSame(2, DB::table('fiontech_subscription_events')->where('action', 'revoke')->count());
        $this->artisan('fiontech:subscription-reset', $args)->assertExitCode(0);
        self::assertSame(0, DB::table('fiontech_unsubscribe_links')->count());
        $this->postJson('/api/v2/subscription/unsubscribe', ['token' => $second])->assertStatus(422);
    }

    public function testPublicEmailUnsubscribeIsNeutralAndPreservesTheOlderTokenFlow(): void
    {
        $email = 'synthetic@example.test';
        $this->postJson('/api/v2/contact-request', $this->payload())->assertAccepted();
        DB::transaction(fn () => app(Subscriptions::class)->request($email, true));
        DB::transaction(fn () => app(Subscriptions::class)->request('second@example.test'));
        $row = DB::table('fiontech_subscriptions')->first();
        $confirmation = Crypt::decryptString($row->confirm_secret);
        $subscriptions = app(Subscriptions::class);
        $version = ConsentDocuments::version('advertising');
        $oldLink = $subscriptions->confirm($confirmation, $version);
        self::assertNotNull($oldLink);
        $delivery = DB::table('fiontech_deliveries')->where('kind', 'test-news')->first();
        self::assertSame('pending', $delivery->status);
        $endpoint = '/api/v2/subscription/unsubscribe-by-email';

        config(['fiontech.subscription_enabled' => false]);
        $this->getJson($endpoint)->assertStatus(405);
        self::assertSame('active', DB::table('fiontech_subscriptions')->find($row->id)->status);
        foreach ([' SYNTHETIC@example.test ', $email, 'missing@example.invalid'] as $address) {
            $response = $this->postJson($endpoint, ['email' => $address])->assertOk()->assertExactJson(['accepted' => true]);
            self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        }
        $events = DB::table('fiontech_subscription_events')->where('action', 'revoke');
        self::assertSame(1, (clone $events)->count());
        self::assertSame('public-email-form', (clone $events)->value('source'));
        self::assertSame(2, DB::table('fiontech_subscriptions')->count());
        self::assertSame('pending', DB::table('fiontech_subscriptions')->where('id', '!=', $row->id)->value('status'));
        self::assertSame(1, DB::table('fiontech_contacts')->count());
        self::assertSame(2, DB::table('fiontech_deliveries')->whereNotNull('contact_id')->where('status', 'pending')->count());
        self::assertSame('cancelled', DB::table('fiontech_deliveries')->find($delivery->id)->status);

        config(['fiontech.subscription_enabled' => true]);
        self::assertTrue($subscriptions->renew($confirmation, ConsentDocuments::version('mail-data')));
        self::assertNotNull($subscriptions->confirm($confirmation, $version, $subscriptions->renewalProof($subscriptions->status($confirmation, 'confirm'))));
        (new DeliverFiontechNotification($delivery->id))->handle();
        self::assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());
        $this->postJson('/api/v2/subscription/unsubscribe', ['token' => $oldLink])->assertOk()->assertJson(['changed' => true]);
        self::assertSame('unsubscribed', DB::table('fiontech_subscriptions')->find($row->id)->status);
        self::assertSame(2, $events->count());
    }

    public function testPublicEmailUnsubscribeCancelsPendingConfirmationAndRenewal(): void
    {
        $subscriptions = app(Subscriptions::class);
        $endpoint = '/api/v2/subscription/unsubscribe-by-email';
        $email = 'pending@example.test';
        $delivery = DB::transaction(fn () => $subscriptions->request($email));
        $token = Crypt::decryptString(DB::table('fiontech_subscriptions')->value('confirm_secret'));
        $this->postJson($endpoint, ['email' => $email])->assertOk();
        (new DeliverFiontechNotification($delivery))->handle();
        self::assertNull($subscriptions->status($token, 'confirm'));
        self::assertSame('cancelled', DB::table('fiontech_deliveries')->find($delivery)->status);
        self::assertCount(0, Mail::mailer()->getSymfonyTransport()->messages());

        $email = 'renew@example.test';
        DB::transaction(fn () => $subscriptions->request($email));
        $token = Crypt::decryptString(DB::table('fiontech_subscriptions')->where('email_hash', Subscriptions::emailHash($email))->value('confirm_secret'));
        $version = ConsentDocuments::version('advertising');
        $oldLink = $subscriptions->confirm($token, $version);
        self::assertTrue($subscriptions->unsubscribe($oldLink));
        self::assertTrue($subscriptions->renew($token, ConsentDocuments::version('mail-data')));
        $proof = $subscriptions->renewalProof($subscriptions->status($token, 'confirm'));
        self::assertNotNull($proof);
        $this->postJson($endpoint, ['email' => $email])->assertOk();
        self::assertNull($subscriptions->confirm($token, $version, $proof));
        self::assertSame('permission', $subscriptions->confirmationStep($subscriptions->status($token, 'confirm')));
    }

    public function testPublicEmailUnsubscribeRejectsInvalidInputAndDatabaseFailure(): void
    {
        $endpoint = '/api/v2/subscription/unsubscribe-by-email';
        $this->postJson($endpoint, [])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->postJson($endpoint, ['email' => 'not-an-email'])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->postJson($endpoint.'?email=test%40example.invalid', [])->assertUnprocessable()->assertJsonValidationErrors('email');
        Schema::drop('fiontech_subscriptions');
        $this->postJson($endpoint, ['email' => 'missing@example.invalid'])->assertStatus(503)->assertExactJson(['accepted' => false]);
    }

    public function testPublicEmailUnsubscribeLimitsNormalizedAddressesAndSourceIpsSeparately(): void
    {
        $endpoint = '/api/v2/subscription/unsubscribe-by-email';
        for ($attempt = 1; $attempt <= 3; ++$attempt) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.$attempt])
                ->postJson($endpoint, ['email' => 1 === $attempt ? ' TEST@example.invalid ' : 'test@example.invalid'])
                ->assertOk()
            ;
        }
        $response = $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.4'])
            ->postJson($endpoint, ['email' => 'test@example.invalid'])->assertTooManyRequests()
        ;
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        for ($attempt = 0; $attempt < 10; ++$attempt) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.20'])
                ->postJson($endpoint, ['email' => "synthetic{$attempt}@example.invalid"])
                ->assertOk()
            ;
        }
        $this->postJson($endpoint, ['email' => 'different@example.invalid'])->assertTooManyRequests();
        $this->postJson('/api/v2/subscription/unsubscribe', ['token' => str_repeat('a', 64)])->assertUnprocessable();
        self::assertSame(0, DB::table('fiontech_subscriptions')->count());
    }

    public function testEarlierUnsubscribeLinkCancelsNewPermissionAndInvalidatesItsProof(): void
    {
        $subscriptions = app(Subscriptions::class);
        DB::transaction(fn () => $subscriptions->request('synthetic@example.test'));
        $token = Crypt::decryptString(DB::table('fiontech_subscriptions')->value('confirm_secret'));
        $version = ConsentDocuments::version('advertising');
        $oldLink = $subscriptions->confirm($token, $version);
        self::assertTrue($subscriptions->unsubscribe($oldLink));
        $mailVersion = ConsentDocuments::version('mail-data');
        self::assertTrue($subscriptions->renew($token, $mailVersion));
        $staleProof = $subscriptions->renewalProof($subscriptions->status($token, 'confirm'));
        self::assertTrue($subscriptions->unsubscribe($oldLink));
        self::assertTrue($subscriptions->renew($token, $mailVersion));
        self::assertNull($subscriptions->confirm($token, $version, $staleProof));
        $proof = $subscriptions->renewalProof($subscriptions->status($token, 'confirm'));
        self::assertNotNull($subscriptions->confirm($token, $version, $proof));
        self::assertNull($subscriptions->confirm($token, $version, $proof));
    }

    private function issueNewsletter(): void
    {
        $confirmation = Crypt::decryptString(DB::table('fiontech_subscriptions')->value('confirm_secret'));
        $this->postJson('/api/v2/subscription/confirm', ['token' => $confirmation, 'version' => ConsentDocuments::version('advertising')])->assertOk();
        $id = DB::table('fiontech_deliveries')->where('kind', 'test-news')->latest('id')->value('id');
        (new DeliverFiontechNotification($id))->handle();
    }

    private function newsletterToken(): string
    {
        $mail = Mail::mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage();
        self::assertSame(1, preg_match('~subscription/unsubscribe/#([a-f0-9]{64})~', $mail->getTextBody(), $match));

        return $match[1];
    }

    private function registerTestBasis(string $purpose): void
    {
        $version = ConsentDocuments::version($purpose);
        config(["fiontech.subscription_legal_basis.{$purpose}.{$version}" => [
            'sha256_lf' => hash('sha256', ConsentDocuments::text($purpose)), 'laws' => [['law' => 'test']],
        ]]);
    }

    private function payload(array $overrides = []): array
    {
        return array_replace(['username' => 'SYNTHETIC_MARKER', 'message' => 'Synthetic https://example.test/', 'contact_method' => 'telegram', 'telegram' => 'synthetic_user', 'email' => 'synthetic@example.test', 'contact_consent' => true, 'contact_consent_version' => ConsentDocuments::version('contact'), 'mail_data_consent' => false, 'request_key' => (string) Str::uuid()], $overrides);
    }
}
