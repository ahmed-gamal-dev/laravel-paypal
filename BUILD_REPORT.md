# Build report

Built from scratch at `/home/ahmed/opensource/laravel-paypal`. The mounted workspace points to this directory. This report records the implementation and local validation before the initial release. Reference projects were left untouched; no implementation was copied from them.

## File map

| Path | Responsibility |
| --- | --- |
| `composer.json` | PHP 8.2+, Laravel 11/12 dependencies, autoloading, provider discovery and development commands. |
| `config/paypal.php` | Environment-backed credentials, mode, webhook ID, sandbox/live origins, cache and HTTP options. |
| `.env.example` | Ten environment variables, all with empty values. |
| `src/PayPalServiceProvider.php` | Container bindings and `paypal-config` publishing. |
| `src/PayPalConfig.php` | Configuration validation and isolated token-cache identity. |
| `src/AccessTokenProvider.php` | OAuth Basic/form authentication, cached tokens, early expiry and invalidation. |
| `src/PayPal.php` | Order, capture, refund and webhook operations; stable request IDs and one refresh after a rejected token. |
| `src/ApiResponse.php` | HTTP failure classification, JSON validation and PayPal debug-ID extraction. |
| `src/Data/` | `Money`, `PurchaseUnit`, `CreateOrderRequest`, `Order`, `Capture`, `Link`, `RefundRequest`, `Refund`, `WebhookEvent`, `WebhookHeaders`, and internal response parsing. |
| `src/Exceptions/` | Common `PayPalException` and specific configuration, validation, authentication, authorization, missing-resource, conflict, rate-limit, API, network, malformed-response and invalid-signature exceptions. |
| `tests/TokenTest.php` | Expiry, refresh, invalidation, credentials/environment isolation and OAuth failures. |
| `tests/OrdersAndRefundsTest.php` | Create/get/capture, full/partial refunds, status mapping and idempotent 401 replay. |
| `tests/WebhookTest.php` | Valid/invalid verification outcomes, complete original JSON, mutation isolation, headers and fail-closed behavior. |
| `tests/FailureTest.php` | HTTP exceptions/debug IDs, malformed responses, connection failures and local validation. |
| `tests/TestCase.php`, `phpunit.xml` | Testbench setup, fake credentials, array cache and prevention of stray HTTP requests. |
| `.github/workflows/tests.yml` | Declared Laravel 11/PHP 8.2 and Laravel 12/PHP 8.3 test matrix. |
| `README.md`, `LICENSE` | Installation, config table, complete usage flow/examples, endpoint/error tables, non-goals and MIT license. |
| `.gitignore` | Excludes credentials, dependencies, generated development lock/cache and mounted-filesystem metadata. |

## Endpoints implemented

| Method | Endpoint | Documentation |
| --- | --- | --- |
| POST | `/v1/oauth2/token` | [Authentication](https://developer.paypal.com/api/rest/authentication) |
| POST | `/v2/checkout/orders` | [Create order](https://developer.paypal.com/api/orders/v2/orders-create) |
| GET | `/v2/checkout/orders/{id}` | [Get order](https://developer.paypal.com/api/orders/v2/orders-get) |
| POST | `/v2/checkout/orders/{id}/capture` | [Capture order](https://developer.paypal.com/api/orders/v2/orders-capture) |
| POST | `/v2/payments/captures/{capture_id}/refund` | [Refund capture](https://developer.paypal.com/api/payments/v2/captures-refund) |
| POST | `/v1/notifications/verify-webhook-signature` | [Verify webhook signature](https://developer.paypal.com/api/webhooks/v1/verify-webhook-signature-post) |

Default roots are `https://api-m.sandbox.paypal.com` and `https://api-m.paypal.com`. Create, capture and refund require a caller-persisted `PayPal-Request-Id` of at most 38 printable ASCII bytes. The package does not persist operation IDs or automatically retry network/429/5xx failures.

## Validation completed

- PHP 8.4.28, Laravel 12.77.0, PHPUnit 11.5.58: **57 tests, 163 assertions passed**.
- Default Ubuntu PHP 8.3.37: `composer test` also passed **57 tests, 163 assertions**. Development dependencies resolve against the declared minimum PHP 8.2 platform.
- Tests use `Http::fake()` and block stray requests. No test contacted PayPal.
- Formatting check passed for all 34 PHP files.
- `composer validate --strict`, dependency advisory audit, whitespace checks and the empty-values-only `.env.example` check passed.
- Review found and corrected a webhook precision issue: verification embeds the original event JSON verbatim, and returns a fresh typed snapshot after `SUCCESS`. Caller mutations to decoded input objects cannot change what is submitted or returned as verified.

Host tooling note: the installed distribution Composer 2.9.5 resolver calls the PHP 8.4 function `array_all()` when run under the default PHP 8.3. Dependency resolution and audit therefore used `php8.4 /usr/bin/composer`; the package's test and formatting scripts pass under default PHP 8.3. No system configuration was changed.

## TODOs

No unresolved endpoint or payload-detail TODOs remain in the requested scope. All implemented endpoints were checked against official PayPal documentation. No endpoint was guessed.

The sandbox integration checks below remain pending. Idempotency retention is deliberately not assigned a guessed duration. Additional APIs, application persistence and business rules are outside this package's scope.

## Untested

- Laravel 11 and PHP 8.2 runtime compatibility; the CI matrix is provided but has not run remotely.
- Redis, database or other shared cache backends, concurrent token refresh, and concurrent requests from multiple workers.
- Real HTTP/TLS behavior, real credentials/permissions, PayPal-side idempotency and real signatures.
- Live mode against PayPal, real money movement, browser checkout, or an application integration.

## What needs a real sandbox account

1. Create a sandbox REST app and use its client ID/secret to confirm OAuth access and permissions.
2. Create an order using trusted server data, approve it with a sandbox buyer, then get and capture it; reconcile statuses, amounts and currency.
3. Repeat identical create/capture/refund requests with their persisted operation IDs and confirm PayPal does not duplicate those operations.
4. Exercise full and partial refunds against actual sandbox captures and reconcile refund statuses.
5. Register an HTTPS webhook listener on that same app, configure its webhook ID, and verify a real delivery. Confirm altered payloads or signature headers fail, and handle redelivery in the consuming application.

PayPal's [webhook simulator events cannot use postback verification](https://developer.paypal.com/api/rest/webhooks/rest/); the signature integration check requires an actual sandbox app event. The package supplies no credentials, checkout UI, store/cart logic, database records, webhook deduplication or fulfillment logic.
