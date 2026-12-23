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

    'paystack' => [
        'secret_key' => env('PAYSTACK_SECRET_KEY', ''),
        'base_url' => env('PAYSTACK_BASE_URL', 'https://api.paystack.co'),
    ],

    'flutterwave' => [
        'secret_key' => env('FLUTTERWAVE_SECRET_KEY', ''),
        'base_url' => env('FLUTTERWAVE_BASE_URL', 'https://api.flutterwave.com'),
    ],

];
