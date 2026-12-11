<?php

declare(strict_types=1);

return [
    'client_id' => env('PAYPAL_CLIENT_ID', ''),
    'secret' => env('PAYPAL_SECRET', ''),
    'mode' => env('PAYPAL_MODE') ?: 'sandbox',
    'webhook_id' => env('PAYPAL_WEBHOOK_ID', ''),
    'sandbox_base_url' => env('PAYPAL_SANDBOX_BASE_URL') ?: 'https://api-m.sandbox.paypal.com',
    'live_base_url' => env('PAYPAL_LIVE_BASE_URL') ?: 'https://api-m.paypal.com',
    'cache_store' => env('PAYPAL_CACHE_STORE') ?: null,
    'token_expiry_buffer' => env('PAYPAL_TOKEN_EXPIRY_BUFFER') !== null && env('PAYPAL_TOKEN_EXPIRY_BUFFER') !== ''
        ? (int) env('PAYPAL_TOKEN_EXPIRY_BUFFER') : 30,
    'timeout' => env('PAYPAL_TIMEOUT') !== null && env('PAYPAL_TIMEOUT') !== ''
        ? (int) env('PAYPAL_TIMEOUT') : 30,
    'connect_timeout' => env('PAYPAL_CONNECT_TIMEOUT') !== null && env('PAYPAL_CONNECT_TIMEOUT') !== ''
        ? (int) env('PAYPAL_CONNECT_TIMEOUT') : 10,
];
