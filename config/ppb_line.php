<?php

return [
    'enabled' => env('PPB_LINE_LOGIN_ENABLED', false),
    'mode' => env('PPB_LINE_MODE', 'test'),
    'provider_id' => env('PPB_LINE_PROVIDER_ID', ''),
    'channel_id' => env('PPB_LINE_CHANNEL_ID', ''), // LINE Login channel, not Messaging API channel.
    'channel_secret' => env('PPB_LINE_CHANNEL_SECRET', ''),
    'liff_id' => env('PPB_LINE_LIFF_ID', ''),
    'messaging_channel_id' => env('PPB_LINE_MESSAGING_CHANNEL_ID', ''),
    'messaging_api_token' => env('PPB_LINE_MESSAGING_API_TOKEN', ''), // Reserved; login never sends messages.
    'production_provider_id' => env('PPB_LINE_PRODUCTION_PROVIDER_ID', ''),
    'production_channel_id' => env('PPB_LINE_PRODUCTION_CHANNEL_ID', ''),
    'test_analyst_ids' => array_values(array_filter(array_map(
        static fn ($id) => preg_match('/^[1-9][0-9]*$/D', trim($id)) ? (int) trim($id) : null,
        explode(',', (string) env('PPB_LINE_TEST_ANALYST_IDS', '')),
    ))),
];
