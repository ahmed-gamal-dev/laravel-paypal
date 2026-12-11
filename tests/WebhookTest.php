<?php

declare(strict_types=1);

namespace AhmedGamal\PayPal\Tests;

use AhmedGamal\PayPal\Data\WebhookEvent;
use AhmedGamal\PayPal\Data\WebhookHeaders;
use AhmedGamal\PayPal\Exceptions\ApiException;
use AhmedGamal\PayPal\Exceptions\ConfigurationException;
use AhmedGamal\PayPal\Exceptions\InvalidResponseException;
use AhmedGamal\PayPal\Exceptions\ValidationException;
use AhmedGamal\PayPal\Exceptions\WebhookVerificationException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

final class WebhookTest extends TestCase
{
    private const VERIFY_URL = self::BASE_URL.'/v1/notifications/verify-webhook-signature';

    private const EVENT_JSON = '{"id":"EVENT123","event_type":"PAYMENT.CAPTURE.COMPLETED","resource_type":"capture","resource":{"id":"CAPTURE123","status":"COMPLETED","amount":{"value":"10.00","currency_code":"USD"},"metadata":{},"items":[]},"summary":"A capture completed","extra":{"preserve":true}}';

    public function test_valid_signature_returns_the_verified_event_with_the_complete_original_payload(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response($this->tokenPayload()),
            self::VERIFY_URL => Http::response(['verification_status' => 'SUCCESS']),
        ]);
        $event = WebhookEvent::fromJson(self::EVENT_JSON);

        $verified = $this->paypal()->verifyWebhook($event, $this->headers());

        self::assertEquals($event, $verified);
        self::assertSame('EVENT123', $verified->id);
        self::assertSame('PAYMENT.CAPTURE.COMPLETED', $verified->eventType);
        self::assertInstanceOf(stdClass::class, $verified->payload->resource->metadata);
        Http::assertSent(function (Request $request): bool {
            if ($request->url() !== self::VERIFY_URL) {
                return false;
            }

            $body = json_decode($request->body(), false, 512, JSON_THROW_ON_ERROR);
            self::assertEquals(json_decode(self::EVENT_JSON), $body->webhook_event);
            self::assertInstanceOf(stdClass::class, $body->webhook_event->resource->metadata);
            self::assertSame([], $body->webhook_event->resource->items);

            return $request->method() === 'POST'
                && $request->hasHeader('Authorization', 'Bearer test-access-token')
                && $body->webhook_id === 'test-webhook-id'
                && $body->auth_algo === 'SHA256withRSA'
                && $body->cert_url === 'https://api-m.sandbox.paypal.com/v1/notifications/certs/CERT123'
                && $body->transmission_id === 'transmission-123'
                && $body->transmission_sig === 'test-signature'
                && $body->transmission_time === '2026-01-01T00:00:00Z';
        });
        Http::assertSentCount(2);
    }

    public function test_verification_preserves_raw_json_numbers_whitespace_and_unicode_escapes(): void
    {
        $json = <<<'JSON'
{
  "id": "EVENT123", "event_type": "PAYMENT.CAPTURE.COMPLETED",
  "resource": { "id": "CAPTURE123", "value": 1.0, "large": 123456789012345678901234567890, "label": "\u0628\u064a\u0627\u0646", "empty": {} }
}
JSON;
        Http::fake([
            self::TOKEN_URL => Http::response($this->tokenPayload()),
            self::VERIFY_URL => Http::response(['verification_status' => 'SUCCESS']),
        ]);

        $event = WebhookEvent::fromJson($json);
        $verified = $this->paypal()->verifyWebhook($event, $this->headers());

        self::assertSame($json, $event->rawJson());
        self::assertSame($json, $verified->rawJson());
        Http::assertSent(fn (Request $request): bool => $request->url() === self::VERIFY_URL
            && str_contains($request->body(), $json));
    }

    public function test_mutating_decoded_webhook_objects_does_not_change_the_verified_event(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response($this->tokenPayload()),
            self::VERIFY_URL => Http::response(['verification_status' => 'SUCCESS']),
        ]);
        $event = WebhookEvent::fromJson(self::EVENT_JSON);
        $event->resource->id = 'UNVERIFIED-MUTATION';
        $event->payload->extra->preserve = false;

        $verified = $this->paypal()->verifyWebhook($event, $this->headers());

        self::assertNotSame($event, $verified);
        self::assertSame('CAPTURE123', $verified->resource->id);
        self::assertTrue($verified->payload->extra->preserve);
        self::assertSame(self::EVENT_JSON, $verified->rawJson());
        Http::assertSent(fn (Request $request): bool => $request->url() === self::VERIFY_URL
            && str_contains($request->body(), self::EVENT_JSON)
            && ! str_contains($request->body(), 'UNVERIFIED-MUTATION'));
    }

    public function test_missing_registered_webhook_id_is_rejected_before_http(): void
    {
        Http::fake();
        $this->app['config']->set('paypal.webhook_id', '');

        try {
            $this->paypal()->verifyWebhook(WebhookEvent::fromJson(self::EVENT_JSON), $this->headers());
            self::fail('A registered webhook ID is required.');
        } catch (ConfigurationException) {
            Http::assertNothingSent();
        }
    }

    public function test_invalid_signature_fails_closed_and_preserves_debug_id(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response($this->tokenPayload()),
            self::VERIFY_URL => Http::response([
                'verification_status' => 'FAILURE', 'debug_id' => 'signature-debug-id',
            ]),
        ]);

        try {
            $this->paypal()->verifyWebhook(WebhookEvent::fromJson(self::EVENT_JSON), $this->headers());
            self::fail('Invalid signatures must throw.');
        } catch (WebhookVerificationException $exception) {
            self::assertSame('signature-debug-id', $exception->debugId);
        }
    }

    #[DataProvider('malformedVerificationPayloads')]
    public function test_unknown_or_missing_verification_status_fails_closed(array $payload): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response($this->tokenPayload()),
            self::VERIFY_URL => Http::response($payload),
        ]);

        $this->expectException(InvalidResponseException::class);

        $this->paypal()->verifyWebhook(WebhookEvent::fromJson(self::EVENT_JSON), $this->headers());
    }

    public static function malformedVerificationPayloads(): array
    {
        return [
            'missing' => [[]],
            'unknown' => [['verification_status' => 'PENDING']],
            'boolean' => [['verification_status' => true]],
        ];
    }

    public function test_upstream_verification_failure_is_not_treated_as_a_valid_signature(): void
    {
        Http::fake([
            self::TOKEN_URL => Http::response($this->tokenPayload()),
            self::VERIFY_URL => Http::response(['name' => 'INTERNAL_SERVER_ERROR', 'debug_id' => 'verify-debug-id'], 503),
        ]);

        try {
            $this->paypal()->verifyWebhook(WebhookEvent::fromJson(self::EVENT_JSON), $this->headers());
            self::fail('Unavailable verification must fail closed.');
        } catch (ApiException $exception) {
            self::assertSame('verify-debug-id', $exception->debugId);
            self::assertSame(503, $exception->statusCode);
        }

        Http::assertSentCount(2);
    }

    public function test_missing_signature_header_is_rejected_before_http(): void
    {
        Http::fake();

        try {
            WebhookHeaders::fromArray(['PAYPAL-TRANSMISSION-ID' => 'transmission-123']);
            self::fail('Missing verification headers must throw.');
        } catch (ValidationException) {
            Http::assertNothingSent();
        }
    }

    #[DataProvider('invalidWebhookJson')]
    public function test_invalid_webhook_json_is_rejected_before_http(string $json): void
    {
        Http::fake();

        try {
            WebhookEvent::fromJson($json);
            self::fail('Invalid webhook events must throw.');
        } catch (ValidationException) {
            Http::assertNothingSent();
        }
    }

    public static function invalidWebhookJson(): array
    {
        return [
            'malformed JSON' => ['{'],
            'list' => ['[]'],
            'missing fields' => ['{}'],
            'resource is not an object' => ['{"id":"EVENT123","event_type":"PAYMENT.CAPTURE.COMPLETED","resource":[]}'],
        ];
    }

    private function headers(): WebhookHeaders
    {
        return WebhookHeaders::fromArray([
            'paypal-auth-algo' => ['SHA256withRSA'],
            'PayPal-Cert-Url' => ['https://api-m.sandbox.paypal.com/v1/notifications/certs/CERT123'],
            'PAYPAL-TRANSMISSION-ID' => ['transmission-123'],
            'paypal-transmission-sig' => ['test-signature'],
            'paypal-transmission-time' => ['2026-01-01T00:00:00Z'],
        ]);
    }
}
