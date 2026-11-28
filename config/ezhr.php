<?php

return [
    /*
    | Where EZ HR runs, with no trailing slash (for example https://api.ezhr.com).
    */
    'base_url' => env('EZHR_BASE_URL'),

    /*
    | The keys from your EZ HR Organization panel, SDK page. Keep the secret on the server only.
    */
    'client_key' => env('EZHR_CLIENT_KEY'),
    'secret_key' => env('EZHR_SECRET_KEY'),

    /*
    | The host this app runs on. EZ HR compares it with the domain you gave the key.
    | Defaults to the host of APP_URL.
    */
    'app_host' => env('EZHR_APP_HOST'),

    'timeout' => (int) env('EZHR_TIMEOUT', 30),
    'connect_timeout' => (int) env('EZHR_CONNECT_TIMEOUT', 10),

    /*
    | Retries after a connection error, 429, 502, 503 or 504. Only requests that are safe to repeat:
    | GET, PUT, DELETE, or a POST that carries an idempotency key.
    */
    'retries' => (int) env('EZHR_RETRIES', 2),

    /*
    | The cache store that keeps the 15 minute token (null = the default store).
    */
    'cache_store' => env('EZHR_CACHE_STORE'),
    'cache_prefix' => env('EZHR_CACHE_PREFIX', 'ezhr'),

    'user_agent_suffix' => env('EZHR_USER_AGENT_SUFFIX'),

    /*
    | A SaaS partner that signs up its own tenants: one key and secret from EZ HR Platform Admin, and the signing
    | secret of your webhook. The client_key and secret_key above are for one organization; these are for a partner.
    */
    'partner_key' => env('EZHR_PARTNER_KEY'),
    'partner_secret' => env('EZHR_PARTNER_SECRET'),
    'webhook_secret' => env('EZHR_WEBHOOK_SECRET'),
];
