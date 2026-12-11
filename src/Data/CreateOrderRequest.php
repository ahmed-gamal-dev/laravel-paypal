<?php

declare(strict_types=1);

namespace AhmedGamal\PayPal\Data;

use AhmedGamal\PayPal\Exceptions\ValidationException;

final readonly class CreateOrderRequest
{
    /** @param list<PurchaseUnit> $purchaseUnits */
    public function __construct(
        public array $purchaseUnits,
        public ?string $returnUrl = null,
        public ?string $cancelUrl = null,
    ) {
        if ($purchaseUnits === [] || ! array_is_list($purchaseUnits)) {
            throw new ValidationException('An order requires a list of purchase units.');
        }

        $references = [];
        foreach ($purchaseUnits as $unit) {
            if (! $unit instanceof PurchaseUnit) {
                throw new ValidationException('Every purchase unit must be a PurchaseUnit DTO.');
            }

            if (count($purchaseUnits) > 1 && $unit->referenceId === null) {
                throw new ValidationException('Multiple purchase units require distinct reference IDs.');
            }

            if ($unit->referenceId !== null && in_array($unit->referenceId, $references, true)) {
                throw new ValidationException('Purchase unit reference IDs must be distinct.');
            }

            $references[] = $unit->referenceId;
        }

        if (($returnUrl === null) !== ($cancelUrl === null)) {
            throw new ValidationException('Return and cancel URLs must be supplied together.');
        }

        foreach ([$returnUrl, $cancelUrl] as $url) {
            if ($url !== null && (filter_var($url, FILTER_VALIDATE_URL) === false || ! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true))) {
                throw new ValidationException('Return and cancel URLs must be absolute HTTP or HTTPS URLs.');
            }
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $payload = [
            'intent' => 'CAPTURE',
            'purchase_units' => array_map(static fn (PurchaseUnit $unit): array => $unit->toArray(), $this->purchaseUnits),
        ];

        if ($this->returnUrl !== null) {
            $payload['payment_source']['paypal']['experience_context'] = [
                'return_url' => $this->returnUrl,
                'cancel_url' => $this->cancelUrl,
            ];
        }

        return $payload;
    }
}
