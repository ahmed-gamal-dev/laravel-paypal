<?php

declare(strict_types=1);

namespace AhmedGamal\PayPal\Data;

use AhmedGamal\PayPal\Exceptions\InvalidResponseException;

final readonly class Order
{
    /**
     * @param  list<Capture>  $captures
     * @param  list<Link>  $links
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $id,
        public string $status,
        public ?string $intent,
        public array $captures,
        public array $links,
        public array $payload,
    ) {}

    /** @param array<string, mixed> $payload */
    public static function fromArray(array $payload): self
    {
        $captures = [];
        foreach (ResponseData::list($payload, 'purchase_units') as $unit) {
            if (! array_key_exists('payments', $unit)) {
                continue;
            }

            if (! is_array($unit['payments'])) {
                throw new InvalidResponseException('The PayPal response contains invalid payment data.');
            }

            foreach (ResponseData::list($unit['payments'], 'captures') as $capture) {
                $captures[] = Capture::fromArray($capture);
            }
        }

        return new self(
            ResponseData::string($payload, 'id'),
            ResponseData::string($payload, 'status'),
            ResponseData::optionalString($payload, 'intent'),
            $captures,
            ResponseData::links($payload),
            $payload,
        );
    }

    public function approvalUrl(): ?string
    {
        foreach ($this->links as $link) {
            if (in_array($link->rel, ['approve', 'payer-action'], true)) {
                return $link->href;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->payload;
    }
}
