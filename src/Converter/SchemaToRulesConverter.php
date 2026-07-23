<?php

declare(strict_types=1);

namespace Splitstack\Siphon\Converter;

/**
 * Converts a fully-resolved OpenAPI 3.x JSON Schema into a flat Laravel
 * validation rules array (dot-notation).
 *
 * Mapping priorities:
 *   1. nullable     → 'nullable' prepended
 *   2. enum         → 'in:a,b,c'
 *   3. type=object  → recurse into properties, dot-prefix each child
 *   4. type=array   → 'array', recurse into items with '.*' suffix
 *   5. type=string  → map format to a Laravel rule, fall back to 'string'
 *   6. type=integer → 'integer', add min/max
 *   7. type=number  → 'numeric', add min/max
 *   8. type=boolean → 'boolean'
 *   9. allOf        → merge all sub-schemas (best effort)
 *  10. oneOf/anyOf  → take first branch, emit TODO warning
 *  11. $circular    → emit TODO sentinel, skip
 */
class SchemaToRulesConverter
{
    /** Collected human-readable warnings about lossy mappings */
    private array $warnings = [];

    /**
     * @param  array<string,mixed>  $schema   Fully-resolved JSON Schema node
     * @param  string               $prefix   Dot-notation prefix for nested keys
     * @param  bool                 $required Whether this field is required by its parent
     * @return array<string,string|array>     Flat Laravel rules array
     */
    public function convert(array $schema, string $prefix = '', bool $required = true): array
    {
        $this->warnings = [];
        return $this->convertNode($schema, $prefix, $required);
    }

    public function warnings(): array
    {
        return $this->warnings;
    }

    // =========================================================================

    private function convertNode(array $schema, string $prefix, bool $required, int $depth = 0): array
    {
        // Circular ref sentinel from RefResolver
        if (isset($schema['$circular'])) {
            $key = $prefix ?: 'root';
            $this->warnings[] = "{$key}: circular \$ref ({$schema['$circular']}) — rule left as TODO";
            return $prefix ? [$prefix => ['sometimes', '// TODO: circular ref ' . $schema['$circular']]] : [];
        }

        // Unresolved external $ref
        if (isset($schema['$unresolved_external_ref'])) {
            $key = $prefix ?: 'root';
            $this->warnings[] = "{$key}: external \$ref ({$schema['$unresolved_external_ref']}) was not resolved";
            return $prefix ? [$prefix => ['sometimes', '// TODO: external ref']] : [];
        }

        // Handle combiners first (they take precedence over type)
        if (isset($schema['allOf'])) {
            return $this->convertAllOf($schema, $prefix, $required, $depth);
        }

        if (isset($schema['oneOf']) || isset($schema['anyOf'])) {
            return $this->convertOneAnyOf($schema, $prefix, $required, $depth);
        }

        $type     = $schema['type'] ?? $this->inferType($schema);
        $nullable = $schema['nullable'] ?? false;

        return match ($type) {
            'object'  => $this->convertObject($schema, $prefix, $required, $nullable, $depth),
            'array'   => $this->convertArray($schema, $prefix, $required, $nullable, $depth),
            'string'  => $this->convertString($schema, $prefix, $required, $nullable),
            'integer' => $this->convertInteger($schema, $prefix, $required, $nullable),
            'number'  => $this->convertNumber($schema, $prefix, $required, $nullable),
            'boolean' => $this->convertBoolean($prefix, $required, $nullable),
            'null'    => $prefix ? [$prefix => 'nullable'] : [],
            default   => $this->convertUnknown($schema, $prefix, $required, $nullable),
        };
    }

    // =========================================================================
    // Type handlers
    // =========================================================================

