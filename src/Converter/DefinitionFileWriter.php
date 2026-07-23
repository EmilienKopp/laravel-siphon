<?php

declare(strict_types=1);

namespace Splitstack\Siphon\Converter;

use Splitstack\Siphon\Contracts\EndpointDefinition;

/**
 * Writes a generated set of endpoint definitions to disk,
 * either as a .php return array or a .json file.
 */
class DefinitionFileWriter
{
    /**
     * @param array<string, array{rules: array, request: array, warnings: string[]}> $endpoints
     */
    public function writePhp(
        string $outputPath,
        array  $endpoints,
        array  $globalMeta = [],
    ): void {
        $lines   = [];
        $lines[] = '<?php';
        $lines[] = '';
        $lines[] = '/**';
        $lines[] = ' * Siphon definition file — auto-generated, safe to edit.';
        $lines[] = ' * Re-generate: php artisan siphon:convert --api=<name> --output=' . $outputPath;

        if (! empty($globalMeta['source'])) {
            $lines[] = ' * Source: ' . $globalMeta['source'];
        }

        if (! empty($globalMeta['generated_at'])) {
            $lines[] = ' * Generated: ' . $globalMeta['generated_at'];
        }

        $allWarnings = array_merge(
            $globalMeta['warnings'] ?? [],
            ...array_column($endpoints, 'warnings'),
        );

        if (! empty($allWarnings)) {
            $lines[] = ' *';
            $lines[] = ' * Conversion warnings:';
            foreach ($allWarnings as $w) {
                $lines[] = ' *   - ' . $w;
            }
        }

        $lines[] = ' */';
        $lines[] = '';
        $lines[] = 'return [';
        $lines[] = '';

        // _meta block
        $lines[] = "    '_meta' => [";
        $lines[] = "        'source'       => " . $this->phpVal($globalMeta['source'] ?? '') . ',';
        $lines[] = "        'generated_at' => " . $this->phpVal($globalMeta['generated_at'] ?? '') . ',';
        $lines[] = "        'warnings'     => " . $this->phpArray($allWarnings, 8) . ',';
        $lines[] = '    ],';
        $lines[] = '';

        foreach ($endpoints as $key => $data) {
            $lines[] = "    // ── {$key} " . str_repeat('─', max(0, 60 - strlen($key)));

            if (! empty($data['warnings'])) {
                foreach ($data['warnings'] as $w) {
                    $lines[] = '    // ⚠ ' . $w;
                }
            }

            $lines[] = "    '{$key}' => [";

            // request rules (if any)
            if (! empty($data['request'])) {
                $lines[] = "        'request' => " . $this->phpArray($data['request'], 8) . ',';
            }

            // response rules
            $lines[] = "        'rules' => " . $this->phpArray($data['rules'], 8) . ',';

            $lines[] = '    ],';
            $lines[] = '';
        }

        $lines[] = '];';

        file_put_contents($outputPath, implode("\n", $lines));
    }

    /**
     * @param array<string, array{rules: array, request: array, warnings: string[]}> $endpoints
     */
    public function writeJson(
        string $outputPath,
        array  $endpoints,
        array  $globalMeta = [],
    ): void {
        $out = ['_meta' => $globalMeta];

        foreach ($endpoints as $key => $data) {
            $out[$key] = [
                'rules'    => $data['rules'],
                'request'  => $data['request'] ?? [],
                'warnings' => $data['warnings'] ?? [],
            ];
        }

        file_put_contents(
            $outputPath,
            json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }

    // =========================================================================

    /**
     * Render a PHP value (scalar or flat array) as PHP source code.
     */
    private function phpVal(mixed $value): string
    {
        if (is_null($value))   return 'null';
        if (is_bool($value))   return $value ? 'true' : 'false';
        if (is_int($value))    return (string) $value;
        if (is_float($value))  return (string) $value;
        if (is_string($value)) return "'" . addslashes($value) . "'";
        return var_export($value, true);
    }

    /**
     * Render an array as indented PHP source code.
     */
    private function phpArray(array $arr, int $indent = 4): string
    {
        if (empty($arr)) {
            return '[]';
        }

        $pad     = str_repeat(' ', $indent);
        $inner   = str_repeat(' ', $indent + 4);
        $isList  = array_is_list($arr);
        $lines   = ['['];

        foreach ($arr as $k => $v) {
            $keyPart = $isList ? '' : ("'" . addslashes((string) $k) . "' => ");

            if (is_array($v)) {
                // Inline short arrays (rule lists like ['required', 'string'])
                if (array_is_list($v) && count($v) <= 6 && max(array_map('strlen', array_map('strval', $v))) < 40) {
                    $items  = implode(', ', array_map(fn ($s) => $this->phpVal($s), $v));
                    $lines[] = $inner . $keyPart . '[' . $items . '],';
                } else {
                    $lines[] = $inner . $keyPart . $this->phpArray($v, $indent + 4) . ',';
                }
            } else {
                $lines[] = $inner . $keyPart . $this->phpVal($v) . ',';
            }
        }

        $lines[] = $pad . ']';

        return implode("\n", $lines);
    }
}
