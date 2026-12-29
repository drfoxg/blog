<?php

return [
    'documents_path' => env('FIONTECH_DOCUMENTS_PATH', resource_path('fiontech/consents')),
    'documents_approved' => env('FIONTECH_DOCUMENTS_APPROVED', false),
    'contact_enabled' => env('FIONTECH_CONTACT_ENABLED', false),
    'subscription_enabled' => env('FIONTECH_SUBSCRIPTION_ENABLED', false),
    'analytics_enabled' => env('FIONTECH_ANALYTICS_ENABLED', false),
    'mail_enabled' => env('FIONTECH_MAIL_ENABLED', false),
    'telegram_enabled' => env('FIONTECH_TELEGRAM_ENABLED', false),
    'test_mode' => env('FIONTECH_TEST_MODE', false),
    'mail_to' => env('FIONTECH_MAIL_TO', 'fiontech.ru@yandex.ru'),
    'mail_from' => env('FIONTECH_MAIL_FROM', env('MAIL_FROM_ADDRESS')),
    'subscription_legal_basis' => require resource_path('fiontech/subscription-legal-basis.php'),
    'versions' => [
        'contact' => env('FIONTECH_CONTACT_VERSION', '2026-12-21-r3'),
        'mail-data' => env('FIONTECH_MAIL_DATA_VERSION', 'mail-data-r5'),
        'advertising' => env('FIONTECH_ADVERTISING_VERSION', 'advertising-r4'),
        'analytics' => env('FIONTECH_ANALYTICS_VERSION', '2026-12-21-r3'),
    ],
];