    private function convertObject(
        array  $schema,
        string $prefix,
        bool   $required,
        bool   $nullable,
        int    $depth,
    ): array {
        $rules       = [];
        $properties  = $schema['properties'] ?? [];
        $requiredKeys = $schema['required']  ?? [];

        // The object field itself
        if ($prefix !== '') {
            $fieldRules = [$required ? 'required' : 'sometimes', 'array'];
            if ($nullable) {
                array_unshift($fieldRules, 'nullable');
            }
            $rules[$prefix] = $fieldRules;
        }

        foreach ($properties as $name => $propSchema) {
            $childPrefix   = $prefix !== '' ? "{$prefix}.{$name}" : $name;
            $childRequired = in_array($name, $requiredKeys, true);

            $rules = array_merge(
                $rules,
                $this->convertNode($propSchema, $childPrefix, $childRequired, $depth + 1),
            );
        }

        // additionalProperties warning
        if (isset($schema['additionalProperties']) && $schema['additionalProperties'] !== false) {
            $this->warnings[] = ($prefix ?: 'root') . ': has additionalProperties — only known keys are validated';
        }

        return $rules;
    }

    private function convertArray(
        array  $schema,
        string $prefix,
        bool   $required,
        bool   $nullable,
        int    $depth,
    ): array {
        $fieldRules = [$required ? 'required' : 'sometimes', 'array'];

        if ($nullable) {
            array_unshift($fieldRules, 'nullable');
        }

        if (isset($schema['minItems'])) {
            $fieldRules[] = 'min:' . $schema['minItems'];
        }

        if (isset($schema['maxItems'])) {
            $fieldRules[] = 'max:' . $schema['maxItems'];
        }

        $rules = $prefix !== '' ? [$prefix => $fieldRules] : [];

        // Recurse into items schema
        if (isset($schema['items']) && is_array($schema['items'])) {
            $itemPrefix = ($prefix !== '' ? $prefix : '') . '.*';
            $rules = array_merge(
                $rules,
                $this->convertNode($schema['items'], $itemPrefix, true, $depth + 1),
            );
        }

        return $rules;
    }

    private function convertString(
        array  $schema,
        string $prefix,
        bool   $required,
        bool   $nullable,
    ): array {
        $fieldRules = [$required ? 'required' : 'sometimes'];

        if ($nullable) {
            array_unshift($fieldRules, 'nullable');
        }

        // enum
        if (! empty($schema['enum'])) {
            $fieldRules[] = 'string';
            $fieldRules[] = 'in:' . implode(',', array_map('strval', $schema['enum']));
            return $prefix ? [$prefix => $fieldRules] : [];
        }

        // format
        $formatRule = $this->formatToRule($schema['format'] ?? null);

        if ($formatRule !== null) {
            // Some format rules (uuid, email, url) already imply string
            $fieldRules[] = $formatRule;
        } else {
            $fieldRules[] = 'string';
        }

        if (isset($schema['minLength'])) {
            $fieldRules[] = 'min:' . $schema['minLength'];
        }

        if (isset($schema['maxLength'])) {
            $fieldRules[] = 'max:' . $schema['maxLength'];
        }

        if (isset($schema['pattern'])) {
            $fieldRules[] = 'regex:/' . str_replace('/', '\/', $schema['pattern']) . '/';
        }

        return $prefix ? [$prefix => $fieldRules] : [];
    }

    private function convertInteger(
        array  $schema,
        string $prefix,
        bool   $required,
        bool   $nullable,
    ): array {
        $fieldRules = [$required ? 'required' : 'sometimes', 'integer'];

        if ($nullable) {
            array_unshift($fieldRules, 'nullable');
        }

        $this->applyNumericConstraints($fieldRules, $schema);

        return $prefix ? [$prefix => $fieldRules] : [];
    }

    private function convertNumber(
        array  $schema,
        string $prefix,
        bool   $required,
        bool   $nullable,
    ): array {
        $fieldRules = [$required ? 'required' : 'sometimes', 'numeric'];

        if ($nullable) {
            array_unshift($fieldRules, 'nullable');
        }

        $this->applyNumericConstraints($fieldRules, $schema);

        return $prefix ? [$prefix => $fieldRules] : [];
    }

    private function convertBoolean(string $prefix, bool $required, bool $nullable): array
    {
        $fieldRules = [$required ? 'required' : 'sometimes', 'boolean'];

        if ($nullable) {
            array_unshift($fieldRules, 'nullable');
        }

        return $prefix ? [$prefix => $fieldRules] : [];
    }

