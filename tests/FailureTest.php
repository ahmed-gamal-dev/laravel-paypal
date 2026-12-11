<?php

declare(strict_types=1);

namespace AhmedGamal\PayPal\Tests;

use AhmedGamal\PayPal\Data\CreateOrderRequest;
use AhmedGamal\PayPal\Data\Money;
use AhmedGamal\PayPal\Data\PurchaseUnit;
use AhmedGamal\PayPal\Exceptions\ApiException;
use AhmedGamal\PayPal\Exceptions\AuthorizationException;
use AhmedGamal\PayPal\Exceptions\ConfigurationException;
use AhmedGamal\PayPal\Exceptions\ConflictException;
use AhmedGamal\PayPal\Exceptions\InvalidResponseException;
use AhmedGamal\PayPal\Exceptions\NetworkException;
use AhmedGamal\PayPal\Exceptions\PayPalException;
use AhmedGamal\PayPal\Exceptions\RateLimitException;
use AhmedGamal\PayPal\Exceptions\ResourceNotFoundException;
use AhmedGamal\PayPal\Exceptions\ValidationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

final class FailureTest extends TestCase
{
    #[DataProvider('httpFailures')]
    public function test_api_failures_are_typed_and_carry_paypal_debug_id(int $status, string $exceptionClass): void
    {
        $details = [['issue' => 'TEST_ISSUE', 'description' => 'Test failure']];
        Http::fake([
            self::TOKEN_URL => Http::response($this->tokenPayload()),
            self::BASE_URL.'/v2/checkout/orders/ORDER123' => Http::response([
                'name' => 'TEST_API_FAILURE', 'debug_id' => 'api-debug-id', 'details' => $details,
            ], $status),
        ]);

        try {
            $this->paypal()->getOrder('ORDER123');
            self::fail('HTTP errors must throw typed exceptions.');
        } catch (PayPalException $exception) {
            self::assertInstanceOf($exceptionClass, $exception);
            self::assertSame('api-debug-id', $exception->debugId);
            self::assertSame($status, $exception->statusCode);
            self::assertSame('TEST_API_FAILURE', $exception->errorName);
            self::assertSame($details, $exception->details);
        }

        Http::assertSentCount(2);
    }

    public static function httpFailures(): array
    {
        return [
            'bad request' => [400, ValidationException::class],
            'forbidden' => [403, AuthorizationException::class],
            'missing resource' => [404, ResourceNotFoundException::class],
            'conflict' => [409, ConflictException::class],
            'business validation' => [422, ValidationException::class],
            'rate limiting' => [429, RateLimitException::class],
            'server error' => [500, ApiException::class],
            'unavailable' => [503, ApiException::class],
        ];
    }

    public function test_it_uses_the_debug_header_when_an_error_body_has_no_debug_id(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response($this->tokenPayload()),
            self::BASE_URL.'/v2/checkout/orders/ORDER123' => Http::response('Service unavailable', 503, [
                'PayPal-Debug-Id' => 'header-debug-id',
            ]),
        ]);

        try {
            $this->paypal()->getOrder('ORDER123');
            self::fail('HTTP errors must throw.');
        } catch (ApiException $exception) {
            self::assertSame('header-debug-id', $exception->debugId);
        }
    }

    public function test_connection_failure_is_typed_and_does_not_retry_a_mutation(): void
    {
        $attempts = 0;
        Http::fake([
            self::TOKEN_URL => Http::response($this->tokenPayload()),
            self::BASE_URL.'/v2/checkout/orders' => function () use (&$attempts) {
                $attempts++;
                throw new ConnectionException('A fake timeout');
            },
        ]);

        try {
            $this->paypal()->createOrder(new CreateOrderRequest([
                new PurchaseUnit(new Money('10.00', 'USD')),
            ]), 'network-failure-request');
            self::fail('Connection failures must throw.');
        } catch (NetworkException $exception) {
            self::assertInstanceOf(ConnectionException::class, $exception->getPrevious());
            self::assertNull($exception->debugId);
            self::assertSame(1, $attempts);
        }
    }

    #[DataProvider('malformedOrderResponses')]
    public function test_malformed_success_responses_throw_instead_of_becoming_paid(array|string $payload): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response($this->tokenPayload()),
            self::BASE_URL.'/v2/checkout/orders/ORDER123' => Http::response($payload),
        ]);

        $this->expectException(InvalidResponseException::class);

        $this->paypal()->getOrder('ORDER123');
    }

    public static function malformedOrderResponses(): array
    {
        return [
            'missing ID' => [['status' => 'COMPLETED']],
            'missing status' => [['id' => 'ORDER123']],
            'HTML' => ['<html>not a PayPal response</html>'],
        ];
    }

    public function test_malformed_order_response_preserves_paypal_debug_metadata(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response($this->tokenPayload()),
            self::BASE_URL.'/v2/checkout/orders/ORDER123' => Http::response([
                'id' => 'ORDER123', 'debug_id' => 'malformed-order-debug',
            ], 200),
        ]);

        try {
            $this->paypal()->getOrder('ORDER123');
            self::fail('An order without a status must throw.');
        } catch (InvalidResponseException $exception) {
            self::assertSame('malformed-order-debug', $exception->debugId);
            self::assertSame(200, $exception->statusCode);
        }
    }

    public function test_malformed_refund_response_preserves_paypal_debug_metadata(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response($this->tokenPayload()),
            self::BASE_URL.'/v2/payments/captures/CAPTURE123/refund' => Http::response([
                'id' => 'REFUND123', 'debug_id' => 'malformed-refund-debug',
            ], 201),
        ]);

        try {
            $this->paypal()->refundCapture('CAPTURE123', 'malformed-refund-request');
            self::fail('A refund without a status must throw.');
        } catch (InvalidResponseException $exception) {
            self::assertSame('malformed-refund-debug', $exception->debugId);
            self::assertSame(201, $exception->statusCode);
        }
    }

    #[DataProvider('invalidConfigurations')]
    public function test_invalid_configuration_is_rejected_before_http(string $key, mixed $value): void
    {
        Http::fake();
        $this->app['config']->set('paypal.'.$key, $value);

        try {
            $this->paypal()->getOrder('ORDER123');
            self::fail('Invalid configuration must throw.');
        } catch (ConfigurationException) {
            Http::assertNothingSent();
        }
    }

    public static function invalidConfigurations(): array
    {
        return [
            'empty client ID' => ['client_id', ''],
            'empty secret' => ['secret', ''],
            'unknown mode' => ['mode', 'production'],
            'insecure base URL' => ['sandbox_base_url', 'http://example.test'],
        ];
    }

    #[DataProvider('invalidRequestIds')]
    public function test_invalid_request_ids_are_rejected_before_http(string $requestId): void
    {
        Http::fake();

        try {
            $this->paypal()->createOrder(new CreateOrderRequest([
                new PurchaseUnit(new Money('10.00', 'USD')),
            ]), $requestId);
            self::fail('Invalid request IDs must throw.');
        } catch (ValidationException) {
            Http::assertNothingSent();
        }
    }

    public static function invalidRequestIds(): array
    {
        return [
            'empty' => [''],
            'too long' => [str_repeat('a', 39)],
            'header injection' => ["request\r\nInjected: true"],
            'non ASCII' => ['request-أ'],
        ];
    }
}
