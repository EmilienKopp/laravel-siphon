<?php

declare(strict_types=1);

namespace Splitstack\Siphon\Contracts;

/**
 * Represents one loaded spec definition file.
 *
 * A definition file is a plain PHP file that returns an array keyed by
 * "METHOD /path" strings, each holding:
 *
 *   'rules'       — Laravel validation rules for the response body
 *   'messages'    — optional custom validation messages
 *   'request'     — optional Laravel rules for the inbound request body
 *                   (used by the validator extension, layer 3)
 *   'parameters'  — optional rules for path/query params (keyed by name)
 *   '_meta'       — converter metadata (source spec, generated at, warnings)
 *
 * Example definition file:
 *
 *   <?php
 *   return [
 *       'GET /orders' => [
 *           'rules' => [
 *               'data'            => 'required|array',
 *               'data.*.id'       => 'required|uuid',
 *               'data.*.status'   => 'required|string|in:pending,shipped,delivered',
 *               'total'           => 'required|integer|min:0',
 *               'page'            => 'required|integer|min:1',
 *           ],
 *           'messages' => [
 *               'data.required' => 'Response must contain a data array.',
 *           ],
 *       ],
 *
 *       'POST /orders' => [
 *           'request' => [                    // inbound request rules (layer 3)
 *               'customer_id'  => 'required|uuid',
 *               'items'        => 'required|array|min:1',
 *               'items.*.sku'  => 'required|string',
 *               'items.*.qty'  => 'required|integer|min:1',
 *           ],
 *           'rules' => [                      // expected response shape
 *               'id'         => 'required|uuid',
 *               'status'     => 'required|string|in:pending',
 *               'created_at' => 'required|date',
 *           ],
 *       ],
 *
 *       '_meta' => [
 *           'source'       => 'https://api.payments.example.com/openapi.json',
 *           'generated_at' => '2026-07-01T12:00:00Z',
 *           'warnings'     => [
 *               'GET /orders/search: oneOf on field `filter` could not be mapped — marked TODO',
 *           ],
 *       ],
 *   ];
 */
final class SpecDefinition
{
    /** @param array<string, EndpointDefinition> $endpoints */
    public function __construct(
        public readonly string $filePath,
        public readonly array  $endpoints,
        public readonly array  $meta = [],
    ) {}

    public static function loadFromFile(string $path): self
    {
        if (! file_exists($path)) {
            throw new \RuntimeException("Siphon: definition file not found at [{$path}]");
        }

        $data = require $path;

        if (! is_array($data)) {
            throw new \RuntimeException("Siphon: definition file [{$path}] must return an array");
        }

        $meta      = $data['_meta'] ?? [];
        $endpoints = [];

        foreach ($data as $key => $entry) {
            if ($key === '_meta' || ! is_array($entry)) {
                continue;
            }

            // Key format: "METHOD /path"
            if (! preg_match('/^(GET|POST|PUT|PATCH|DELETE|HEAD|OPTIONS)\s+(\S+)$/i', $key, $m)) {
                continue;
            }

            $endpoints[$key] = new EndpointDefinition(
                method:     strtoupper($m[1]),
                path:       $m[2],
                rules:      $entry['rules']      ?? [],
                messages:   $entry['messages']   ?? [],
                request:    $entry['request']    ?? [],
                parameters: $entry['parameters'] ?? [],
            );
        }

        return new self($path, $endpoints, $meta);
    }

    public function endpoint(string $method, string $path): ?EndpointDefinition
    {
        $key = strtoupper($method) . ' ' . $path;
        return $this->endpoints[$key] ?? null;
    }

    /** Match path with {placeholders} against a concrete URL path */
    public function matchEndpoint(string $method, string $concretePath): ?EndpointDefinition
    {
        $method = strtoupper($method);

        foreach ($this->endpoints as $key => $def) {
            if ($def->method !== $method) {
                continue;
            }

            // Convert {placeholder} to regex
            $pattern = preg_replace('/\{[^}]+\}/', '[^/]+', preg_quote($def->path, '#'));

            if (preg_match("#^{$pattern}$#", $concretePath)) {
                return $def;
            }
        }

        return null;
    }
}
