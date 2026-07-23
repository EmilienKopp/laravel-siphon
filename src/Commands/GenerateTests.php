<?php

declare(strict_types=1);

namespace Splitstack\Siphon\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Splitstack\Siphon\Contracts\Endpoint;
use Splitstack\Siphon\Faker\PayloadGenerator;
use Splitstack\Siphon\Faker\SchemaFaker;
use Splitstack\Siphon\OpenApi\EndpointExtractor;
use Splitstack\Siphon\OpenApi\RefResolver;
use Splitstack\Siphon\OpenApi\SpecLoader;
use Throwable;

/**
 * Generates Pest or PHPUnit smoke test files from an OpenAPI 3.x spec.
 *
 * Each generated test:
 *   - Sends the fake request payload to the real API endpoint
 *   - Asserts the HTTP status matches a documented 2xx code
 *   - Asserts the response body shape matches the response schema (key presence)
 *
 * Usage:
 *   php artisan siphon:generate-tests --api=payments
 *   php artisan siphon:generate-tests --api=payments --framework=phpunit
 *   php artisan siphon:generate-tests --api=payments --only-required --tag=Orders
 *   php artisan siphon:generate-tests --api=payments --dry-run
 */
class GenerateTests extends Command
{
    protected $signature = 'siphon:generate-tests
        {--api=              : Named API entry from config/siphon.php (required)}
        {--framework=        : pest | phpunit (overrides config)}
        {--path=             : Filter to a specific path}
        {--method=           : Filter to a specific HTTP method}
        {--tag=              : Filter by OpenAPI operation tag}
        {--only-required     : Only include required fields in generated request payloads}
        {--depth=            : Override max $ref resolution depth}
        {--dry-run           : Print generated files to stdout without writing}
        {--force             : Overwrite existing test files}';

    protected $description = 'Generate Pest/PHPUnit smoke tests from an OpenAPI spec.';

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

        $this->info("Loading spec for [{$apiKey}]…");

        try {
            $spec = $loader->load($apiConfig);
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $maxDepth  = (int) ($this->option('depth') ?? config('siphon.max_depth', 8));
        $framework = $this->option('framework') ?? config('siphon.test_framework', 'pest');
        $outputDir = rtrim(config('siphon.test_output_path', base_path('tests/Siphon')), '/');
        $baseUrl   = $apiConfig['http_base_url'] ?? $this->extractBaseUrl($spec);
        $headers   = $apiConfig['headers'] ?? [];

        $resolver  = new RefResolver($maxDepth);
        $faker     = new SchemaFaker(config('siphon.locale', 'en_US'));
        $endpoints = (new EndpointExtractor)->extract($spec);
        $endpoints = $this->filterEndpoints($endpoints);

        if (empty($endpoints)) {
            $this->warn('No endpoints matched filters.');
            return self::SUCCESS;
        }

        $onlyRequired = (bool) $this->option('only-required');
        $dryRun       = (bool) $this->option('dry-run');
        $force        = (bool) $this->option('force');
        $written      = 0;
        $skipped      = 0;

        // Group endpoints by tag for file organisation
        $groups = $this->groupByTag($endpoints, $apiKey);

        foreach ($groups as $groupName => $groupEndpoints) {
            $generator = new PayloadGenerator($faker, $resolver, $spec);
            $className = Str::studly($apiKey) . Str::studly($groupName) . 'SmokeTest';
            $fileName  = $className . '.php';
            $filePath  = "{$outputDir}/{$fileName}";

            $content = $framework === 'pest'
                ? $this->renderPest($groupName, $groupEndpoints, $generator, $baseUrl, $headers, $onlyRequired, $apiKey)
                : $this->renderPhpUnit($className, $groupEndpoints, $generator, $baseUrl, $headers, $onlyRequired);

            if ($dryRun) {
                $this->line("<fg=cyan>{$fileName}</>");
                $this->line($content);
                $this->newLine();
                continue;
            }

            if (! is_dir($outputDir)) {
                mkdir($outputDir, 0755, true);
            }

            if (file_exists($filePath) && ! $force) {
                $this->warn("  Skipped (exists): {$filePath}  — use --force to overwrite");
                $skipped++;
                continue;
            }

            file_put_contents($filePath, $content);
            $this->line("  <fg=green>Written:</>  {$filePath}");
            $written++;
        }

        $this->newLine();
        $this->info("Done — {$written} file(s) written, {$skipped} skipped.");

        return self::SUCCESS;
    }

    // =========================================================================
    // Pest renderer
    // =========================================================================

