# Laravel PayPal

`ahmedgamal/laravel-paypal` is a small Laravel package for PayPal's documented REST APIs. It creates, reads and captures Orders v2 payments, refunds captures, and verifies webhook signatures through PayPal's verification endpoint.

Requires PHP 8.2 or newer and Laravel 11 or 12. It uses Laravel's HTTP client and cache; it does not depend on a PayPal SDK.

## Installation

This repository is a source checkout; a registry release is not assumed. For local integration, add a Composer path repository in your application's `composer.json`:

```json
{
    "repositories": [
        {"type": "path", "url": "/path/to/laravel-paypal"}
    ]
}
```

Then install and publish the configuration:

```sh
composer require ahmedgamal/laravel-paypal:@dev
php artisan vendor:publish --tag=paypal-config
```

Laravel discovers the service provider automatically. Inject `AhmedGamal\PayPal\PayPal` into application services or controllers.

For package development:

```sh
composer install
composer test
```

## Configuration

Publish `config/paypal.php` and set environment values in the consuming application. The supplied `.env.example` contains empty values only. Omit optional variables to use their defaults; set `PAYPAL_MODE=sandbox` while integrating.

| Config key | Environment variable | Default | Purpose |
| --- | --- | --- | --- |
| `client_id` | `PAYPAL_CLIENT_ID` | Empty | REST app client ID for the selected environment. |
| `secret` | `PAYPAL_SECRET` | Empty | REST app secret; keep this on the server. |
| `mode` | `PAYPAL_MODE` | `sandbox` | `sandbox` or `live`. |
| `webhook_id` | `PAYPAL_WEBHOOK_ID` | Empty | Registered webhook ID for this app and environment. |
| `sandbox_base_url` | `PAYPAL_SANDBOX_BASE_URL` | `https://api-m.sandbox.paypal.com` | Sandbox REST API root. |
| `live_base_url` | `PAYPAL_LIVE_BASE_URL` | `https://api-m.paypal.com` | Live REST API root. |
| `cache_store` | `PAYPAL_CACHE_STORE` | `null` | Laravel's default cache store when omitted. |
| `token_expiry_buffer` | `PAYPAL_TOKEN_EXPIRY_BUFFER` | `30` | Seconds subtracted from the token's `expires_in` lifetime. |
| `timeout` | `PAYPAL_TIMEOUT` | `30` | HTTP response timeout in seconds. |
| `connect_timeout` | `PAYPAL_CONNECT_TIMEOUT` | `10` | HTTP connection timeout in seconds. |

The client exchanges the configured client ID and secret for an OAuth2 token using HTTP Basic authentication and form field `grant_type=client_credentials`. It caches the token with an expiry derived from PayPal's `expires_in`, refreshing before expiry. It does not use a shared temporary token file. See [PayPal authentication](https://developer.paypal.com/api/rest/authentication).

API operations acquire tokens automatically. If an integration needs a token explicitly:

```php
use AhmedGamal\PayPal\AccessTokenProvider;

$token = app(AccessTokenProvider::class)->token();
// Keep the token server-side; do not log it or send it to a browser.
```

A resource request that receives `401` refreshes its token once and repeats the same request with the same request ID. The package does not automatically retry connection failures, rate limits or server errors. For an uncertain payment result, reconcile with PayPal and reuse the persisted request ID when retrying the same operation.

## Payment flow

1. Authorize the action in your application and calculate the amount from trusted server data.
2. Persist a unique request ID for the create operation, then create a PayPal order on the server. Persist the returned PayPal order ID against the authorized application record.
3. Send the buyer to the returned approval URL, or use an appropriate PayPal checkout integration to obtain approval.
4. On return, load and authorize your own persisted record. Capture its PayPal order ID on the server using a separately persisted capture request ID.
5. Inspect the returned order and capture statuses, amount and currency before changing application state. A successful HTTP response alone does not establish that payment completed.
6. Verify incoming webhook signatures before processing them. Persist event IDs and handle duplicate or out-of-order events in the application.

Buyer approval, a return URL, an order ID submitted by a browser, and a submitted transaction string are not proof of payment. The package supplies API operations; the consuming application owns authorization, reconciliation and fulfillment.

Every payment mutation (create, capture and refund) requires a caller-provided `PayPal-Request-Id`. Use a UUID of at most 38 bytes, save it before making the call, and reuse it only for the same operation and payload. Create, capture and refund must each have their own ID. Generating a new UUID on each retry defeats idempotency. PayPal's retention period is finite; this package does not promise a fixed retention window. See [PayPal idempotency](https://developer.paypal.com/api/rest/reference/idempotency/).

