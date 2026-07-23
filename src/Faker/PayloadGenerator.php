<?php

declare(strict_types=1);

namespace Splitstack\Siphon\Faker;

use Splitstack\Siphon\Contracts\Endpoint;
use Splitstack\Siphon\OpenApi\RefResolver;

/**
 * Generates a complete fake payload for one Endpoint.
 *
 * Produces:
 *   - 'request'  — fake request body (if the operation has one)
 *   - 'response' — fake primary response body (if a success schema exists)
 *   - 'parameters' — fake values for path / query / header / cookie params
 */
class PayloadGenerator
{
    public function __construct(
        private readonly SchemaFaker  $faker,
        private readonly RefResolver  $resolver,
        private readonly array        $spec,
    ) {}

    /**
     * @return array{
     *   request: array<string,mixed>|null,
     *   response: array<string,mixed>|null,
     *   parameters: array<string,mixed>,
     * }
     */
    public function generate(Endpoint $endpoint, bool $onlyRequired = false): array
    {
        return [
            'request'    => $this->generateRequest($endpoint, $onlyRequired),
            'response'   => $this->generateResponse($endpoint, $onlyRequired),
            'parameters' => $this->generateParameters($endpoint, $onlyRequired),
        ];
    }

    // -------------------------------------------------------------------------

    private function generateRequest(Endpoint $endpoint, bool $onlyRequired): ?array
    {
        if ($endpoint->requestSchema === null) {
            return null;
        }

        $resolved = $this->resolver->resolve($endpoint->requestSchema, $this->spec);

        $value = $this->faker->fake($resolved, $onlyRequired);

        return is_array($value) ? $value : ['body' => $value];
    }

    private function generateResponse(Endpoint $endpoint, bool $onlyRequired): mixed
    {
        $schema = $endpoint->primaryResponseSchema();

        if ($schema === null) {
            return null;
        }

        $resolved = $this->resolver->resolve($schema, $this->spec);

        return $this->faker->fake($resolved, $onlyRequired);
    }

    /**
     * Generates fake values for path / query / header / cookie parameters.
     *
     * @return array<string, mixed>  keyed by parameter name
     */
    private function generateParameters(Endpoint $endpoint, bool $onlyRequired): array
    {
        $result = [];

        foreach ($endpoint->parameters as $param) {
            $name     = $param['name'] ?? null;
            $required = $param['required'] ?? false;
            $schema   = $param['schema'] ?? ['type' => 'string'];

            if (! $name) {
                continue;
            }

            if ($onlyRequired && ! $required) {
                continue;
            }

            $resolved        = $this->resolver->resolve($schema, $this->spec);
            $result[$name]   = $this->faker->fake($resolved, $onlyRequired, $name);
        }

        return $result;
    }
}
