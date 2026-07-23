<?php

declare(strict_types=1);

namespace Splitstack\Siphon\Contracts;

/**
 * The rules for a single endpoint within a definition file.
 */
final readonly class EndpointDefinition
{
    public function __construct(
        public string $method,
        public string $path,

        /** Laravel validation rules for the response body */
        public array $rules,

        /** Custom validation messages */
        public array $messages,

        /** Laravel validation rules for the inbound request body (layer 3) */
        public array $request,

        /** Laravel validation rules for path/query parameters, keyed by name */
        public array $parameters,
    ) {}

    public function hasResponseRules(): bool
    {
        return ! empty($this->rules);
    }

    public function hasRequestRules(): bool
    {
        return ! empty($this->request);
    }
}
