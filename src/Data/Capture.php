<?php

declare(strict_types=1);

namespace AhmedGamal\PayPal\Data;

final readonly class Capture
{
    public function __construct(public string $id, public string $status, public ?Money $amount = null) {}

    /** @param array<string, mixed> $payload */
    public static function fromArray(array $payload): self
    {
        return new self(
            ResponseData::string($payload, 'id'),
            ResponseData::string($payload, 'status'),
            ResponseData::money($payload),
        );
    }
}
