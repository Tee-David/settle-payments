<?php

namespace App\Providers;

use App\Payments\Flutterwave\FlutterwaveGateway;
use App\Payments\GatewayManager;
use App\Payments\Paystack\PaystackGateway;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(GatewayManager::class, fn () => new GatewayManager(
            new PaystackGateway(
                (string) config('payments.paystack.secret_key'),
                (string) config('payments.paystack.base_url'),
                (string) config('payments.paystack.webhook_secret'),
                (int) config('payments.webhooks.tolerance_seconds'),
            ),
            new FlutterwaveGateway(
                (string) config('payments.flutterwave.secret_key'),
                (string) config('payments.flutterwave.base_url'),
                (string) config('payments.flutterwave.webhook_hash'),
            ),
        ));
    }

    public function boot(): void
    {
        // Fail loudly in development on lazy loading and on attributes that are not fillable.
        Model::shouldBeStrict(! $this->app->isProduction());

        // Generous for a real provider, tight enough that a flood of forged requests cannot keep
        // the signature check busy.
        RateLimiter::for('webhooks', fn (Request $request) => Limit::perMinute(config('payments.webhooks.per_minute'))
            ->by($request->route('provider').'|'.$request->ip()));
    }
}
