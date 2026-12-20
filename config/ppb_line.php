<?php

return [
    'admin_production_bind_enabled' => env('PPB_LINE_ADMIN_PRODUCTION_BIND_ENABLED', false),
    'long_number_swap_enabled' => env('PPB_LONG_NUMBER_SWAP_ENABLED', false),
    'expert_window_publish_enabled' => env('PPB_EXPERT_WINDOW_PUBLISH_ENABLED', false),
    'wp_expert_rest_base' => env('PPB_LINE_WP_EXPERT_REST_BASE', ''),
    'standalone_category_templates' => [376 => 27624],
    'standalone_default_template' => 20855,
    'standalone_tags' => [145,151,119],
    'standalone_author_picker_analyst_ids' => array_values(array_filter(array_map(
        static fn($id) => preg_match('/^[1-9][0-9]*$/D',trim($id)) ? (int)trim($id) : null,
        explode(',',(string)env('PPB_LINE_STANDALONE_AUTHOR_PICKER_IDS','3,5,35,49')),
    ))),
    'archive_retention_months' => 24,
    'webhook_enabled' => env('PPB_LINE_WEBHOOK_ENABLED', false),
    'reminder_groups' => [
        'level_0' => env('PPB_LINE_REMINDER_GROUP_LEVEL_0', ''),
        'level_1' => env('PPB_LINE_REMINDER_GROUP_LEVEL_1', ''),
    ],
    'messaging_send_enabled' => env('PPB_LINE_MESSAGING_SEND_ENABLED', false),
    'messaging_channel_secret' => env('PPB_LINE_MESSAGING_CHANNEL_SECRET', ''),
    'production_messaging_channel_id' => env('PPB_LINE_PRODUCTION_MESSAGING_CHANNEL_ID', ''),
    'webhook_destination' => env('PPB_LINE_WEBHOOK_DESTINATION', ''),
    // PIP:162,283,266: owner-verified legacy triggers; delivery flags remain disabled.
    'webhook_schedule_keyword' => env('PPB_LINE_WEBHOOK_SCHEDULE_KEYWORD', '查詢班表'),
    'webhook_menu_keyword' => env('PPB_LINE_WEBHOOK_MENU_KEYWORD', '/help'),
    'temporary_names' => array_values(array_filter(explode('|', (string) env('PPB_LINE_TEMPORARY_NAMES', '暫存')))),
    'enabled' => env('PPB_LINE_LOGIN_ENABLED', false),
    'gpt_scoring_enabled' => env('PPB_LINE_GPT_SCORING_ENABLED', false),
    // ADM:1460-1467,1754-1757 / WPF:1084-1092: independent production-only opt-in.
    'wp_delete_enabled' => env('PPB_LINE_WP_DELETE_ENABLED', false),
    'wp_publish_enabled' => env('PPB_LINE_WP_PUBLISH_ENABLED', false),
    'gpt_api_key' => env('PPB_LINE_GPT_API_KEY', ''),
    'gpt_adjustment_enabled' => env('PPB_LINE_GPT_ADJUSTMENT_ENABLED', false),
    'gpt_adjustment_model' => env('PPB_LINE_GPT_ADJUSTMENT_MODEL', 'gpt-5.4'),
    // LLF:977 / WPF:1412. Neither model enables the independent scoring flag.
    'gpt_scoring_liff_model' => env('PPB_LINE_GPT_SCORING_LIFF_MODEL', 'gpt-4o'),
    'gpt_scoring_message_model' => env('PPB_LINE_GPT_SCORING_MESSAGE_MODEL', 'gpt-5.4'),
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
