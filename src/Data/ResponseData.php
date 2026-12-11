<?php

declare(strict_types=1);

namespace AhmedGamal\PayPal\Data;

use AhmedGamal\PayPal\Exceptions\InvalidResponseException;
use AhmedGamal\PayPal\Exceptions\ValidationException;

/** @internal */
final class ResponseData
{
    /** @param array<string, mixed> $payload */
    public static function string(array $payload, string $key): string
    {
        if (! isset($payload[$key]) || ! is_string($payload[$key]) || trim($payload[$key]) === '') {
            throw new InvalidResponseException('The PayPal response is missing a valid '.$key.' field.');
        }

        return $payload[$key];
    }

    /** @param array<string, mixed> $payload */
    public static function optionalString(array $payload, string $key): ?string
    {
        return array_key_exists($key, $payload) ? self::string($payload, $key) : null;
    }

    /** @param array<string, mixed> $payload */
    public static function money(array $payload): ?Money
    {
        if (! array_key_exists('amount', $payload)) {
            return null;
        }

        if (! is_array($payload['amount'])) {
            throw new InvalidResponseException('The PayPal response contains an invalid amount.');
        }

        try {
            return new Money(self::string($payload['amount'], 'value'), self::string($payload['amount'], 'currency_code'));
        } catch (ValidationException $exception) {
            throw new InvalidResponseException('The PayPal response contains an invalid amount.', previous: $exception);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    public static function list(array $payload, string $key): array
    {
        if (! array_key_exists($key, $payload)) {
            return [];
        }

        $items = $payload[$key];
        if (! is_array($items) || ! array_is_list($items)) {
            throw new InvalidResponseException('The PayPal response contains an invalid '.$key.' list.');
        }

        foreach ($items as $item) {
            if (! is_array($item)) {
                throw new InvalidResponseException('The PayPal response contains an invalid '.$key.' item.');
            }
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<Link>
     */
    public static function links(array $payload): array
    {
        return array_map(Link::fromArray(...), self::list($payload, 'links'));
    }
}
