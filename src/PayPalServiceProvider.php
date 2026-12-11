<?php

declare(strict_types=1);

namespace AhmedGamal\PayPal;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;

final class PayPalServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/paypal.php', 'paypal');

        $this->app->singleton(PayPalConfig::class, fn ($app) => new PayPalConfig($app['config']->get('paypal')));
        $this->app->singleton(AccessTokenProvider::class, fn ($app) => new AccessTokenProvider(
            $app->make(HttpFactory::class),
            $app->make(CacheFactory::class)->store($app['config']->get('paypal.cache_store')),
            $app->make(PayPalConfig::class),
        ));
        $this->app->singleton(PayPal::class, fn ($app) => new PayPal(
            $app->make(HttpFactory::class),
            $app->make(AccessTokenProvider::class),
            $app->make(PayPalConfig::class),
        ));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/paypal.php' => config_path('paypal.php')], 'paypal-config');
        }
    }
}
