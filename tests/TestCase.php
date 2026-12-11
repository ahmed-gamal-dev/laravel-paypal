<?php

declare(strict_types=1);

namespace AhmedGamal\PayPal\Tests;

use AhmedGamal\PayPal\PayPal;
use AhmedGamal\PayPal\PayPalServiceProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected const BASE_URL = 'https://api-m.sandbox.paypal.com';

    protected const TOKEN_URL = self::BASE_URL.'/v1/oauth2/token';

    protected function getPackageProviders($app): array
    {
        return [PayPalServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('paypal', [
            'client_id' => 'test-client-id',
            'secret' => 'test-client-secret',
            'mode' => 'sandbox',
            'webhook_id' => 'test-webhook-id',
            'sandbox_base_url' => self::BASE_URL,
            'live_base_url' => 'https://api-m.paypal.com',
            'cache_store' => 'array',
            'token_expiry_buffer' => 30,
            'timeout' => 15,
            'connect_timeout' => 5,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function paypal(): PayPal
    {
        return $this->app->make(PayPal::class);
    }

    protected function tokenPayload(string $token = 'test-access-token', int $expiresIn = 360): array
    {
        return ['access_token' => $token, 'token_type' => 'Bearer', 'expires_in' => $expiresIn];
    }

    protected function orderPayload(string $status = 'COMPLETED'): array
    {
        return [
            'id' => 'ORDER123',
            'intent' => 'CAPTURE',
            'status' => $status,
            'purchase_units' => [[
                'reference_id' => 'unit-1',
                'amount' => ['currency_code' => 'USD', 'value' => '10.00'],
                'payments' => [
                    'captures' => [[
                        'id' => 'CAPTURE123',
                        'status' => 'COMPLETED',
                        'amount' => ['currency_code' => 'USD', 'value' => '10.00'],
                    ]],
                ],
            ]],
            'links' => [[
                'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=ORDER123',
                'rel' => 'approve',
                'method' => 'GET',
            ]],
        ];
    }
}