    private function convertUnknown(
        array  $schema,
        string $prefix,
        bool   $required,
        bool   $nullable,
    ): array {
        $key = $prefix ?: 'root';
        $this->warnings[] = "{$key}: unknown/missing type — defaulted to 'string', review manually";

        $fieldRules = [$required ? 'required' : 'sometimes', 'string'];

        if ($nullable) {
            array_unshift($fieldRules, 'nullable');
        }

        return $prefix ? [$prefix => $fieldRules] : [];
    }

    // =========================================================================
    // Combiners
    // =========================================================================

    private function convertAllOf(array $schema, string $prefix, bool $required, int $depth): array
    {
        // Merge all sub-schemas into one flat rules set, later keys win
        $merged = [];

        foreach ($schema['allOf'] as $sub) {
            if (! is_array($sub)) {
                continue;
            }

            $merged = array_merge($merged, $this->convertNode($sub, $prefix, $required, $depth + 1));
        }

        // Handle any sibling properties alongside allOf
        if (isset($schema['properties'])) {
            $sibling = $schema;
            unset($sibling['allOf']);
            $merged = array_merge($merged, $this->convertNode($sibling, $prefix, $required, $depth));
        }

        return $merged;
    }

    private function convertOneAnyOf(array $schema, string $prefix, bool $required, int $depth): array
    {
        $combiner = isset($schema['oneOf']) ? 'oneOf' : 'anyOf';
        $branches = $schema[$combiner];
        $key      = $prefix ?: 'root';

        $this->warnings[] = sprintf(
            '%s: %s with %d branches — only first branch used, review manually',
            $key,
            $combiner,
            count($branches),
        );

        // Pick the first concrete (non-sentinel) branch
        $pick = null;
        foreach ($branches as $branch) {
            if (is_array($branch) && ! isset($branch['$circular']) && ! isset($branch['$unresolved_external_ref'])) {
                $pick = $branch;
                break;
            }
        }

        if ($pick === null) {
            return $prefix ? [$prefix => ['sometimes', '// TODO: ' . $combiner . ' — all branches unresolvable']] : [];
        }

        $rules    = $this->convertNode($pick, $prefix, $required, $depth + 1);
        $todoKey  = $prefix ?: '_root';

        // Inject a TODO marker alongside the generated rule
        if (isset($rules[$todoKey])) {
            $rules[$todoKey . '._TODO'] = '// ' . $combiner . ' — only first branch validated, review other branches';
        }

        return $rules;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Maps OpenAPI string formats to Laravel validation rules.
     * Returns null when no direct mapping exists (falls back to 'string').
     */
    private function formatToRule(?string $format): ?string
    {
        return match ($format) {
            'email', 'idn-email'            => 'email',
            'uuid'                          => 'uuid',
            'uri', 'url'                    => 'url',
            'ipv4'                          => 'ipv4',
            'ipv6'                          => 'ipv6',
            'ip'                            => 'ip',
            'date'                          => 'date_format:Y-m-d',
            'date-time'                     => 'date',
            'time'                          => 'date_format:H:i:s',
            'int32', 'int64'                => 'integer',
            'float', 'double'               => 'numeric',
            'byte'                          => 'string',  // base64 — no native rule
            'binary'                        => 'string',
            'password'                      => 'string',
            'hostname', 'idn-hostname'      => 'string',  // no native rule
            'uri-reference', 'uri-template' => 'string',
            null                            => null,
            default                         => null,      // unknown format → 'string'
        };
    }

    private function applyNumericConstraints(array &$rules, array $schema): void
    {
        $min = $schema['minimum']          ?? $schema['exclusiveMinimum'] ?? null;
        $max = $schema['maximum']          ?? $schema['exclusiveMaximum'] ?? null;

        if ($min !== null) {
            $rules[] = 'min:' . $min;
        }

        if ($max !== null) {
            $rules[] = 'max:' . $max;
        }

        if (isset($schema['multipleOf'])) {
            // No native Laravel rule — note it
            $this->warnings[] = 'multipleOf:' . $schema['multipleOf'] . ' has no Laravel equivalent — skipped';
        }
    }

    private function inferType(array $schema): string
    {
        if (isset($schema['properties'])) return 'object';
        if (isset($schema['items']))      return 'array';
        if (isset($schema['format']))     return 'string';
        return 'unknown';
    }
}