## Create an order

Amounts are decimal strings, not floating-point numbers. The currency and amount below are illustrative; obtain both from trusted server data in your application. This package creates orders with `CAPTURE` intent.

```php
use AhmedGamal\PayPal\Data\CreateOrderRequest;
use AhmedGamal\PayPal\Data\Money;
use AhmedGamal\PayPal\Data\PurchaseUnit;
use AhmedGamal\PayPal\PayPal;

/** @var PayPal $paypal */
// Load an operation-specific UUID saved by your application before this call.
$createRequestId = $persistedCreateRequestId;

$order = $paypal->createOrder(
    new CreateOrderRequest(
        purchaseUnits: [
            new PurchaseUnit(
                amount: new Money(value: '25.00', currencyCode: 'USD'),
                referenceId: 'reference-123',
                description: 'Payment',
                customId: 'reference-123',
            ),
        ],
        returnUrl: 'https://example.com/payments/paypal/return',
        cancelUrl: 'https://example.com/payments/paypal/cancel',
    ),
    $createRequestId,
);

// Persist $order->id against your application's authorized record.
$approvalUrl = $order->approvalUrl(); // ?string
```

Return and cancel URLs use the documented `payment_source.paypal.experience_context` fields. The package does not install those routes or perform redirects. If an approval URL is absent, inspect the returned order rather than inventing a URL.

## Get an order

```php
$order = $paypal->getOrder($persistedPayPalOrderId);

$order->id;
$order->status;
$order->intent;
$order->captures;
$order->links;
$order->payload; // Complete PayPal response payload.
```

Load the PayPal ID from a record the caller is authorized to access. Do not authorize an action merely because the caller knows an order ID.

## Capture an order

Capture after buyer approval, using the persisted PayPal order ID and capture-specific request ID:

```php
$order = $paypal->captureOrder(
    $persistedPayPalOrderId,
    $persistedCaptureRequestId,
);

foreach ($order->captures as $capture) {
    $capture->id;
    $capture->status;
    $capture->amount?->value;
    $capture->amount?->currencyCode;
}
```

Persist capture IDs for later reconciliation and refunds. Check actual capture statuses and expected amounts/currency before fulfillment; a pending capture is not a completed capture.

## Refund a capture

A refund uses a **capture ID**, not an order ID. Omit the refund DTO for a full refund; the package sends an empty JSON object:

```php
$refund = $paypal->refundCapture(
    $persistedPayPalCaptureId,
    $persistedFullRefundRequestId,
);
```

For a partial refund, supply an amount and optional note:

```php
use AhmedGamal\PayPal\Data\Money;
use AhmedGamal\PayPal\Data\RefundRequest;

$refund = $paypal->refundCapture(
    $persistedPayPalCaptureId,
    $persistedPartialRefundRequestId,
    new RefundRequest(
        amount: new Money(value: '5.00', currencyCode: 'USD'),
        noteToPayer: 'Partial refund',
    ),
);

$refund->id;
$refund->status;
$refund->amount;
$refund->links;
$refund->payload;
```

Authorize refunds in the application and inspect the returned refund status. Acceptance of a refund request does not guarantee that the refund has completed.

## Verify a webhook

Register an HTTPS webhook listener for the same PayPal app and environment, then configure its webhook ID. The ID comes from that registration, not from the incoming request or the client ID.

This illustrative handler verifies before accessing the event for application work:

```php
use AhmedGamal\PayPal\Data\WebhookEvent;
use AhmedGamal\PayPal\Data\WebhookHeaders;
use AhmedGamal\PayPal\PayPal;
use Illuminate\Http\Request;

public function __invoke(Request $request, PayPal $paypal)
{
    $event = WebhookEvent::fromJson($request->getContent());
    $headers = WebhookHeaders::fromArray($request->headers->all());

    $verified = $paypal->verifyWebhook($event, $headers);

    // $verified->rawJson() retains the original body for durable storage or auditing.

    // Only now process $verified, using durable deduplication and authorization.
    // Persist receipt and state changes before acknowledging successful handling.

    return response()->noContent();
}
```

`verifyWebhook()` posts the complete event object, the configured webhook ID, and values from these headers to PayPal:

| Incoming header | Verification field |
| --- | --- |
| `PAYPAL-AUTH-ALGO` | `auth_algo` |
| `PAYPAL-CERT-URL` | `cert_url` |
| `PAYPAL-TRANSMISSION-ID` | `transmission_id` |
| `PAYPAL-TRANSMISSION-SIG` | `transmission_sig` |
| `PAYPAL-TRANSMISSION-TIME` | `transmission_time` |

