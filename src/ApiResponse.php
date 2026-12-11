<?php

declare(strict_types=1);

namespace AhmedGamal\PayPal;

use AhmedGamal\PayPal\Exceptions\ApiException;
use AhmedGamal\PayPal\Exceptions\AuthenticationException;
use AhmedGamal\PayPal\Exceptions\AuthorizationException;
use AhmedGamal\PayPal\Exceptions\ConflictException;
use AhmedGamal\PayPal\Exceptions\InvalidResponseException;
use AhmedGamal\PayPal\Exceptions\RateLimitException;
use AhmedGamal\PayPal\Exceptions\ResourceNotFoundException;
use AhmedGamal\PayPal\Exceptions\ValidationException;
use Illuminate\Http\Client\Response;
use JsonException;
use stdClass;

/** @internal */
final class ApiResponse
{
    /** @return array<string, mixed> */
    public static function data(Response $response): array
    {
        if (! $response->successful()) {
            self::throwFailure($response);
        }

        try {
            $object = json_decode($response->body(), flags: JSON_THROW_ON_ERROR);
            if (! $object instanceof stdClass) {
                throw new JsonException('Expected a JSON object.');
            }

            return json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidResponseException(
                'PayPal returned an invalid JSON object.',
                self::debugId($response), $response->status(), previous: $exception,
            );
        }
    }

    public static function debugId(Response $response): ?string
    {
        $value = $response->json('debug_id');

        return is_string($value) ? $value : ($response->header('PayPal-Debug-Id') ?: null);
    }

    public static function throwFailure(Response $response): never
    {
        $class = match ($response->status()) {
            400, 422 => ValidationException::class,
            401 => AuthenticationException::class,
            403 => AuthorizationException::class,
            404 => ResourceNotFoundException::class,
            409 => ConflictException::class,
            429 => RateLimitException::class,
            default => ApiException::class,
        };

        // Do not include request bodies, credentials or untrusted upstream messages.
        $name = $response->json('name') ?? $response->json('error');
        $details = $response->json('details');
        throw new $class(
            'PayPal request failed with HTTP '.$response->status().'.',
            self::debugId($response), $response->status(),
            is_string($name) ? $name : null,
            is_array($details) ? $details : [],
        );
    }
}
