<?php

declare(strict_types=1);

namespace AhmedGamal\PayPal\Tests;

use AhmedGamal\PayPal\AccessTokenProvider;
use AhmedGamal\PayPal\Exceptions\AuthenticationException;
use AhmedGamal\PayPal\Exceptions\InvalidResponseException;
use AhmedGamal\PayPal\PayPal;
use AhmedGamal\PayPal\PayPalConfig;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

final class TokenTest extends TestCase
{
    public function test_it_caches_tokens_and_refreshes_before_their_expiry(): void
    {
        Carbon::setTestNow('2026-01-01 00:00:00');
        Http::fake([
            self::TOKEN_URL => Http::sequence()
                ->push($this->tokenPayload('first-token'))
                ->push($this->tokenPayload('second-token')),
        ]);

        $tokens = $this->app->make(AccessTokenProvider::class);

        self::assertSame('first-token', $tokens->token());
        Carbon::setTestNow(Carbon::now()->addSeconds(329));
        self::assertSame('first-token', $tokens->token());
        Http::assertSentCount(1);

        Carbon::setTestNow(Carbon::now()->addSeconds(2));
        self::assertSame('second-token', $tokens->token());
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::TOKEN_URL
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('test-client-id:test-client-secret'))
            && $request->hasHeader('Content-Type', 'application/x-www-form-urlencoded')
            && $request['grant_type'] === 'client_credentials');
    }

    public function test_short_lived_tokens_are_not_cached_forever(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::sequence()
                ->push($this->tokenPayload('short-token', 10))
                ->push($this->tokenPayload('next-token', 10)),
        ]);

        $tokens = $this->app->make(AccessTokenProvider::class);

        self::assertSame('short-token', $tokens->token());
        self::assertSame('next-token', $tokens->token());
        Http::assertSentCount(2);
    }

    public function test_forgetting_a_token_forces_a_fresh_exchange(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::sequence()
                ->push($this->tokenPayload('old-token'))
                ->push($this->tokenPayload('new-token')),
        ]);

        $tokens = $this->app->make(AccessTokenProvider::class);
        self::assertSame('old-token', $tokens->token());
        $tokens->forget();

        self::assertSame('new-token', $tokens->token());
        Http::assertSentCount(2);
    }

    #[DataProvider('cacheIdentityChanges')]
    public function test_token_cache_is_isolated_for_each_configuration_identity(string $key, string $value): void
    {
        Http::fake([
            self::TOKEN_URL => Http::sequence()
                ->push($this->tokenPayload('original-token'))
                ->push($this->tokenPayload('other-token')),
            'https://api-m.paypal.com/v1/oauth2/token' => Http::response($this->tokenPayload('other-token')),
            'https://sandbox-api.example.test/v1/oauth2/token' => Http::response($this->tokenPayload('other-token')),
        ]);

        self::assertSame('original-token', $this->app->make(AccessTokenProvider::class)->token());
        $this->app['config']->set('paypal.'.$key, $value);
        $this->app->forgetInstance(PayPalConfig::class);
        $this->app->forgetInstance(AccessTokenProvider::class);
        $this->app->forgetInstance(PayPal::class);

        self::assertSame('other-token', $this->app->make(AccessTokenProvider::class)->token());
        Http::assertSentCount(2);
    }

    public static function cacheIdentityChanges(): array
    {
        return [
            'client ID' => ['client_id', 'another-test-client-id'],
            'secret rotation' => ['secret', 'another-test-client-secret'],
            'environment' => ['mode', 'live'],
            'API base URL' => ['sandbox_base_url', 'https://sandbox-api.example.test'],
        ];
    }

    public function test_oauth_failure_exposes_debug_id_without_echoing_credentials(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response([
                'error' => 'invalid_client',
                'error_description' => 'test-client-secret should never be echoed',
                'debug_id' => 'oauth-debug-id',
            ], 401),
        ]);

        try {
            $this->app->make(AccessTokenProvider::class)->token();
            self::fail('An OAuth rejection must throw.');
        } catch (AuthenticationException $exception) {
            self::assertSame('oauth-debug-id', $exception->debugId);
            self::assertSame(401, $exception->statusCode);
            self::assertStringNotContainsString('test-client-secret', $exception->getMessage());
        }

        Http::assertSentCount(1);
    }

    #[DataProvider('malformedTokenPayloads')]
    public function test_it_rejects_malformed_token_responses(array $payload): void
    {
        Http::fake([self::TOKEN_URL => Http::response($payload)]);

        $this->expectException(InvalidResponseException::class);

        $this->app->make(AccessTokenProvider::class)->token();
    }

    public static function malformedTokenPayloads(): array
    {
        return [
            'missing token' => [['token_type' => 'Bearer', 'expires_in' => 360]],
            'wrong type' => [['access_token' => 'token', 'token_type' => 'Basic', 'expires_in' => 360]],
            'zero expiry' => [['access_token' => 'token', 'token_type' => 'Bearer', 'expires_in' => 0]],
            'non numeric expiry' => [['access_token' => 'token', 'token_type' => 'Bearer', 'expires_in' => 'later']],
        ];
    }
}
