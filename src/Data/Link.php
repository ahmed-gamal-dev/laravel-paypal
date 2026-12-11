<?php

declare(strict_types=1);

namespace AhmedGamal\PayPal\Data;

final readonly class Link
{
    public function __construct(public string $href, public string $rel, public ?string $method = null) {}

    /** @param array<string, mixed> $payload */
    public static function fromArray(array $payload): self
    {
        return new self(
            ResponseData::string($payload, 'href'),
            ResponseData::string($payload, 'rel'),
            ResponseData::optionalString($payload, 'method'),
        );
    }
}
