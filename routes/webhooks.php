<?php

use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

// Loaded without the "web" middleware group: no session, no cookies and no CSRF token. The
// provider's signature is what lets a request in.
Route::post('/webhooks/{provider}', WebhookController::class)
    ->whereIn('provider', ['paystack', 'flutterwave'])
    ->middleware('throttle:webhooks')
    ->name('webhooks');
