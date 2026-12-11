<?php

declare(strict_types=1);

namespace AhmedGamal\PayPal\Data;

use AhmedGamal\PayPal\Exceptions\ValidationException;

final readonly class PurchaseUnit
{
    public function __construct(
        public Money $amount,
        public ?string $referenceId = null,
        public ?string $description = null,
        public ?string $customId = null,
    ) {
        foreach ([$referenceId, $description, $customId] as $value) {
            if ($value !== null && trim($value) === '') {
                throw new ValidationException('Optional purchase unit fields must be nonempty when supplied.');
            }
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'amount' => $this->amount->toArray(),
            'reference_id' => $this->referenceId,
            'description' => $this->description,
            'custom_id' => $this->customId,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
