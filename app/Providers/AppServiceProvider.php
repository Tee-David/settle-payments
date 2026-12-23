<?php

namespace App\Providers;

use App\Payments\Flutterwave\FlutterwaveGateway;
use App\Payments\GatewayManager;
use App\Payments\Paystack\PaystackGateway;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(GatewayManager::class, fn () => new GatewayManager(
            new PaystackGateway(
                (string) config('payments.paystack.secret_key'),
                (string) config('payments.paystack.base_url'),
            ),
            new FlutterwaveGateway(
                (string) config('payments.flutterwave.secret_key'),
                (string) config('payments.flutterwave.base_url'),
            ),
        ));
    }

    public function boot(): void
    {
        // Fail loudly in development on lazy loading and on attributes that are not fillable.
        Model::shouldBeStrict(! $this->app->isProduction());
    }
}
