<?php

return [
    'documents_path' => env('FIONTECH_DOCUMENTS_PATH'),
    'documents_approved' => env('FIONTECH_DOCUMENTS_APPROVED', false),
    'contact_enabled' => env('FIONTECH_CONTACT_ENABLED', false),
    'subscription_enabled' => env('FIONTECH_SUBSCRIPTION_ENABLED', false),
    'analytics_enabled' => env('FIONTECH_ANALYTICS_ENABLED', false),
    'mail_enabled' => env('FIONTECH_MAIL_ENABLED', false),
    'telegram_enabled' => env('FIONTECH_TELEGRAM_ENABLED', false),
    'test_mode' => env('FIONTECH_TEST_MODE', false),
    'mail_to' => env('FIONTECH_MAIL_TO', 'fiontech.ru@yandex.ru'),
    'mail_from' => env('FIONTECH_MAIL_FROM', env('MAIL_FROM_ADDRESS')),
    'versions' => [
        'contact' => env('FIONTECH_CONTACT_VERSION', '2026-12-20-r2-draft'),
        'mail-data' => env('FIONTECH_MAIL_DATA_VERSION', '2026-12-20-r2-draft'),
        'advertising' => env('FIONTECH_ADVERTISING_VERSION', '2026-12-20-r2-draft'),
        'analytics' => env('FIONTECH_ANALYTICS_VERSION', '2026-12-20-r2-draft'),
    ],
];
