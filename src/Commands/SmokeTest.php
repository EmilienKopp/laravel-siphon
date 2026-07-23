<?php

declare(strict_types=1);

namespace Splitstack\Siphon\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Splitstack\Siphon\Contracts\Endpoint;
use Splitstack\Siphon\Faker\PayloadGenerator;
use Splitstack\Siphon\Faker\SchemaFaker;
use Splitstack\Siphon\OpenApi\EndpointExtractor;
use Splitstack\Siphon\OpenApi\RefResolver;
use Splitstack\Siphon\OpenApi\SpecLoader;
use Splitstack\Siphon\Smoke\SmokeRunner;
use Throwable;

/**
 * Runs live smoke tests against an API, without generating files.
 *
 * Only GET, HEAD, and OPTIONS endpoints are tested by default.
 * Pass --allow-writes to also run POST, PUT, PATCH, and DELETE — only do
 * this against APIs you own or have explicit permission to test against.
 *
 * Usage:
 *   php artisan siphon:smoke --api=payments
 *   php artisan siphon:smoke --api=payments --tag=Orders --only-required
 *   php artisan siphon:smoke --api=payments --bail
 *   php artisan siphon:smoke --api=payments --allow-writes   # ⚠ mutating
 */
class SmokeTest extends Command
{
    protected $signature = 'siphon:smoke
        {--api=           : Named API entry from config/siphon.php (required)}
        {--path=          : Filter to a specific path}
        {--method=        : Filter to a specific HTTP method}
        {--tag=           : Filter by OpenAPI operation tag}
        {--only-required  : Only include required fields in generated request payloads}
        {--depth=         : Override max $ref resolution depth}
        {--bail           : Stop on first failure}
        {--timeout=10     : HTTP timeout per request (seconds)}
        {--allow-writes   : Also run POST, PUT, PATCH, DELETE — only use against APIs you own}';

    protected $description = 'Run live smoke tests against an API using fake payloads from its OpenAPI spec.';

    private int $passed  = 0;
    private int $failed  = 0;
    private int $skipped = 0;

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

        $allowWrites = (bool) $this->option('allow-writes');

        if ($allowWrites) {
            $this->printWritesDisclaimer();
        }

        $this->info("Loading spec for [{$apiKey}]…");