    private function renderPest(
        string           $group,
        array            $endpoints,
        PayloadGenerator $generator,
        string           $baseUrl,
        array            $headers,
        bool             $onlyRequired,
        string           $apiKey,
    ): string {
        $headerPhp = $this->headersToPhp($headers, indent: 8);
        $lines     = [];

        $lines[] = '<?php';
        $lines[] = '';
        $lines[] = '/**';
        $lines[] = ' * Siphon smoke tests — ' . ucfirst($apiKey) . ' / ' . $group;
        $lines[] = ' * Auto-generated — do not edit by hand.';
        $lines[] = ' * Re-generate: php artisan siphon:generate-tests --api=' . $apiKey . ' --force';
        $lines[] = ' */';
        $lines[] = '';
        $lines[] = "uses()->group('siphon', '" . strtolower($apiKey) . "');";
        $lines[] = '';
        $lines[] = 'beforeEach(function () {';
        $lines[] = "    \$this->baseUrl = rtrim('" . $baseUrl . "', '/');";
        $lines[] = "    \$this->headers = [{$headerPhp}];";
        $lines[] = '});';
        $lines[] = '';

        foreach ($endpoints as $endpoint) {
            try {
                $payload = $generator->generate($endpoint, $onlyRequired);
            } catch (Throwable $e) {
                $lines[] = "// SKIPPED {$endpoint->label()} — {$e->getMessage()}";
                continue;
            }

            $testName       = $this->testName($endpoint);
            $resolvedPath   = $this->buildPath($endpoint, $payload['parameters']);
            $queryParams    = $this->extractQueryParams($endpoint, $payload['parameters']);
            $requestBody    = $payload['request'];
            $responseSchema = $endpoint->primaryResponseSchema();
            $successCodes   = $this->successCodes($endpoint);

            $lines[] = "test('{$testName}', function () {";
            $lines[] = "    \$path   = \$this->baseUrl . '" . $resolvedPath . "';";

            if ($queryParams) {
                $lines[] = '    $path   .= \'?\' . http_build_query(' . $this->arrayToPhp($queryParams, 8) . ');';
            }

            $lines[] = '';
            $lines[] = "    \$response = \Illuminate\Support\Facades\Http::withHeaders(\$this->headers)";

            if ($requestBody) {
                $bodyPhp  = $this->arrayToPhp($requestBody, 12);
                $lines[]  = "        ->" . strtolower($endpoint->method) . "(\$path, {$bodyPhp});";
            } else {
                $lines[] = "        ->" . strtolower($endpoint->method) . "(\$path);";
            }

            $lines[] = '';
            $lines[] = '    expect($response->successful())->toBeTrue(';
            $lines[] = '        "Expected 2xx, got " . $response->status()';
            $lines[] = '    );';

            if ($successCodes) {
                $codesPhp = '[' . implode(', ', $successCodes) . ']';
                $lines[]  = "    expect(\$response->status())->toBeIn({$codesPhp});";
            }

            if ($responseSchema && isset($responseSchema['properties'])) {
                $requiredKeys = $responseSchema['required'] ?? array_keys($responseSchema['properties']);
                foreach (array_slice($requiredKeys, 0, 5) as $key) {
                    $lines[] = "    expect(\$response->json())->toHaveKey('{$key}');";
                }
            }

            $lines[] = '});';
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    // =========================================================================
    // PHPUnit renderer
    // =========================================================================

    private function renderPhpUnit(
        string           $className,
        array            $endpoints,
        PayloadGenerator $generator,
        string           $baseUrl,
        array            $headers,
        bool             $onlyRequired,
    ): string {
        $headerPhp = $this->headersToPhp($headers, indent: 8);
        $lines     = [];

        $lines[] = '<?php';
        $lines[] = '';
        $lines[] = 'declare(strict_types=1);';
        $lines[] = '';
        $lines[] = 'namespace Tests\Siphon;';
        $lines[] = '';
        $lines[] = 'use Illuminate\Support\Facades\Http;';
        $lines[] = 'use PHPUnit\Framework\TestCase;';
        $lines[] = '';
        $lines[] = '/** @group siphon */';
        $lines[] = "class {$className} extends TestCase";
        $lines[] = '{';
        $lines[] = '    private string $baseUrl;';
        $lines[] = '    private array  $headers;';
        $lines[] = '';
        $lines[] = '    protected function setUp(): void';
        $lines[] = '    {';
        $lines[] = '        parent::setUp();';
        $lines[] = "        \$this->baseUrl = rtrim('" . $baseUrl . "', '/');";
        $lines[] = "        \$this->headers = [{$headerPhp}];";
        $lines[] = '    }';
        $lines[] = '';

        foreach ($endpoints as $endpoint) {
            try {
                $payload = $generator->generate($endpoint, $onlyRequired);
            } catch (Throwable $e) {
                $lines[] = "    // SKIPPED {$endpoint->label()} — {$e->getMessage()}";
                continue;
            }

            $methodName     = 'test' . Str::studly(str_replace(['/', '{', '}', '-'], '_', $endpoint->path)) . $endpoint->method;
            $resolvedPath   = $this->buildPath($endpoint, $payload['parameters']);
            $queryParams    = $this->extractQueryParams($endpoint, $payload['parameters']);
            $requestBody    = $payload['request'];
            $responseSchema = $endpoint->primaryResponseSchema();
            $successCodes   = $this->successCodes($endpoint);

            $lines[] = "    /** @test */";
            $lines[] = "    public function {$methodName}(): void";
            $lines[] = '    {';
            $lines[] = "        \$path = \$this->baseUrl . '" . $resolvedPath . "';";

            if ($queryParams) {
                $lines[] = '        $path .= \'?\' . http_build_query(' . $this->arrayToPhp($queryParams, 12) . ');';
            }

            $lines[] = '';

            if ($requestBody) {
                $bodyPhp = $this->arrayToPhp($requestBody, 12);
                $lines[] = "        \$response = Http::withHeaders(\$this->headers)->" . strtolower($endpoint->method) . "(\$path, {$bodyPhp});";
            } else {
                $lines[] = "        \$response = Http::withHeaders(\$this->headers)->" . strtolower($endpoint->method) . "(\$path);";
            }

            $lines[] = '';
            $lines[] = '        $this->assertTrue($response->successful(), "Expected 2xx, got " . $response->status());';

            if ($successCodes) {
                $codesPhp = '[' . implode(', ', $successCodes) . ']';
                $lines[]  = "        \$this->assertContains(\$response->status(), {$codesPhp});";
            }

            if ($responseSchema && isset($responseSchema['properties'])) {
                $requiredKeys = $responseSchema['required'] ?? array_keys($responseSchema['properties']);
                foreach (array_slice($requiredKeys, 0, 5) as $key) {
                    $lines[] = "        \$this->assertArrayHasKey('{$key}', \$response->json());";
                }
            }

            $lines[] = '    }';
            $lines[] = '';
        }

        $lines[] = '}';

        return implode("\n", $lines);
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
            if ($pathFilter && ! str_contains($ep->path, $pathFilter)) return false;
            if ($methodFilter && $ep->method !== $methodFilter) return false;
            if ($tagFilter && ! in_array($tagFilter, $ep->tags, true)) return false;
            return true;
        });
    }

