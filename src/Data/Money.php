<?php

declare(strict_types=1);

namespace AhmedGamal\PayPal\Data;

use AhmedGamal\PayPal\Exceptions\ValidationException;

final readonly class Money
{
    public function __construct(public string $value, public string $currencyCode)
    {
        if (! preg_match('/^(0|[1-9][0-9]*)(\.[0-9]+)?$/D', $value) || ! preg_match('/[1-9]/', $value)) {
            throw new ValidationException('Money must be a positive decimal string.');
        }

        if (! preg_match('/^[A-Z]{3}$/D', $currencyCode)) {
            throw new ValidationException('Currency must be a three-letter uppercase code.');
        }
    }

    /** @return array{value: string, currency_code: string} */
    public function toArray(): array
    {
        return ['value' => $this->value, 'currency_code' => $this->currencyCode];
    }
}
