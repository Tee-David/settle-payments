<?php

use App\Http\Controllers\PayController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => response()->json(['name' => config('app.name')]));

// Pay links are signed URLs made by `php artisan invoices:create`. Changing any part of the link,
// the invoice number or the provider included, breaks the signature.
Route::get('/pay/{invoice}/{provider}', PayController::class)
    ->whereIn('provider', ['paystack', 'flutterwave'])
    ->middleware(['signed', 'throttle:10,1'])
    ->name('pay');

Route::view('/pay/return', 'pay-return')->name('pay.return');
