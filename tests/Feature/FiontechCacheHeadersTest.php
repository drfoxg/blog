<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
class FiontechCacheHeadersTest extends TestCase
{
    public function testPrivateRoutesHaveNoStoreEvenForErrors(): void
    {
        config(['cache.default' => 'array', 'fiontech.test_mode' => false, 'fiontech.subscription_enabled' => false]);
        $responses = [
            $this->getJson('/api/v2/form-config'),
            $this->postJson('/api/v2/contact-request', [])->assertStatus(422),
            $this->postJson('/api/v2/analytics-consent', [])->assertStatus(403),
            $this->get('/api/v2/subscription/confirm')->assertNotFound(),
            $this->get('/api/v2/subscription/unsubscribe')->assertRedirect(),
            $this->postJson('/api/v2/subscription/status', [])->assertStatus(422),
            $this->postJson('/api/v2/subscription/confirm', [])->assertStatus(422),
            $this->postJson('/api/v2/subscription/unsubscribe', [])->assertStatus(422),
        ];
        foreach ($responses as $response) {
            self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        }
        $legacy = $this->postJson('/api/v1/feedback', [])->assertStatus(422);
        self::assertStringNotContainsString('no-store', $legacy->headers->get('Cache-Control'));
    }

    public function testThrottledContactRequestsAreNotCacheable(): void
    {
        config(['cache.default' => 'array', 'fiontech.test_mode' => false]);
        for ($i = 0; $i < 5; ++$i) {
            $this->postJson('/api/v2/contact-request', [])->assertStatus(422);
        }
        $response = $this->postJson('/api/v2/contact-request', [])->assertStatus(429);
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function testPersistedContactResponseUsesNoStore(): void
    {
        $directory = storage_path('framework/testing/a5-'.Str::uuid());
        mkdir($directory, 0o700, true);
        file_put_contents($directory.'/contact-consent.html', '<html><body>Synthetic consent</body></html>');

        try {
            config([
                'app.key' => 'base64:'.base64_encode(random_bytes(32)),
                'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
                'cache.default' => 'array', 'fiontech.test_mode' => true, 'fiontech.contact_enabled' => true,
                'fiontech.mail_enabled' => false, 'fiontech.telegram_enabled' => false,
                'fiontech.documents_path' => $directory,
            ]);
            (require database_path('migrations/2026_12_20_000000_create_fiontech_contact_tables.php'))->up();
            Queue::fake();
            $response = $this->postJson('/api/v2/contact-request', [
                'username' => 'Synthetic User', 'message' => 'Synthetic message', 'contact_method' => 'telegram',
                'telegram' => 'synthetic_user', 'request_key' => (string) Str::uuid(),
                'contact_consent' => true, 'contact_consent_version' => config('fiontech.versions.contact'),
                'mail_data_consent' => false,
            ])->assertStatus(202)->assertJson(['accepted' => true]);
            self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        } finally {
            unlink($directory.'/contact-consent.html');
            rmdir($directory);
        }
    }
}
