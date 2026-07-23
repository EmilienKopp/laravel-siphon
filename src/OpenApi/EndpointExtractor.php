<?php

declare(strict_types=1);

namespace Splitstack\Siphon\OpenApi;

use Illuminate\Support\Arr;
use Splitstack\Siphon\Contracts\Endpoint;

/**
 * Extracts a flat list of Endpoint value objects from a fully-resolved
 * OpenAPI 3.x spec array.
 */
class EndpointExtractor
{
    /** HTTP methods OpenAPI recognises */
    private const METHODS = ['get', 'post', 'put', 'patch', 'delete', 'options', 'head', 'trace'];

    /**
     * @param  array<string, mixed>  $spec
     * @return Endpoint[]
     */
    public function extract(array $spec): array
    {
        $endpoints = [];
        $paths     = Arr::get($spec, 'paths', []);

        foreach ($paths as $path => $pathItem) {
            if (! is_array($pathItem)) {
                continue;
            }

            // Path-level parameters (inherited by all operations)
            $pathParams = Arr::get($pathItem, 'parameters', []);

            foreach (self::METHODS as $method) {
                if (! isset($pathItem[$method])) {
                    continue;
                }

                $operation = $pathItem[$method];

                // Merge path-level params, operation params override
                $params = $this->mergeParameters(
                    $pathParams,
                    Arr::get($operation, 'parameters', []),
                );

                $endpoints[] = new Endpoint(
                    path:          $path,
                    method:        strtoupper($method),
                    operationId:   Arr::get($operation, 'operationId'),
                    summary:       Arr::get($operation, 'summary'),
                    tags:          Arr::get($operation, 'tags', []),
                    parameters:    $params,
                    requestSchema: $this->extractRequestSchema($operation),
                    responses:     $this->extractResponses($operation),
                    required:      [], // set per-call via --only-required
                );
            }
        }

        return $endpoints;
    }

    // -------------------------------------------------------------------------

    /**
     * Extract the JSON body schema for the request (if any).
     * Prefers application/json, falls back to first available media type.
     */
    private function extractRequestSchema(array $operation): ?array
    {
        $content = Arr::get($operation, 'requestBody.content', []);

        if (empty($content)) {
            return null;
        }

        // Prefer application/json
        $mediaType = $content['application/json']
            ?? $content['application/*']
            ?? reset($content);

        return Arr::get($mediaType, 'schema');
    }

    /**
     * Returns a map of status_code => schema for all documented responses.
     * Only maps responses that have a JSON schema body.
     *
     * @return array<string, array<string,mixed>|null>
     */
    private function extractResponses(array $operation): array
    {
        $out       = [];
        $responses = Arr::get($operation, 'responses', []);

        foreach ($responses as $statusCode => $response) {
            $content   = Arr::get($response, 'content', []);
            $mediaType = $content['application/json']
                ?? $content['application/*']
                ?? (! empty($content) ? reset($content) : null);

            $out[(string) $statusCode] = $mediaType ? Arr::get($mediaType, 'schema') : null;
        }

        return $out;
    }

    /**
     * Merge path-level and operation-level parameters.
     * Operation params take precedence (matched by name + in).
     */
    private function mergeParameters(array $pathParams, array $opParams): array
    {
        $merged = [];

        // Index path params by "in:name"
        foreach ($pathParams as $param) {
            $key          = ($param['in'] ?? '') . ':' . ($param['name'] ?? '');
            $merged[$key] = $param;
        }

        // Operation params override
        foreach ($opParams as $param) {
            $key          = ($param['in'] ?? '') . ':' . ($param['name'] ?? '');
            $merged[$key] = $param;
        }

        return array_values($merged);
    }
}
