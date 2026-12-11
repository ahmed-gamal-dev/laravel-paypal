<?php

declare(strict_types=1);

namespace AhmedGamal\PayPal\Data;

use AhmedGamal\PayPal\Exceptions\ValidationException;

final readonly class WebhookHeaders
{
    public function __construct(
        public string $authAlgo,
        public string $certUrl,
        public string $transmissionId,
        public string $transmissionSig,
        public string $transmissionTime,
    ) {
        foreach ([$authAlgo, $certUrl, $transmissionId, $transmissionSig, $transmissionTime] as $value) {
            if (trim($value) === '') {
                throw new ValidationException('All five PayPal webhook signature headers are required.');
            }
        }
    }

    /** @param array<string, string|list<string>> $headers */
    public static function fromArray(array $headers): self
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $name = strtolower($name);
            if (! in_array($name, ['paypal-auth-algo', 'paypal-cert-url', 'paypal-transmission-id', 'paypal-transmission-sig', 'paypal-transmission-time'], true)) {
                continue;
            }

            if (array_key_exists($name, $normalized) || (is_array($value) && (count($value) !== 1 || ! array_is_list($value)))) {
                throw new ValidationException('PayPal webhook signature headers must each have exactly one value.');
            }

            $value = is_array($value) ? $value[0] : $value;
            if (! is_string($value)) {
                throw new ValidationException('PayPal webhook signature headers must be strings.');
            }

            $normalized[$name] = $value;
        }

        return new self(
            $normalized['paypal-auth-algo'] ?? '',
            $normalized['paypal-cert-url'] ?? '',
            $normalized['paypal-transmission-id'] ?? '',
            $normalized['paypal-transmission-sig'] ?? '',
            $normalized['paypal-transmission-time'] ?? '',
        );
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        return [
            'auth_algo' => $this->authAlgo,
            'cert_url' => $this->certUrl,
            'transmission_id' => $this->transmissionId,
            'transmission_sig' => $this->transmissionSig,
            'transmission_time' => $this->transmissionTime,
        ];
    }
}