Header names are case-insensitive. Parse the original request body with `WebhookEvent::fromJson()`; the package embeds that original JSON in the verification request without re-encoding its numbers or nested objects. Do not construct a reduced event from selected fields. Verification returns a fresh typed snapshot of the original event only for PayPal's `SUCCESS` response. `FAILURE` raises `WebhookVerificationException`; API, transport and malformed-response errors also prevent successful verification.

The package supplies no webhook route, controller, CSRF configuration, event dispatcher or delivery acknowledgment policy. Configure the listener in the application. PayPal may redeliver events, so valid signatures do not replace event deduplication or business reconciliation.

PayPal's webhook simulator generates mock events that **do not support verification through this postback endpoint**. Test that integration using a real event from a sandbox REST app. See [PayPal's webhook integration guide](https://developer.paypal.com/api/rest/webhooks/rest/).

## REST endpoints used

All resource requests use a Bearer token. Create, capture and refund use JSON, `PayPal-Request-Id`, and `Prefer: return=representation`. Webhook verification posts JSON without a payment request ID.

| Method | Path | Official reference |
| --- | --- | --- |
| `POST` | `/v1/oauth2/token` | [OAuth2 authentication](https://developer.paypal.com/api/rest/authentication) |
| `POST` | `/v2/checkout/orders` | [Create order](https://developer.paypal.com/api/orders/v2/orders-create) |
| `GET` | `/v2/checkout/orders/{id}` | [Show order details](https://developer.paypal.com/api/orders/v2/orders-get) |
| `POST` | `/v2/checkout/orders/{id}/capture` | [Capture order](https://developer.paypal.com/api/orders/v2/orders-capture) |
| `POST` | `/v2/payments/captures/{capture_id}/refund` | [Refund captured payment](https://developer.paypal.com/api/payments/v2/captures-refund) |
| `POST` | `/v1/notifications/verify-webhook-signature` | [Verify webhook signature](https://developer.paypal.com/api/webhooks/v1/verify-webhook-signature-post) |

## Errors

Package exceptions extend `AhmedGamal\PayPal\Exceptions\PayPalException`. They expose `debugId`, `statusCode`, `errorName` and `details`. `debugId` preserves PayPal's `debug_id` when supplied; it is nullable for local errors, transport failures and responses that do not supply one. Never invent a debug ID.

| Exception | Failure class |
| --- | --- |
| `ConfigurationException` | Missing or invalid package configuration. |
| `ValidationException` | Invalid local input or PayPal `400` / `422`. |
| `AuthenticationException` | Token authentication failure or resource `401` after the single refresh attempt. |
| `AuthorizationException` | PayPal `403`. |
| `ResourceNotFoundException` | PayPal `404`. |
| `ConflictException` | PayPal `409`. |
| `RateLimitException` | PayPal `429`. |
| `ApiException` | Other unsuccessful PayPal HTTP responses, including server errors. |
| `NetworkException` | Connection or transport failure; the remote mutation outcome can be unknown. |
| `InvalidResponseException` | A successful response has invalid JSON or lacks the required shape. |
| `WebhookVerificationException` | PayPal reports signature verification `FAILURE`. |

```php
use AhmedGamal\PayPal\Exceptions\PayPalException;

try {
    $order = $paypal->getOrder($persistedPayPalOrderId);
} catch (PayPalException $exception) {
    // Record correlation information without logging credentials or token values.
    $debugId = $exception->debugId;
    $statusCode = $exception->statusCode;
    $errorName = $exception->errorName;
    $details = $exception->details;

    throw $exception;
}
```

## Testing and scope

Package HTTP tests use `Http::fake()` and prohibit stray requests. They require no credentials and do not contact PayPal. They verify request construction, token caching and refresh, response mapping, error behavior and webhook verification outcomes. Faked verification responses test the package's handling of PayPal's answer; they do not prove a real signature is valid.

A real sandbox app and accounts are needed to verify credentials and permissions, buyer approval, actual capture/refund behavior, idempotent replays against PayPal, and signature verification of real sandbox webhook deliveries. No live payment behavior is established by the unit suite.

The package does not provide:

- Store, cart, pricing, tax, shipping, currency conversion or inventory logic.
- Application authorization, ownership checks or trusted amount calculation.
- Database records, operation-ID persistence, webhook deduplication or fulfillment.
- Browser buttons, JavaScript SDK integration, checkout pages or automatic routes.
- Subscriptions, payouts, vaulting, direct card processing, authorizations or legacy payments APIs.
- A guarantee that approval, a successful HTTP response, or a signature alone means an application record is paid.

## License

MIT. See [LICENSE](LICENSE).
