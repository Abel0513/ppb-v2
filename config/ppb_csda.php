<?php

return [
    'report_url' => env('PPB_CSDA_REPORT_URL'),
    'report_token' => env('PPB_CSDA_REPORT_TOKEN'),
    'token' => env('PPB_CSDA_API_TOKEN', ''),
    'ips' => array_map('trim', explode(',', (string) env('PPB_CSDA_API_IPS', ''))),
];
