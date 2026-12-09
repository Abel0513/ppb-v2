<?php

return [
    'webhook_enabled' => env('PPB_LINE_WEBHOOK_ENABLED', false),
    'messaging_send_enabled' => env('PPB_LINE_MESSAGING_SEND_ENABLED', false),
    'messaging_channel_secret' => env('PPB_LINE_MESSAGING_CHANNEL_SECRET', ''),
    'production_messaging_channel_id' => env('PPB_LINE_PRODUCTION_MESSAGING_CHANNEL_ID', ''),
    'webhook_destination' => env('PPB_LINE_WEBHOOK_DESTINATION', ''),
    // Empty until the owner supplies the verified legacy words. Never invent trigger text.
    'webhook_schedule_keyword' => env('PPB_LINE_WEBHOOK_SCHEDULE_KEYWORD', ''),
    'webhook_menu_keyword' => env('PPB_LINE_WEBHOOK_MENU_KEYWORD', ''),
    'temporary_names' => array_values(array_filter(explode('|', (string) env('PPB_LINE_TEMPORARY_NAMES', '')))),
    'enabled' => env('PPB_LINE_LOGIN_ENABLED', false),
    'gpt_scoring_enabled' => env('PPB_LINE_GPT_SCORING_ENABLED', false),
    'wp_publish_enabled' => env('PPB_LINE_WP_PUBLISH_ENABLED', false),
    'gpt_api_key' => env('PPB_LINE_GPT_API_KEY', ''),
    'gpt_adjustment_enabled' => env('PPB_LINE_GPT_ADJUSTMENT_ENABLED', false),
    'gpt_adjustment_model' => env('PPB_LINE_GPT_ADJUSTMENT_MODEL', ''),
    'gpt_model' => env('PPB_LINE_GPT_MODEL', ''),
    'wp_site' => env('PPB_LINE_WP_SITE', ''),
    'wp_user' => env('PPB_LINE_WP_USER', ''),
    'wp_app_password' => env('PPB_LINE_WP_APP_PASSWORD', ''),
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
    'messaging_api_token' => env('PPB_LINE_MESSAGING_API_TOKEN', ''), // Login never sends messages; webhook has a separate send flag.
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
