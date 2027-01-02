<?php

return [
    'recheck_days' => (int) env('PPB_JBOT_RECHECK_DAYS', 3),
    'report_url' => env('PPB_CSDA_REPORT_URL'),
    'report_resolve' => env('PPB_CSDA_REPORT_RESOLVE'),
    'report_token' => env('PPB_CSDA_REPORT_TOKEN'),
    'token' => env('PPB_CSDA_API_TOKEN', ''),
    'ips' => array_map('trim', explode(',', (string) env('PPB_CSDA_API_IPS', ''))),
];
