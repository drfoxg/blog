<?php

// Keep historical entries. The checksum identifies the published HTML with LF line endings.
$personal = [
    'law' => '152-ФЗ', 'title' => 'О персональных данных', 'law_date' => '2006-07-27',
    'articles' => ['6 ч. 1 п. 1', '9 ч. 1–3', '15 ч. 1–2', '21'],
    'revision_date' => '2026-07-26', 'revision_act' => '265-ФЗ',
    'revision_act_published_at' => '2026-07-26',
    'publication' => 'https://publication.pravo.gov.ru/document/0001202607260024',
    'separate_consent' => ['amendment' => '156-ФЗ, ст. 5', 'effective_from' => '2025-09-01'],
];
$advertising = [
    'law' => '38-ФЗ', 'title' => 'О рекламе', 'law_date' => '2006-03-13',
    'articles' => ['18 ч. 1'], 'revision_date' => '2026-08-04', 'revision_act' => '283-ФЗ',
    'revision_act_published_at' => '2026-08-04',
    'publication' => 'https://publication.pravo.gov.ru/document/0001202608040008',
];

return [
    'mail-data' => [
        '2026-12-21-r3' => ['sha256_lf' => '6d8298cc034ccb0498b20a1c291519648169aed45c41a4d0fc897858960582e1', 'laws' => [$personal]],
        '2026-12-28-r4' => ['sha256_lf' => 'af0ee420de91a0483bf2ab98a782fb4b5b5209f8308227585af2dba6df8c9e9d', 'laws' => [$personal]],
        'mail-data-r5' => ['sha256_lf' => '2b019b37f9334465333cc51b944b4d873099ccf2cd8c752e453ae5d14646ad2a', 'laws' => [$personal]],
    ],
    'advertising' => [
        '2026-12-21-r3' => ['sha256_lf' => '701908f5a0bd0087cb1f767d880f59da4609912afe2bb9bdc8d5b56fe964596e', 'laws' => [$advertising, $personal]],
        'advertising-r4' => ['sha256_lf' => '5f100fafb5237a79d0f55818b98d912a5e3f91bc6bd85a26a16b42308b20df08', 'laws' => [$advertising, $personal]],
    ],
];
