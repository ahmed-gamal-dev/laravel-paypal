<?php

declare(strict_types=1);

namespace AhmedGamal\PayPal\Tests;

use AhmedGamal\PayPal\Data\CreateOrderRequest;
use AhmedGamal\PayPal\Data\Money;
use AhmedGamal\PayPal\Data\PurchaseUnit;
use AhmedGamal\PayPal\Data\RefundRequest;
use AhmedGamal\PayPal\Exceptions\AuthenticationException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

final class OrdersAndRefundsTest extends TestCase
{
    public function test_create_order_uses_server_payload_and_idempotency_header(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response($this->tokenPayload()),
            self::BASE_URL.'/v2/checkout/orders' => Http::response($this->orderPayload('CREATED'), 201),
        ]);

        $order = $this->paypal()->createOrder(new CreateOrderRequest(
            [new PurchaseUnit(new Money('10.00', 'USD'), referenceId: 'unit-1')],
            returnUrl: 'https://example.test/paypal/return',
            cancelUrl: 'https://example.test/paypal/cancel',
        ), 'create-request-1');

        self::assertSame('ORDER123', $order->id);
        self::assertSame('CREATED', $order->status);
        self::assertSame('CAPTURE', $order->intent);
        self::assertSame('https://www.sandbox.paypal.com/checkoutnow?token=ORDER123', $order->approvalUrl());
        Http::assertSent(fn (Request $request): bool => $request->url() === self::BASE_URL.'/v2/checkout/orders'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer test-access-token')
            && $request->hasHeader('PayPal-Request-Id', 'create-request-1')
            && $request->hasHeader('Prefer', 'return=representation')
            && $request['intent'] === 'CAPTURE'
            && $request['purchase_units'][0]['amount'] === ['value' => '10.00', 'currency_code' => 'USD']
            && $request['purchase_units'][0]['reference_id'] === 'unit-1'
            && $request['payment_source']['paypal']['experience_context']['return_url'] === 'https://example.test/paypal/return'
            && ! isset($request['application_context']));
        Http::assertSentCount(2);
    }

    public function test_get_order_returns_capture_data_from_paypal(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response($this->tokenPayload()),
            self::BASE_URL.'/v2/checkout/orders/ORDER123' => Http::response($this->orderPayload()),
        ]);

        $order = $this->paypal()->getOrder('ORDER123');

        self::assertSame('COMPLETED', $order->status);
        self::assertCount(1, $order->captures);
        self::assertSame('CAPTURE123', $order->captures[0]->id);
        self::assertSame('COMPLETED', $order->captures[0]->status);
        self::assertSame('10.00', $order->captures[0]->amount->value);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::BASE_URL.'/v2/checkout/orders/ORDER123'
            && $request->method() === 'GET'
            && $request->hasHeader('Authorization', 'Bearer test-access-token'));
    }

    public function test_capture_order_posts_an_empty_json_object(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response($this->tokenPayload()),
            self::BASE_URL.'/v2/checkout/orders/ORDER123/capture' => Http::response($this->orderPayload(), 201),
        ]);

        $order = $this->paypal()->captureOrder('ORDER123', 'capture-request-1');

        self::assertSame('COMPLETED', $order->status);
        self::assertSame('CAPTURE123', $order->captures[0]->id);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::BASE_URL.'/v2/checkout/orders/ORDER123/capture'
            && $request->method() === 'POST'
            && $request->body() === '{}'
            && $request->hasHeader('Content-Type', 'application/json')
            && $request->hasHeader('PayPal-Request-Id', 'capture-request-1')
            && $request->hasHeader('Prefer', 'return=representation'));
    }

    public function test_http_success_does_not_rewrite_a_pending_capture_as_completed(): void
    {
        $payload = $this->orderPayload('APPROVED');
        $payload['purchase_units'][0]['payments']['captures'][0]['status'] = 'PENDING';
        Http::fake([
            self::TOKEN_URL => Http::response($this->tokenPayload()),
            self::BASE_URL.'/v2/checkout/orders/ORDER123/capture' => Http::response($payload, 202),
        ]);

        $order = $this->paypal()->captureOrder('ORDER123', 'pending-capture-request');

        self::assertSame('APPROVED', $order->status);
        self::assertSame('PENDING', $order->captures[0]->status);
    }

    public function test_it_refunds_a_capture_partially(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response($this->tokenPayload()),
            self::BASE_URL.'/v2/payments/captures/CAPTURE123/refund' => Http::response([
                'id' => 'REFUND123',
                'status' => 'COMPLETED',
                'amount' => ['currency_code' => 'USD', 'value' => '3.25'],
            ], 201),
        ]);

        $refund = $this->paypal()->refundCapture('CAPTURE123', 'refund-request-1', new RefundRequest(
            new Money('3.25', 'USD'),
            'Partial refund',
        ));

        self::assertSame('REFUND123', $refund->id);
        self::assertSame('COMPLETED', $refund->status);
        self::assertSame('3.25', $refund->amount->value);
        self::assertSame('USD', $refund->amount->currencyCode);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::BASE_URL.'/v2/payments/captures/CAPTURE123/refund'
            && $request->method() === 'POST'
            && $request->hasHeader('PayPal-Request-Id', 'refund-request-1')
            && $request->hasHeader('Prefer', 'return=representation')
            && $request['amount'] === ['value' => '3.25', 'currency_code' => 'USD']
            && $request['note_to_payer'] === 'Partial refund');
    }

    public function test_full_refund_posts_an_empty_json_object(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response($this->tokenPayload()),
            self::BASE_URL.'/v2/payments/captures/CAPTURE123/refund' => Http::response([
                'id' => 'REFUND123', 'status' => 'PENDING',
            ], 201),
        ]);

        $refund = $this->paypal()->refundCapture('CAPTURE123', 'full-refund-request');

        self::assertSame('PENDING', $refund->status);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::BASE_URL.'/v2/payments/captures/CAPTURE123/refund'
            && $request->body() === '{}');
    }

    public function test_a_rejected_token_is_refreshed_once_with_the_same_create_request_id(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::sequence()
                ->push($this->tokenPayload('expired-token'))
                ->push($this->tokenPayload('fresh-token')),
            self::BASE_URL.'/v2/checkout/orders' => Http::sequence()
                ->push(['name' => 'AUTHENTICATION_FAILURE', 'debug_id' => 'expired-debug'], 401)
                ->push($this->orderPayload('CREATED'), 201),
        ]);

        $order = $this->paypal()->createOrder(new CreateOrderRequest([
            new PurchaseUnit(new Money('10.00', 'USD')),
        ]), 'stable-create-request');

        self::assertSame('ORDER123', $order->id);
        $requests = Http::recorded(fn (Request $request): bool => $request->url() === self::BASE_URL.'/v2/checkout/orders')->values();
        self::assertCount(2, $requests);
        self::assertSame(['stable-create-request'], $requests[0][0]->header('PayPal-Request-Id'));
        self::assertSame(['stable-create-request'], $requests[1][0]->header('PayPal-Request-Id'));
        self::assertSame($requests[0][0]->body(), $requests[1][0]->body());
        self::assertTrue($requests[0][0]->hasHeader('Authorization', 'Bearer expired-token'));
        self::assertTrue($requests[1][0]->hasHeader('Authorization', 'Bearer fresh-token'));
        Http::assertSentCount(4);
    }

    public function test_a_second_401_is_returned_without_an_infinite_retry(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::sequence()
                ->push($this->tokenPayload('first-token'))
                ->push($this->tokenPayload('second-token')),
            self::BASE_URL.'/v2/checkout/orders/ORDER123' => Http::sequence()
                ->push(['name' => 'AUTHENTICATION_FAILURE', 'debug_id' => 'first-debug'], 401)
                ->push(['name' => 'AUTHENTICATION_FAILURE', 'debug_id' => 'second-debug'], 401),
        ]);

        try {
            $this->paypal()->getOrder('ORDER123');
            self::fail('The second authentication failure must throw.');
        } catch (AuthenticationException $exception) {
            self::assertSame('second-debug', $exception->debugId);
        }

        Http::assertSentCount(4);
    }
}