    /** @param Endpoint[] $endpoints */
    private function groupByTag(array $endpoints, string $apiKey): array
    {
        $groups = [];
        foreach ($endpoints as $endpoint) {
            $tag = $endpoint->tags[0] ?? $apiKey;
            $groups[$tag][] = $endpoint;
        }
        return $groups;
    }

    private function testName(Endpoint $endpoint): string
    {
        if ($endpoint->operationId) {
            return Str::headline($endpoint->operationId);
        }
        return strtoupper($endpoint->method) . ' ' . $endpoint->path;
    }

    private function buildPath(Endpoint $endpoint, array $parameters): string
    {
        $path = $endpoint->path;
        foreach ($endpoint->parameters as $param) {
            if (($param['in'] ?? '') === 'path') {
                $name  = $param['name'];
                $value = $parameters[$name] ?? '1';
                $path  = str_replace('{' . $name . '}', $value, $path);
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

    private function successCodes(Endpoint $endpoint): array
    {
        return array_filter(
            array_keys($endpoint->responses),
            fn ($code) => str_starts_with((string) $code, '2'),
        );
    }

    private function extractBaseUrl(array $spec): string
    {
        return $spec['servers'][0]['url'] ?? 'https://api.example.com';
    }

    private function arrayToPhp(mixed $value, int $indent = 0): string
    {
        $pad = str_repeat(' ', $indent);
        $json = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        // Convert JSON to PHP array syntax (naively — good enough for scalars)
        $php = $json;
        $php = preg_replace('/^\{/', '[', $php);
        $php = preg_replace('/\}$/', ']', $php);
        $php = preg_replace('/^\[/', '[', $php);
        $php = preg_replace('/\]$/', ']', $php);
        $php = preg_replace('/"([^"]+)"\s*:/', "'$1' =>", $php);
        $php = preg_replace('/"(.*?)"/', "'$1'", $php);

        return $php;
    }

    private function headersToPhp(array $headers, int $indent = 0): string
    {
        if (empty($headers)) return '';
        $pad   = str_repeat(' ', $indent);
        $inner = array_map(
            fn ($k, $v) => "'{$k}' => '{$v}'",
            array_keys($headers),
            $headers,
        );
        return "\n{$pad}" . implode(",\n{$pad}", $inner) . "\n" . str_repeat(' ', $indent - 4);
    }
}
