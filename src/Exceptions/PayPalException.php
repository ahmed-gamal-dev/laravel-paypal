<?php

declare(strict_types=1);

namespace AhmedGamal\PayPal\Exceptions;

use RuntimeException;
use Throwable;

class PayPalException extends RuntimeException
{
    /** @param array<mixed> $details */
    public function __construct(
        string $message,
        public readonly ?string $debugId = null,
        public readonly ?int $statusCode = null,
        public readonly ?string $errorName = null,
        public readonly array $details = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
