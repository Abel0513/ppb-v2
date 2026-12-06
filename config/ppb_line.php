<?php

return [
    'enabled' => env('PPB_LINE_LOGIN_ENABLED', false),
    'mode' => env('PPB_LINE_MODE', 'test'),
    'provider_id' => env('PPB_LINE_PROVIDER_ID', ''),
    'channel_id' => env('PPB_LINE_CHANNEL_ID', ''), // LINE Login channel, not Messaging API channel.
    'channel_secret' => env('PPB_LINE_CHANNEL_SECRET', ''),
    'liff_id' => env('PPB_LINE_LIFF_ID', ''),
    'liff_ids' => [
        'analyst' => env('PPB_LINE_LIFF_ANALYST_ID', env('PPB_LINE_LIFF_ID', '')),
        'schedule' => env('PPB_LINE_LIFF_SCHEDULE_ID', ''),
        'upload' => env('PPB_LINE_LIFF_UPLOAD_ID', ''),
        'longtext' => env('PPB_LINE_LIFF_LONGTEXT_ID', ''),
        'stats' => env('PPB_LINE_LIFF_STATS_ID', ''),
    ],
    'request_openid' => env('PPB_LINE_REQUEST_OPENID', false),
    'messaging_channel_id' => env('PPB_LINE_MESSAGING_CHANNEL_ID', ''),
    'messaging_api_token' => env('PPB_LINE_MESSAGING_API_TOKEN', ''), // Reserved; login never sends messages.
    'production_provider_id' => env('PPB_LINE_PRODUCTION_PROVIDER_ID', ''),
    'production_channel_id' => env('PPB_LINE_PRODUCTION_CHANNEL_ID', ''),
    'production_analyst_ids' => array_values(array_filter(array_map(
        static fn ($id) => preg_match('/^[1-9][0-9]*$/D', trim($id)) ? (int) trim($id) : null,
        explode(',', (string) env('PPB_LINE_PRODUCTION_ANALYST_IDS', '')),
    ))),
    'production_allowlist_configured' => trim((string) env('PPB_LINE_PRODUCTION_ANALYST_IDS', '')) !== '',
    'pdftotext_binary' => env('PPB_LINE_PDFTOTEXT_BINARY', '/usr/bin/pdftotext'),
    'prlimit_binary' => env('PPB_LINE_PRLIMIT_BINARY', '/usr/bin/prlimit'),
    'test_analyst_ids' => array_values(array_filter(array_map(
        static fn ($id) => preg_match('/^[1-9][0-9]*$/D', trim($id)) ? (int) trim($id) : null,
        explode(',', (string) env('PPB_LINE_TEST_ANALYST_IDS', '')),
    ))),
];
