<?php

namespace App\Services\Fiontech;

use Illuminate\Support\Facades\DB;

class ConsentDocuments
{
    public static function testMode(): bool
    {
        return app()->environment('testing') && true === config('fiontech.test_mode');
    }

    public static function enabled(string $feature): bool
    {
        if (true !== config('fiontech.'.$feature.'_enabled')) {
            return false;
        }
        if (self::testMode()) {
            return true;
        }

        return app()->environment('production') && true === config('fiontech.documents_approved')
            && !collect(config('fiontech.versions'))->contains(fn ($version) => str_contains($version, 'draft'));
    }

    public static function version(string $purpose): string
    {
        return config('fiontech.versions.'.$purpose);
    }

    public static function text(string $purpose): string
    {
        $path = config('fiontech.documents_path');
        if (!$path || !in_array($purpose, ['contact', 'mail-data', 'advertising', 'analytics'], true)) {
            throw new \RuntimeException('Consent document unavailable');
        }
        $file = $path.'/'.$purpose.'-consent.html';
        if (!is_file($file) || !is_readable($file)) {
            throw new \RuntimeException('Consent document unavailable');
        }
        $text = file_get_contents($file);
        if (false === $text || '' === $text) {
            throw new \RuntimeException('Consent document unavailable');
        }

        return $text;
    }

    public static function archive(string $purpose): string
    {
        $version = self::version($purpose);
        $text = self::text($purpose);
        $hash = hash('sha256', $text);
        $metadata = [];
        if (in_array($purpose, ['mail-data', 'advertising'], true)) {
            $entry = config('fiontech.subscription_legal_basis')[$purpose][$version] ?? null;
            if (!$entry || hash('sha256', str_replace("\r\n", "\n", $text)) !== $entry['sha256_lf']) {
                throw new \RuntimeException('Subscription document requires a reviewed legal basis');
            }
            $metadata['legal_basis'] = json_encode($entry['laws'], JSON_THROW_ON_ERROR);
        }
        DB::table('fiontech_consent_documents')->insertOrIgnore($metadata + [
            'purpose' => $purpose, 'version' => $version, 'sha256' => $hash, 'document' => $text,
        ]);
        $stored = DB::table('fiontech_consent_documents')->where('purpose', $purpose)->where('version', $version)->value('sha256');
        if ($stored !== $hash) {
            throw new \RuntimeException('Consent version must change when text changes');
        }

        return $version;
    }
}
