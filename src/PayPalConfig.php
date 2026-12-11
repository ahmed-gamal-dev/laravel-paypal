<?php

declare(strict_types=1);

namespace AhmedGamal\PayPal;

use AhmedGamal\PayPal\Exceptions\ConfigurationException;

final readonly class PayPalConfig
{
    public string $baseUrl;

    /** @param array<string, mixed> $config */
    public function __construct(private array $config)
    {
        $mode = $config['mode'] ?? 'sandbox';
        if (! in_array($mode, ['sandbox', 'live'], true)) {
            throw new ConfigurationException('PayPal mode must be sandbox or live.');
        }

        foreach (['client_id', 'secret'] as $key) {
            if (! is_string($config[$key] ?? null) || trim($config[$key]) === '') {
                throw new ConfigurationException("PayPal {$key} must be configured.");
            }
        }

        // Validate both configured roots; never silently fall back from live to sandbox.
        foreach (['sandbox_base_url', 'live_base_url'] as $key) {
            $url = $config[$key] ?? null;
            $parts = is_string($url) ? parse_url($url) : false;
            if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https'
                || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
                || isset($parts['query']) || isset($parts['fragment'])
                || ! in_array($parts['path'] ?? '', ['', '/'], true)) {
                throw new ConfigurationException("PayPal {$key} must be an HTTPS origin without credentials, query or path.");
            }
        }

        foreach (['token_expiry_buffer' => 0, 'timeout' => 1, 'connect_timeout' => 1] as $key => $minimum) {
            if (! is_int($config[$key] ?? null) || $config[$key] < $minimum) {
                throw new ConfigurationException("PayPal {$key} must be an integer >= {$minimum}.");
            }
        }

        $this->baseUrl = rtrim($config[$mode.'_base_url'], '/');
    }

    public function clientId(): string
    {
        return $this->config['client_id'];
    }

    public function secret(): string
    {
        return $this->config['secret'];
    }

    public function webhookId(): string
    {
        $id = $this->config['webhook_id'] ?? null;
        if (! is_string($id) || trim($id) === '') {
            throw new ConfigurationException('PayPal webhook_id must be configured for webhook verification.');
        }

        return $id;
    }

    public function tokenExpiryBuffer(): int
    {
        return $this->config['token_expiry_buffer'];
    }

    public function timeout(): int
    {
        return $this->config['timeout'];
    }

    public function connectTimeout(): int
    {
        return $this->config['connect_timeout'];
    }

    public function tokenCacheKey(): string
    {
        // Namespace by environment, origin and both credentials without exposing them.
        return 'laravel-paypal:token:'.hash('sha256', json_encode([
            $this->config['mode'], $this->baseUrl, $this->clientId(), $this->secret(),
        ], JSON_THROW_ON_ERROR));
    }
}
