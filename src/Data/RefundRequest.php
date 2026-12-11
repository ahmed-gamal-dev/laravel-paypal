<?php

declare(strict_types=1);

namespace AhmedGamal\PayPal\Data;

use AhmedGamal\PayPal\Exceptions\ValidationException;

final readonly class RefundRequest
{
    public function __construct(public ?Money $amount = null, public ?string $noteToPayer = null)
    {
        if ($noteToPayer !== null && trim($noteToPayer) === '') {
            throw new ValidationException('The note to payer must be nonempty when supplied.');
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'amount' => $this->amount?->toArray(),
            'note_to_payer' => $this->noteToPayer,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
