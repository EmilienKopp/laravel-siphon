<?php

declare(strict_types=1);

namespace Splitstack\Siphon\OpenApi;

use RuntimeException;

/**
 * Resolves JSON $ref pointers within an OpenAPI 3.x spec.
 *
 * Only internal refs (#/components/...) are supported.
 * External file refs ($ref: './other.yaml') are not resolved — they are left
 * in place and logged as warnings, because following them would require
 * re-fetching remote files, which is out of scope for a seeding tool.
 *
 * Circular references are broken at $maxDepth by emitting a sentinel:
 *   ['$circular' => '#/components/schemas/Foo']
 */
class RefResolver
{
    /** Tracks the ref chain to detect cycles */
    private array $resolutionStack = [];

    public function __construct(
        private readonly int $maxDepth = 8,
    ) {}

    /**
     * Resolve all $refs in $schema using $spec as the document root.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $spec    Full OpenAPI document
     * @return array<string, mixed>
     */
    public function resolve(array $schema, array $spec, int $depth = 0): array
    {
        if (isset($schema['$ref'])) {
            return $this->resolveRef($schema['$ref'], $spec, $depth);
        }

        // Walk all keys recursively
        foreach ($schema as $key => $value) {
            if (is_array($value)) {
                $schema[$key] = $this->resolve($value, $spec, $depth);
            }
        }

        // Merge allOf / anyOf / oneOf into a single flattened schema
        foreach (['allOf', 'anyOf', 'oneOf'] as $combiner) {
            if (isset($schema[$combiner]) && is_array($schema[$combiner])) {
                $schema = $this->mergeCombiner($combiner, $schema, $spec, $depth);
            }
        }

        return $schema;
    }

    // -------------------------------------------------------------------------

    private function resolveRef(string $ref, array $spec, int $depth): array
    {
        if (! str_starts_with($ref, '#/')) {
            // External ref — leave it and warn; don't crash
            return ['$unresolved_external_ref' => $ref];
        }

        // Depth guard
        if ($depth >= $this->maxDepth) {
            return ['$circular' => $ref, '$depth_limit' => $this->maxDepth];
        }

        // Cycle guard
        if (in_array($ref, $this->resolutionStack, true)) {
            return ['$circular' => $ref];
        }

        $this->resolutionStack[] = $ref;

        $resolved = $this->followPointer($ref, $spec);
        $result   = $this->resolve($resolved, $spec, $depth + 1);

        array_pop($this->resolutionStack);

        return $result;
    }

    /**
     * Follow a JSON Pointer like #/components/schemas/Foo through the spec.
     */
    private function followPointer(string $ref, array $spec): array
    {
        // Strip leading '#/'
        $pointer = substr($ref, 2);
        $parts   = explode('/', $pointer);
        $node    = $spec;

        foreach ($parts as $part) {
            // JSON Pointer escaping: ~1 = '/', ~0 = '~'
            $part = str_replace(['~1', '~0'], ['/', '~'], $part);

            if (! array_key_exists($part, $node)) {
                throw new RuntimeException(
                    "Siphon: \$ref \"{$ref}\" could not be resolved — key \"{$part}\" not found."
                );
            }

            $node = $node[$part];
        }

        if (! is_array($node)) {
            throw new RuntimeException(
                "Siphon: \$ref \"{$ref}\" resolved to a non-array value."
            );
        }

        return $node;
    }

    /**
     * Merge allOf / oneOf / anyOf sub-schemas into the parent schema.
     *
     * Strategy:
     *  - allOf: merge all sub-schemas (intersection)
     *  - oneOf / anyOf: pick the first concrete (non-$ref) sub-schema,
     *    falling back to the first resolved one
     */
    private function mergeCombiner(string $combiner, array $schema, array $spec, int $depth): array
    {
        $subSchemas = array_map(
            fn ($sub) => $this->resolve($sub, $spec, $depth + 1),
            $schema[$combiner],
        );

        unset($schema[$combiner]);

        if ($combiner === 'allOf') {
            foreach ($subSchemas as $sub) {
                $schema = $this->mergeSchemas($schema, $sub);
            }
        } else {
            // oneOf / anyOf — pick first non-sentinel
            $pick = collect($subSchemas)
                ->first(fn ($s) => ! isset($s['$circular']) && ! isset($s['$unresolved_external_ref']));

            if ($pick) {
                $schema = $this->mergeSchemas($schema, $pick);
            }
        }

        return $schema;
    }

    private function mergeSchemas(array $base, array $override): array
    {
        // Properties are deep-merged; everything else is overridden
        if (isset($override['properties'])) {
            $base['properties'] = array_merge(
                $base['properties'] ?? [],
                $override['properties'],
            );
        }

        if (isset($override['required'])) {
            $base['required'] = array_unique(array_merge(
                $base['required'] ?? [],
                $override['required'],
            ));
        }

        foreach ($override as $key => $value) {
            if (! in_array($key, ['properties', 'required'], true)) {
                $base[$key] = $value;
            }
        }

        return $base;
    }
}
