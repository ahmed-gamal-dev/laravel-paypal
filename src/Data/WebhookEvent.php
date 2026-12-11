<?php

declare(strict_types=1);

namespace AhmedGamal\PayPal\Data;

use AhmedGamal\PayPal\Exceptions\ValidationException;
use JsonException;
use stdClass;

final readonly class WebhookEvent
{
    private function __construct(
        public string $id,
        public string $eventType,
        public stdClass $resource,
        public stdClass $payload,
        private string $rawJson,
    ) {}

    public static function fromJson(string $json): self
    {
        try {
            $payload = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new ValidationException('The webhook body must be a valid JSON object.', previous: $exception);
        }

        if (! $payload instanceof stdClass
            || ! isset($payload->id, $payload->event_type, $payload->resource)
            || ! is_string($payload->id) || trim($payload->id) === ''
            || ! is_string($payload->event_type) || trim($payload->event_type) === ''
            || ! $payload->resource instanceof stdClass
        ) {
            throw new ValidationException('The webhook event requires an ID, event type, and resource object.');
        }

        return new self($payload->id, $payload->event_type, $payload->resource, $payload, $json);
    }

    public function rawJson(): string
    {
        return $this->rawJson;
    }
}
