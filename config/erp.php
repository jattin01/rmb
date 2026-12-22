<?php

/*
| RMB ERP (RMB Integration API v2.0, 15 Dec 2026): read-only GET, JSON, header X-API-Key.
|
| The key is issued by RMB IT separately and lives only in .env: never in the database in clear, in the code, in a log
| or in a message. Until RMB gives the key, the "mock ERP" below answers like the real API so work can go on.
*/
return [
    // api-rmb.rmbreadymix.com is the hostname in RMB's v3.0 document (22 Dec 2026) and the one that answers;
    // rmb-api.rmbreadymix.com (named in the v2.0 sections) does not resolve.
    'base_url' => env('ERP_BASE_URL', 'https://api-rmb.rmbreadymix.com'),
    'api_key'  => env('ERP_API_KEY'),

    'timeout'         => (int) env('ERP_TIMEOUT', 30),
    'connect_timeout' => (int) env('ERP_CONNECT_TIMEOUT', 10),

    // RMB's limit is 60 requests a minute; the client stays under it and waits when it would pass it.
    'requests_per_minute' => (int) env('ERP_REQUESTS_PER_MINUTE', 55),
    // 429, server errors and connection problems: number of tries, and the first wait in seconds (doubled each time
    // unless the answer says when to come back).
    'retries'       => 4,
    'retry_seconds' => 2,

    // 1 to 500. Records are always fetched in full (the API has no date filter), page after page.
    'page_size' => 500,

    // The eight read-only resources.
    'resources' => [
        'customers', 'projects', 'mixes', 'sales-orders', 'delivery-notes', 'truck-mixers', 'pumps', 'pump-movements',
    ],

    // Only these two companies are in the API's scope (AD_BR_CODE).
    'companies' => ['RMBG', 'RMBR'],

    // A copy of the API inside this app, for work and tests without the real key. Never in production.
    // Set ERP_BASE_URL to <app url>/mock-erp, ERP_API_KEY to the mock key and ERP_MOCK_ENABLED=true.
    'mock' => [
        'enabled' => (bool) env('ERP_MOCK_ENABLED', false),
        'key'     => env('ERP_MOCK_KEY', 'mock-erp-key'),
    ],
];
