<?php

// Channel endpoints, credentials and rate limits. Locally every base URL points at the simulator (sim/).
// Limits come from each provider's docs; where a provider does not publish one, the value is ours and says so.
return [
    'shopify' => [
        'base_url' => env('SHOPIFY_BASE_URL', 'http://sim:4010/shopify'),
        'api_version' => '2026-10',
        'access_token' => env('SHOPIFY_ACCESS_TOKEN', 'shpat_local_only'),
        'webhook_secret' => env('SHOPIFY_WEBHOOK_SECRET', 'shpss_local_only'),
        // Standard plan: 2,000-point bucket, 100 points/s restore (shopify.dev, GraphQL Admin rate limits).
        'bucket_points' => (int) env('SHOPIFY_BUCKET_POINTS', 2000),
        'restore_per_second' => (int) env('SHOPIFY_RESTORE_PER_SECOND', 100),
        'mutation_cost' => 10,
    ],

    'tiktok' => [
        'base_url' => env('TIKTOK_BASE_URL', 'http://sim:4010/tiktok'),
        'app_key' => env('TIKTOK_APP_KEY', 'local_app_key'),
        'app_secret' => env('TIKTOK_APP_SECRET', 'local_app_secret'),
        'access_token' => env('TIKTOK_ACCESS_TOKEN', 'TTP_local_only'),
        'shop_cipher' => env('TIKTOK_SHOP_CIPHER', 'GCP_local_cipher'),
        // TikTok does not publish a per-API QPS in the pages we could read. The simulator enforces 10/s; we run at 9/s:
        // 10% under the limit, so clock skew between our bucket and theirs does not cost refused calls.
        'qps' => (int) env('TIKTOK_QPS', 9),
        'throttle_codes' => array_map('intval', explode(',', env('TIKTOK_THROTTLE_CODES', '36009004'))),
    ],

    'amazon' => [
        'base_url' => env('AMAZON_BASE_URL', 'http://sim:4010/amazon'),
        'lwa_url' => env('AMAZON_LWA_URL', 'http://sim:4010/amazon/auth/o2/token'),
        'client_id' => env('AMAZON_CLIENT_ID', 'amzn1.application-oa2-client.local'),
        'client_secret' => env('AMAZON_CLIENT_SECRET', 'local_only'),
        'refresh_token' => env('AMAZON_REFRESH_TOKEN', 'Atzr|local_only'),
        'seller_id' => env('AMAZON_SELLER_ID', 'A1LOCALSELLER'),
        'marketplace_id' => env('AMAZON_MARKETPLACE_ID', 'ATVPDKIKX0DER'),
        // Usage plans (developer-docs.amazon): patchListingsItem 5 rps burst 5; searchOrders 0.0056 rps burst 20.
        // We run 10% under (4.5 rps), as for TikTok, so clock skew does not cost refused calls.
        'patch_rps' => (float) env('AMAZON_PATCH_RPS', 4.5),
        'patch_burst' => (int) env('AMAZON_PATCH_BURST', 5),
        'search_rps' => (float) env('AMAZON_SEARCH_RPS', 0.0056),
        'search_burst' => (int) env('AMAZON_SEARCH_BURST', 20),
    ],
];
