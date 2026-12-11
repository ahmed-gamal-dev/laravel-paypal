<?php

declare(strict_types=1);

namespace AhmedGamal\PayPal\Data;

final readonly class Refund
{
    /**
     * @param  list<Link>  $links
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $id,
        public string $status,
        public ?Money $amount,
        public array $links,
        public array $payload,
    ) {}

    /** @param array<string, mixed> $payload */
    public static function fromArray(array $payload): self
    {
        return new self(
            ResponseData::string($payload, 'id'),
            ResponseData::string($payload, 'status'),
            ResponseData::money($payload),
            ResponseData::links($payload),
            $payload,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->payload;
    }
}
