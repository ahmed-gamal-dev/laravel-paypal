<?php

declare(strict_types=1);

namespace AhmedGamal\PayPal;

use AhmedGamal\PayPal\Data\CreateOrderRequest;
use AhmedGamal\PayPal\Data\Order;
use AhmedGamal\PayPal\Data\Refund;
use AhmedGamal\PayPal\Data\RefundRequest;
use AhmedGamal\PayPal\Data\WebhookEvent;
use AhmedGamal\PayPal\Data\WebhookHeaders;
use AhmedGamal\PayPal\Exceptions\InvalidResponseException;
use AhmedGamal\PayPal\Exceptions\NetworkException;
use AhmedGamal\PayPal\Exceptions\ValidationException;
use AhmedGamal\PayPal\Exceptions\WebhookVerificationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;

final class PayPal
{
    public function __construct(
        private readonly Factory $http,
        private readonly AccessTokenProvider $tokens,
        private readonly PayPalConfig $config,
    ) {}

    public function createOrder(CreateOrderRequest $request, string $requestId): Order
    {
        return $this->order($this->request('POST', '/v2/checkout/orders', $request->toArray(), $requestId));
    }

    public function getOrder(string $orderId): Order
    {
        return $this->order($this->request('GET', '/v2/checkout/orders/'.$this->resourceId($orderId)));
    }

    public function captureOrder(string $orderId, string $requestId): Order
    {
        return $this->order($this->request('POST', '/v2/checkout/orders/'.$this->resourceId($orderId).'/capture', [], $requestId));
    }

    public function refundCapture(string $captureId, string $requestId, ?RefundRequest $request = null): Refund
    {
        $response = $this->request(
            'POST', '/v2/payments/captures/'.$this->resourceId($captureId).'/refund',
            ($request ?? new RefundRequest)->toArray(), $requestId,
        );

        try {
            return Refund::fromArray(ApiResponse::data($response));
        } catch (InvalidResponseException $exception) {
            throw $this->invalidResponse($exception, $response);
        }
    }

    public function verifyWebhook(WebhookEvent $event, WebhookHeaders $headers): WebhookEvent
    {
        $body = $headers->toArray() + [
            'webhook_id' => $this->config->webhookId(),
        ];
        // Embed the original JSON: decoding/re-encoding can change numbers and empty objects.
        $json = substr(json_encode($body, JSON_THROW_ON_ERROR), 0, -1)
            .',"webhook_event":'.$event->rawJson().'}';
        $response = $this->request('POST', '/v1/notifications/verify-webhook-signature', $json);
        $data = ApiResponse::data($response);

        if (($data['verification_status'] ?? null) === 'SUCCESS') {
            // Return a fresh snapshot of what was verified, independent of mutable stdClass input.
            return WebhookEvent::fromJson($event->rawJson());
        }
        if (($data['verification_status'] ?? null) === 'FAILURE') {
            throw new WebhookVerificationException(
                'PayPal rejected the webhook signature.', ApiResponse::debugId($response), $response->status(),
            );
        }

        throw new InvalidResponseException(
            'PayPal returned an unknown webhook verification status.', ApiResponse::debugId($response), $response->status(),
        );
    }

    /** @param array<string, mixed>|string $body */
    private function request(string $method, string $path, array|string $body = [], ?string $requestId = null): Response
    {
        if ($requestId !== null && ! preg_match('/\A[\x21-\x7E]{1,38}\z/D', $requestId)) {
            throw new ValidationException('PayPal request ID must contain 1 to 38 printable ASCII characters without spaces.');
        }

        // One refresh on a rejected token. Mutations retain the exact body and request ID.
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $request = $this->http->acceptJson()->asJson()
                ->withToken($this->tokens->token())
                ->timeout($this->config->timeout())
                ->connectTimeout($this->config->connectTimeout())
                ->withOptions(['allow_redirects' => false]);

            if ($requestId !== null) {
                $request = $request->withHeaders(['PayPal-Request-Id' => $requestId, 'Prefer' => 'return=representation']);
            }
            if (is_string($body)) {
                $request = $request->withBody($body, 'application/json');
            }

            try {
                // PayPal expects an object, including {} for capture and full refunds.
                $response = $request->send($method, $this->config->baseUrl.$path,
                    $method === 'GET' || is_string($body) ? [] : ['json' => $body === [] ? (object) [] : $body]);
            } catch (ConnectionException $exception) {
                throw new NetworkException('Could not connect to PayPal.', previous: $exception);
            }

            if ($response->status() === 401) {
                $this->tokens->forget();
                if ($attempt === 0) {
                    continue;
                }
            }

            return $response;
        }

        throw new \LogicException('Unreachable PayPal request state.');
    }

    private function resourceId(string $id): string
    {
        if (trim($id) === '' || strlen($id) > 255 || preg_match('/[\x00-\x20\x7F]/', $id)) {
            throw new ValidationException('PayPal resource ID must be a nonempty identifier without whitespace or control characters.');
        }

        return rawurlencode($id);
    }

    private function order(Response $response): Order
    {
        try {
            return Order::fromArray(ApiResponse::data($response));
        } catch (InvalidResponseException $exception) {
            throw $this->invalidResponse($exception, $response);
        }
    }

    private function invalidResponse(InvalidResponseException $exception, Response $response): InvalidResponseException
    {
        return new InvalidResponseException(
            $exception->getMessage(), ApiResponse::debugId($response), $response->status(), previous: $exception,
        );
    }
}
