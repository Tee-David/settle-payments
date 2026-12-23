<?php

return [

    /*
    | Currencies an invoice may be raised in. Amounts are always stored as integers in the
    | currency's minor unit (kobo for NGN, cents for USD), so no money ever passes through a float.
    */
    'currencies' => ['NGN', 'USD'],

    /*
    | How long a pay link stays valid after it is made.
    */
    'pay_link_days' => 7,

    'webhooks' => [
        // Real webhook bodies are a few kilobytes. Anything bigger is refused before it is read.
        'max_bytes' => 64 * 1024,

        // A signed webhook timestamp older or newer than this is refused, so a captured request
        // cannot be replayed later. Keep the server clock in sync (NTP) for this to work.
        'tolerance_seconds' => 300,

        // Requests a minute from one provider and address before throttling starts.
        'per_minute' => 300,

        // Stored webhook events are deleted after this many days, once they are settled or ignored.
        'keep_days' => 90,
    ],

    'paystack' => [
        'secret_key' => env('PAYSTACK_SECRET_KEY', ''),
        // The webhook signing secret (whsec_...) from Developers > API configuration. Once it is
        // set, only the timestamped Paystack-Signature header is accepted. Without it, the older
        // x-paystack-signature header, keyed with the secret key, is used.
        'webhook_secret' => env('PAYSTACK_WEBHOOK_SECRET', ''),
        'base_url' => env('PAYSTACK_BASE_URL', 'https://api.paystack.co'),
    ],

    'flutterwave' => [
        'secret_key' => env('FLUTTERWAVE_SECRET_KEY', ''),
        // The "secret hash" set under Settings > Webhooks in the Flutterwave dashboard. Flutterwave
        // signs webhooks with it; it is not the API key.
        'webhook_hash' => env('FLUTTERWAVE_WEBHOOK_HASH', ''),
        'base_url' => env('FLUTTERWAVE_BASE_URL', 'https://api.flutterwave.com'),
    ],

];
