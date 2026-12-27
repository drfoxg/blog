<?php

namespace App\Services\Fiontech;

class LinkOrigins
{
    public static function trusted(mixed $value, string $expectedOrigin): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $origin = str_ends_with($value, '/') ? substr($value, 0, -1) : $value;
        $allowed = [$expectedOrigin];
        if (ConsentDocuments::testMode()) {
            $allowed[] = 'http://127.0.0.1:18725';
        }

        return in_array($origin, $allowed, true) ? $origin : null;
    }
}
