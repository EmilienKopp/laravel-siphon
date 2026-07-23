<?php

declare(strict_types=1);

namespace Splitstack\Siphon\Commands;

use Illuminate\Console\Command;
use Splitstack\Siphon\Contracts\Endpoint;
use Splitstack\Siphon\Faker\PayloadGenerator;
use Splitstack\Siphon\Faker\SchemaFaker;
use Splitstack\Siphon\OpenApi\EndpointExtractor;
use Splitstack\Siphon\OpenApi\RefResolver;
use Splitstack\Siphon\OpenApi\SpecLoader;
use Throwable;

/**
 * Generates fake request/response payloads from an OpenAPI 3.x spec.
 *
 * Usage:
 *   php artisan siphon:payloads --api=payments
 *   php artisan siphon:payloads --api=payments --only-required
 *   php artisan siphon:payloads --api=payments --path=/orders --method=POST
 *   php artisan siphon:payloads --api=payments --tag=Orders --format=json
 *   php artisan siphon:payloads --api=payments --depth=4
 */
class GeneratePayloads extends Command
{
    protected $signature = 'siphon:payloads
        {--api=              : Named API entry from config/siphon.php (required)}
        {--path=             : Filter to a specific path (substring match)}
        {--method=           : Filter to a specific HTTP method (GET, POST, …)}
        {--tag=              : Filter by OpenAPI operation tag}
        {--operation=        : Filter by operationId}
        {--only-required     : Only include required fields in generated payloads}
        {--depth=            : Override max $ref resolution depth from config}
        {--format=table      : Output format: table | json | pretty-json}
        {--output=           : Write output to this file path instead of stdout}';

    protected $description = 'Generate fake request/response payloads from an OpenAPI spec.';

    public function handle(SpecLoader $loader): int
    {
        $apiKey = $this->option('api');

        if (! $apiKey) {
            $this->error('--api is required. Available: ' . implode(', ', array_keys(config('siphon.apis', []))));
            return self::FAILURE;
        }

        $apiConfig = config("siphon.apis.{$apiKey}");

        if (! $apiConfig) {
            $this->error("No API config found for [{$apiKey}].");
            return self::FAILURE;
        }

        // ── Load & resolve ────────────────────────────────────────────────────
        $this->info("Loading spec for [{$apiKey}]…");

        try {
            $spec = $loader->load($apiConfig);
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $maxDepth = (int) ($this->option('depth') ?? config('siphon.max_depth', 8));
        $resolver = new RefResolver($maxDepth);
        $faker    = new SchemaFaker(config('siphon.locale', 'en_US'));

        $endpoints = (new EndpointExtractor)->extract($spec);
        $endpoints = $this->filterEndpoints($endpoints);

        if (empty($endpoints)) {
            $this->warn('No endpoints matched the given filters.');
            return self::SUCCESS;
        }

        $this->info(sprintf('Generating payloads for %d endpoint(s)…', count($endpoints)));
        $this->newLine();

        // ── Generate ─────────────────────────────────────────────────────────
        $onlyRequired = (bool) $this->option('only-required');
        $results      = [];

        foreach ($endpoints as $endpoint) {
            $generator = new PayloadGenerator($faker, $resolver, $spec);

            try {
                $payload = $generator->generate($endpoint, $onlyRequired);
            } catch (Throwable $e) {
                $this->warn("  {$endpoint->label()}: FAILED — {$e->getMessage()}");
                continue;
            }

            $results[$endpoint->label()] = [
                'endpoint' => [
                    'method' => $endpoint->method,
                    'path'   => $endpoint->path,
                    'tags'   => $endpoint->tags,
                ],
                'payload' => $payload,
            ];
        }

        // ── Output ───────────────────────────────────────────────────────────
        $this->outputResults($results);

        return self::SUCCESS;
    }

    // =========================================================================
    // Filters
    // =========================================================================

    /** @param Endpoint[] $endpoints */
    private function filterEndpoints(array $endpoints): array
    {
        $pathFilter      = $this->option('path');
        $methodFilter    = $this->option('method') ? strtoupper($this->option('method')) : null;
        $tagFilter       = $this->option('tag');
        $operationFilter = $this->option('operation');

        return array_filter($endpoints, function (Endpoint $ep) use (
            $pathFilter, $methodFilter, $tagFilter, $operationFilter
        ) {
            if ($pathFilter && ! str_contains($ep->path, $pathFilter)) {
                return false;
            }

            if ($methodFilter && $ep->method !== $methodFilter) {
                return false;
            }

            if ($tagFilter && ! in_array($tagFilter, $ep->tags, true)) {
                return false;
            }

            if ($operationFilter && $ep->operationId !== $operationFilter) {
                return false;
            }

            return true;
        });
    }

    // =========================================================================
    // Output
    // =========================================================================

    private function outputResults(array $results): void
    {
        $format = $this->option('format') ?? 'table';

        $rendered = match ($format) {
            'json'        => json_encode($results, JSON_THROW_ON_ERROR),
            'pretty-json' => json_encode($results, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            default       => null, // handled separately as table
        };

        $outputPath = $this->option('output');

        if ($rendered !== null) {
            if ($outputPath) {
                file_put_contents($outputPath, $rendered);
                $this->info("Output written to {$outputPath}");
            } else {
                $this->line($rendered);
            }
            return;
        }

        // Table mode — one table per endpoint
        foreach ($results as $label => $data) {
            $this->line("<fg=cyan;options=bold>{$label}</>");
            $this->line("  <fg=yellow>{$data['endpoint']['method']}</> {$data['endpoint']['path']}");

            if (! empty($data['endpoint']['tags'])) {
                $this->line('  Tags: ' . implode(', ', $data['endpoint']['tags']));
            }

            $payload = $data['payload'];

            if ($payload['parameters']) {
                $this->newLine();
                $this->line('  <options=bold>Parameters</>');
                $this->table(
                    ['Name', 'Value'],
                    array_map(
                        fn ($k, $v) => [$k, is_scalar($v) ? $v : json_encode($v)],
                        array_keys($payload['parameters']),
                        $payload['parameters'],
                    ),
                );
            }

            if ($payload['request'] !== null) {
                $this->newLine();
                $this->line('  <options=bold>Request Body</>');
                $this->line('  ' . json_encode($payload['request'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            }

            if ($payload['response'] !== null) {
                $this->newLine();
                $this->line('  <options=bold>Response Body (primary 2xx)</>');
                $this->line('  ' . json_encode($payload['response'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            }

            $this->newLine();
            $this->line(str_repeat('─', 72));
            $this->newLine();
        }
    }
}
