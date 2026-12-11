<?php

declare(strict_types=1);

namespace AhmedGamal\PayPal;

use AhmedGamal\PayPal\Exceptions\AuthenticationException;
use AhmedGamal\PayPal\Exceptions\InvalidResponseException;
use AhmedGamal\PayPal\Exceptions\NetworkException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;

final class AccessTokenProvider
{
    public function __construct(
        private readonly Factory $http,
        private readonly Repository $cache,
        private readonly PayPalConfig $config,
    ) {}

    public function token(): string
    {
        $cached = $this->cache->get($this->config->tokenCacheKey());
        if (is_array($cached) && is_string($cached['token'] ?? null)
            && $cached['token'] !== '' && is_int($cached['expires_at'] ?? null)
            && $cached['expires_at'] > now()->getTimestamp()) {
            return $cached['token'];
        }

        // Start expiry before the request so network latency cannot extend the token lifetime.
        $requestedAt = now()->getTimestamp();
        try {
            $response = $this->http->asForm()
                ->acceptJson()
                ->withBasicAuth($this->config->clientId(), $this->config->secret())
                ->timeout($this->config->timeout())
                ->connectTimeout($this->config->connectTimeout())
                ->withOptions(['allow_redirects' => false])
                ->post($this->config->baseUrl.'/v1/oauth2/token', ['grant_type' => 'client_credentials']);
        } catch (ConnectionException $exception) {
            throw new NetworkException('Could not connect to PayPal for authentication.', previous: $exception);
        }

        // OAuth commonly responds 400 for invalid_client, rather than HTTP 401.
        if (! $response->successful() && in_array($response->json('error'), ['invalid_client', 'invalid_grant'], true)) {
            throw new AuthenticationException(
                'PayPal rejected the OAuth credentials.', ApiResponse::debugId($response),
                $response->status(), $response->json('error'),
            );
        }

        $data = ApiResponse::data($response);
        if (! is_string($data['access_token'] ?? null) || trim($data['access_token']) === ''
            || ! is_string($data['token_type'] ?? null) || strcasecmp($data['token_type'], 'Bearer') !== 0
            || ! is_int($data['expires_in'] ?? null) || $data['expires_in'] <= 0) {
            throw new InvalidResponseException(
                'PayPal returned an invalid OAuth token response.', ApiResponse::debugId($response), $response->status(),
            );
        }

        $expiresAt = $requestedAt + $data['expires_in'] - $this->config->tokenExpiryBuffer();
        $ttl = $expiresAt - now()->getTimestamp();
        if ($ttl > 0) {
            $this->cache->put($this->config->tokenCacheKey(), [
                'token' => $data['access_token'], 'expires_at' => $expiresAt,
            ], $ttl);
        }

        return $data['access_token'];
    }

    public function forget(): void
    {
        $this->cache->forget($this->config->tokenCacheKey());
    }
}