        try {
            $spec = $loader->load($apiConfig);
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $baseUrl      = rtrim($apiConfig['http_base_url'] ?? $spec['servers'][0]['url'] ?? '', '/');
        $headers      = $apiConfig['headers'] ?? [];
        $maxDepth     = (int) ($this->option('depth') ?? config('siphon.max_depth', 8));
        $timeout      = (int) $this->option('timeout');
        $onlyRequired = (bool) $this->option('only-required');
        $bail         = (bool) $this->option('bail');

        $resolver  = new RefResolver($maxDepth);
        $faker     = new SchemaFaker(config('siphon.locale', 'en_US'));
        $endpoints = (new EndpointExtractor)->extract($spec);
        $endpoints = $this->filterEndpoints($endpoints);

        if (empty($endpoints)) {
            $this->warn('No endpoints matched filters.');
            return self::SUCCESS;
        }

        $this->line(sprintf(
            'Smoke-testing <fg=cyan>%d</> endpoint(s) against <fg=yellow>%s</>',
            count($endpoints),
            $baseUrl,
        ));

        if (! $allowWrites) {
            $this->line('<fg=gray>Non-read endpoints will be skipped. Pass --allow-writes to include them.</>');
        }

        $this->newLine();

        foreach ($endpoints as $endpoint) {
            if (! $allowWrites && ! in_array($endpoint->method, SmokeRunner::SAFE_METHODS, true)) {
                $this->line(
                    "  <fg=yellow>SKIP</>  {$endpoint->method} {$endpoint->path}"
                    . '  <fg=gray>— mutating method, skipped (pass --allow-writes to run)</>'
                );
                $this->skipped++;
                continue;
            }

            $generator = new PayloadGenerator($faker, $resolver, $spec);

            try {
                $payload = $generator->generate($endpoint, $onlyRequired);
            } catch (Throwable $e) {
                $this->warn("  SKIP  {$endpoint->label()} — payload error: {$e->getMessage()}");
                $this->skipped++;
                continue;
            }

            $result = $this->runRequest($endpoint, $payload, $baseUrl, $headers, $timeout);

            if ($result['passed']) {
                $this->line(
                    "  <fg=green>PASS</>  {$endpoint->method} {$endpoint->path}"
                    . "  <fg=gray>[HTTP {$result['status']}]</>"
                );
                $this->passed++;
            } else {
                $this->line(
                    "  <fg=red>FAIL</>  {$endpoint->method} {$endpoint->path}"
                    . "  <fg=gray>[HTTP {$result['status']}]</>"
                );

                foreach ($result['errors'] as $error) {
                    $this->line("         <fg=red>↳ {$error}</>");
                }

                $this->failed++;

                if ($bail) {
                    $this->newLine();
                    $this->error('Bailing on first failure.');
                    break;
                }
            }
        }

        $this->newLine();
        $this->line(sprintf(
            'Results: <fg=green>%d passed</> / <fg=red>%d failed</> / <fg=yellow>%d skipped</>',
            $this->passed,
            $this->failed,
            $this->skipped,
        ));

        return $this->failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    // =========================================================================
    // HTTP execution
    // =========================================================================

    private function runRequest(
        Endpoint $endpoint,
        array    $payload,
        string   $baseUrl,
        array    $headers,
        int      $timeout,
    ): array {
        $path = $this->buildPath($endpoint, $payload['parameters']);
        $url  = $baseUrl . $path;

        $queryParams = $this->extractQueryParams($endpoint, $payload['parameters']);
        if ($queryParams) {
            $url .= '?' . http_build_query($queryParams);
        }

        $errors = [];

        try {
            $client   = Http::withHeaders($headers)->timeout($timeout);
            $method   = strtolower($endpoint->method);
            $response = $payload['request']
                ? $client->{$method}($url, $payload['request'])
                : $client->{$method}($url);

            $status = $response->status();

            if (! $response->successful()) {
                $errors[] = "Non-2xx response: HTTP {$status}";
            }

            $successCodes = array_filter(
                array_keys($endpoint->responses),
                fn ($c) => str_starts_with((string) $c, '2'),
            );

            if ($successCodes && ! in_array((string) $status, array_map('strval', $successCodes), true)) {
                $errors[] = sprintf(
                    'Status %d not in documented success codes: %s',
                    $status,
                    implode(', ', $successCodes),
                );
            }

            $responseSchema = $endpoint->primaryResponseSchema();
            if ($responseSchema && isset($responseSchema['properties']) && $response->successful()) {
                $required = $responseSchema['required'] ?? [];
                $body     = $response->json() ?? [];

                foreach ($required as $key) {
                    if (! array_key_exists($key, $body)) {
                        $errors[] = "Response missing required key: \"{$key}\"";
                    }
                }
            }

            return ['passed' => empty($errors), 'status' => $status, 'errors' => $errors];

        } catch (Throwable $e) {
            return ['passed' => false, 'status' => 0, 'errors' => ["Request failed: {$e->getMessage()}"]];
        }
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    private function filterEndpoints(array $endpoints): array
    {
        $pathFilter   = $this->option('path');
        $methodFilter = $this->option('method') ? strtoupper($this->option('method')) : null;
        $tagFilter    = $this->option('tag');

        return array_filter($endpoints, function (Endpoint $ep) use ($pathFilter, $methodFilter, $tagFilter) {
            if ($pathFilter   && ! str_contains($ep->path, $pathFilter))    return false;
            if ($methodFilter && $ep->method !== $methodFilter)              return false;
            if ($tagFilter    && ! in_array($tagFilter, $ep->tags, true))   return false;
            return true;
        });
    }

    private function buildPath(Endpoint $endpoint, array $parameters): string
    {
        $path = $endpoint->path;
        foreach ($endpoint->parameters as $param) {
            if (($param['in'] ?? '') === 'path') {
                $name  = $param['name'];
                $value = $parameters[$name] ?? '1';
                $path  = str_replace('{' . $name . '}', urlencode((string) $value), $path);
            }
        }
        return $path;
    }

    private function extractQueryParams(Endpoint $endpoint, array $parameters): array
    {
        $query = [];
        foreach ($endpoint->parameters as $param) {
            if (($param['in'] ?? '') === 'query' && isset($parameters[$param['name']])) {
                $query[$param['name']] = $parameters[$param['name']];
            }
        }
        return $query;
    }

    private function printWritesDisclaimer(): void
    {
        $this->newLine();
        $this->line('  <fg=yellow;options=bold>⚠  WARNING — --allow-writes is active</>');
        $this->line('  <fg=yellow>   POST, PUT, PATCH, and DELETE requests will be sent to the live API.</>');
        $this->line('  <fg=yellow>   Fake payloads may create records, trigger emails, or cause other</>');
        $this->line('  <fg=yellow>   real side-effects. Only use this against APIs you own or have</>');
        $this->line('  <fg=yellow>   explicit permission to test with mutating requests.</>');
        $this->newLine();
    }
}
