<?php

declare(strict_types=1);

namespace Splitstack\Siphon\Contracts;

/**
 * Immutable value object representing a single API operation
 * extracted from an OpenAPI 3.x spec.
 */
final readonly class Endpoint
{
    public function __construct(
        /** e.g. /orders/{id} */
        public string $path,

        /** GET | POST | PUT | PATCH | DELETE … */
        public string $method,

        public ?string $operationId,
        public ?string $summary,

        /** @var string[] */
        public array $tags,

        /** Raw OpenAPI parameter objects (path, query, header, cookie) */
        public array $parameters,

        /** Resolved JSON schema for the request body, or null */
        public ?array $requestSchema,

        /** status_code (string) => resolved JSON schema | null */
        public array $responses,

        /** Field names that are required (may be overridden at call-time) */
        public array $required,
    ) {}

    /** The "best" success response schema (200 > 201 > 2xx > first available) */
    public function primaryResponseSchema(): ?array
    {
        foreach (['200', '201', '202', '204'] as $code) {
            if (array_key_exists($code, $this->responses)) {
                return $this->responses[$code];
            }
        }

        // Fallback: first 2xx
        foreach ($this->responses as $code => $schema) {
            if (str_starts_with((string) $code, '2')) {
                return $schema;
            }
        }

        return null;
    }

    /** Human-readable label for logging / test names */
    public function label(): string
    {
        return $this->operationId
            ?? strtoupper($this->method) . ' ' . $this->path;
    }
}
