<?php

declare(strict_types=1);

namespace Splitstack\Siphon\Commands;

use Illuminate\Console\Command;
use Splitstack\Siphon\Converter\DefinitionFileWriter;
use Splitstack\Siphon\Converter\SchemaToRulesConverter;
use Splitstack\Siphon\OpenApi\EndpointExtractor;
use Splitstack\Siphon\OpenApi\RefResolver;
use Splitstack\Siphon\OpenApi\SpecLoader;
use Throwable;

/**
 * Converts an OpenAPI 3.x spec into a Siphon PHP (or JSON) definition file
 * containing Laravel validation rules for each endpoint's response (and
 * optionally request) body.
 *
 * This is a one-shot intentional action — run it when you want to capture
 * the current contract of a dependency. The resulting file is the source of
 * truth for smoke tests; edit it freely after generation.
 *
 * Usage:
 *   php artisan siphon:convert --api=payments
 *   php artisan siphon:convert --api=payments --output=siphon/payments.php
 *   php artisan siphon:convert --api=payments --format=json
 *   php artisan siphon:convert --api=payments --include-request --tag=Orders
 *   php artisan siphon:convert --api=payments --depth=6 --force
 */
class ConvertSpec extends Command
{
    protected $signature = 'siphon:convert
        {--api=              : Named API entry from config/siphon.php (required)}
        {--output=           : Output file path (default: siphon/<api>.php in project root)}
        {--format=php        : php | json}
        {--include-request   : Also generate request body rules (for layer 3 use)}
        {--path=             : Filter to a specific path}
        {--method=           : Filter to a specific HTTP method}
        {--tag=              : Filter by OpenAPI operation tag}
        {--depth=            : Override max $ref resolution depth}
        {--force             : Overwrite existing output file}';

    protected $description = 'Convert an OpenAPI spec to a Siphon Laravel-rules definition file.';

    public function handle(SpecLoader $loader): int
    {
        $apiKey = $this->option('api');

        if (! $apiKey) {
            $this->error('--api is required.');
            return self::FAILURE;
        }

        $apiConfig = config("siphon.apis.{$apiKey}");

        if (! $apiConfig) {
            $this->error("No API config found for [{$apiKey}].");
            return self::FAILURE;
        }

        // ── Determine output path ────────────────────────────────────────────
        $format     = $this->option('format') ?? 'php';
        $ext        = $format === 'json' ? 'json' : 'php';
        $outputPath = $this->option('output')
            ?? base_path("siphon/{$apiKey}.{$ext}");

        if (file_exists($outputPath) && ! $this->option('force')) {
            $this->error("Output file already exists: {$outputPath}");
            $this->line('Use --force to overwrite.');
            return self::FAILURE;
        }

        // ── Load spec ────────────────────────────────────────────────────────
        $this->info("Loading spec for [{$apiKey}]…");

        try {
            $spec = $loader->load($apiConfig);
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $maxDepth = (int) ($this->option('depth') ?? config('siphon.max_depth', 8));
        $resolver = new RefResolver($maxDepth);
        $extractor = new EndpointExtractor;
        $converter = new SchemaToRulesConverter;
        $writer    = new DefinitionFileWriter;

        $endpoints   = $extractor->extract($spec);
        $endpoints   = $this->filterEndpoints($endpoints);
        $includeReq  = (bool) $this->option('include-request');
        $generated   = [];
        $globalWarns = [];

        $this->info(sprintf('Converting %d endpoint(s)…', count($endpoints)));
        $this->newLine();

        foreach ($endpoints as $endpoint) {
            $key        = $endpoint->method . ' ' . $endpoint->path;
            $warnings   = [];
            $rules      = [];
            $reqRules   = [];

            // ── Response rules ───────────────────────────────────────────────
            $responseSchema = $endpoint->primaryResponseSchema();

            if ($responseSchema !== null) {
                try {
                    $resolved = $resolver->resolve($responseSchema, $spec);
                    $rules    = $converter->convert($resolved, prefix: '', required: true);
                    $warnings = array_merge($warnings, $converter->warnings());
                } catch (Throwable $e) {
                    $warnings[] = "Response schema conversion failed: {$e->getMessage()}";
                    $rules      = ['// TODO: conversion failed — ' . $e->getMessage()];
                }
            } else {
                $warnings[] = 'No documented success response schema found.';
            }

            // ── Request rules (optional) ─────────────────────────────────────
            if ($includeReq && $endpoint->requestSchema !== null) {
                try {
                    $resolved = $resolver->resolve($endpoint->requestSchema, $spec);
                    $reqRules = $converter->convert($resolved, prefix: '', required: true);
                    $warnings = array_merge($warnings, array_map(
                        fn ($w) => '[request] ' . $w,
                        $converter->warnings(),
                    ));
                } catch (Throwable $e) {
                    $warnings[] = "[request] Conversion failed: {$e->getMessage()}";
                }
            }

            $generated[$key] = [
                'rules'    => $rules,
                'request'  => $reqRules,
                'warnings' => $warnings,
            ];

            $status = empty($warnings) ? '<fg=green>OK</>' : '<fg=yellow>WARN</>';
            $this->line("  {$status}  {$key}");

            foreach ($warnings as $w) {
                $this->line("       <fg=yellow>⚠</> {$w}");
            }

            $globalWarns = array_merge(
                $globalWarns,
                array_map(fn ($w) => "{$key}: {$w}", $warnings),
            );
        }

        // ── Write output ─────────────────────────────────────────────────────
        $outputDir = dirname($outputPath);
        if (! is_dir($outputDir)) {
            mkdir($outputDir, 0755, true);
        }

        $meta = [
            'source'       => $apiConfig['source'],
            'generated_at' => now()->toIso8601String(),
            'warnings'     => $globalWarns,
        ];

        if ($format === 'json') {
            $writer->writeJson($outputPath, $generated, $meta);
        } else {
            $writer->writePhp($outputPath, $generated, $meta);
        }

        $this->newLine();
        $this->info("Written to: {$outputPath}");

        if (! empty($globalWarns)) {
            $this->newLine();
            $this->warn(count($globalWarns) . ' warning(s) — review TODO markers in the output file.');
        }

        return self::SUCCESS;
    }

    // =========================================================================

    private function filterEndpoints(array $endpoints): array
    {
        $pathFilter   = $this->option('path');
        $methodFilter = $this->option('method') ? strtoupper($this->option('method')) : null;
        $tagFilter    = $this->option('tag');

        return array_filter($endpoints, function ($ep) use ($pathFilter, $methodFilter, $tagFilter) {
            if ($pathFilter   && ! str_contains($ep->path, $pathFilter))         return false;
            if ($methodFilter && $ep->method !== $methodFilter)                  return false;
            if ($tagFilter    && ! in_array($tagFilter, $ep->tags, true))        return false;
            return true;
        });
    }
}
