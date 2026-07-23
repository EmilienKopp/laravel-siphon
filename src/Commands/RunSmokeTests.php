<?php

declare(strict_types=1);

namespace Splitstack\Siphon\Commands;

use Illuminate\Console\Command;
use Splitstack\Siphon\Contracts\SpecDefinition;
use Splitstack\Siphon\Smoke\SmokeResult;
use Splitstack\Siphon\Smoke\SmokeRunner;
use Throwable;

/**
 * Runs smoke tests against a real API using a Siphon definition file.
 *
 * Only GET, HEAD, and OPTIONS endpoints are tested by default.
 * Pass --allow-writes to also run POST, PUT, PATCH, and DELETE — only do
 * this against APIs you own or have explicit permission to test against.
 *
 * Typical usage via scheduler:
 *   Schedule::command('siphon:smoke-test --definition=siphon/payments.php')
 *            ->hourly()
 *            ->emailOutputOnFailure('ops@example.com');
 *
 * Usage:
 *   php artisan siphon:smoke-test --definition=siphon/payments.php
 *   php artisan siphon:smoke-test --definition=siphon/payments.php --base-url=https://staging.api.com
 *   php artisan siphon:smoke-test --definition=siphon/payments.php --path=/orders --method=GET
 *   php artisan siphon:smoke-test --definition=siphon/payments.php --bail
 *   php artisan siphon:smoke-test --definition=siphon/payments.php --allow-writes   # ⚠ mutating
 */
class RunSmokeTests extends Command
{
    protected $signature = 'siphon:smoke-test
        {--definition=    : Path to a Siphon definition file (required)}
        {--base-url=      : Override the base URL from config}
        {--api=           : Named API entry from config to pull base-url and headers from}
        {--path=          : Filter to a specific path (substring match)}
        {--method=        : Filter to a specific HTTP method}
        {--bail           : Stop on first failure}
        {--timeout=10     : HTTP timeout per request in seconds}
        {--verbose-body   : Print response body on failure}
        {--allow-writes   : Also run POST, PUT, PATCH, DELETE — only use against APIs you own}';

    protected $description = 'Run smoke tests against a real API using a Siphon definition file.';

    public function handle(): int
    {
        // ── Load definition ──────────────────────────────────────────────────
        $definitionPath = $this->option('definition');

        if (! $definitionPath) {
            $this->error('--definition is required. Pass the path to a .php or .json definition file.');
            return self::FAILURE;
        }

        try {
            $definition = SpecDefinition::loadFromFile($definitionPath);
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        // ── Resolve base URL + headers ────────────────────────────────────────
        [$baseUrl, $headers] = $this->resolveConnection($definition);

        if (! $baseUrl) {
            $this->error('No base URL. Use --base-url=<url> or --api=<name> to provide one.');
            return self::FAILURE;
        }

        $allowWrites = (bool) $this->option('allow-writes');

        if ($allowWrites) {
            $this->printWritesDisclaimer();
        }

        // ── Filter endpoints ─────────────────────────────────────────────────
        $endpoints = $this->filterEndpoints($definition->endpoints);

        if (empty($endpoints)) {
            $this->warn('No endpoints matched the given filters.');
            return self::SUCCESS;
        }

        $timeout = (int) $this->option('timeout');
        $bail    = (bool) $this->option('bail');
        $runner  = new SmokeRunner($baseUrl, $headers, $timeout);

        $this->line(sprintf(
            'Smoke-testing <fg=cyan>%d</> endpoint(s) against <fg=yellow>%s</>',
            count($endpoints),
            $baseUrl,
        ));

        if (! $allowWrites) {
            $this->line('<fg=gray>Non-read endpoints will be skipped. Pass --allow-writes to include them.</>');
        }

        $this->newLine();

        // ── Run ───────────────────────────────────────────────────────────────
        $passed  = 0;
        $failed  = 0;
        $skipped = 0;

        foreach ($endpoints as $key => $def) {
            if (! $allowWrites && ! in_array($def->method, SmokeRunner::SAFE_METHODS, true)) {
                $this->line(
                    "  <fg=yellow>SKIP</>  {$key}"
                    . '  <fg=gray>— mutating method, skipped (pass --allow-writes to run)</>'
                );
                $skipped++;
                continue;
            }

            try {
                $result = $runner->run($def);
            } catch (Throwable $e) {
                $this->line("  <fg=red>FAIL</>  {$key}");
                $this->line("         <fg=red>↳ Exception: {$e->getMessage()}</>");
                $failed++;

                if ($bail) break;
                continue;
            }

            if ($result->hasPassed()) {
                $this->line(
                    "  <fg=green>PASS</>  {$key}"
                    . "  <fg=gray>[HTTP {$result->httpStatus}]</>"
                );
                $passed++;

            } elseif ($result->hasSkipped()) {
                $this->line("  <fg=yellow>SKIP</>  {$key}  — {$result->errors[0]}");
                $skipped++;

            } elseif ($result->hasFailed()) {
                $this->line(
                    "  <fg=red>FAIL</>  {$key}"
                    . ($result->httpStatus ? "  <fg=gray>[HTTP {$result->httpStatus}]</>" : '')
                );

                foreach ($result->errors as $error) {
                    $this->line("         <fg=red>↳ {$error}</>");
                }

                if ($this->option('verbose-body') && ! empty($result->responseBody)) {
                    $this->line('         <fg=gray>Response body:</>');
                    $this->line('         ' . json_encode($result->responseBody, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
                }

                $failed++;

                if ($bail) {
                    $this->newLine();
                    $this->error('Bailing on first failure (--bail).');
                    break;
                }
            }
        }

        // ── Summary ───────────────────────────────────────────────────────────
        $this->newLine();
        $this->line(sprintf(
            'Results: <fg=green>%d passed</> / <fg=red>%d failed</> / <fg=yellow>%d skipped</>',
            $passed,
            $failed,
            $skipped,
        ));

        if (! empty($definition->meta['generated_at'])) {
            $this->line('<fg=gray>Definition captured: ' . $definition->meta['generated_at'] . '</>');
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    // =========================================================================

    private function resolveConnection(SpecDefinition $definition): array
    {
        if ($this->option('base-url')) {
            return [$this->option('base-url'), []];
        }

        if ($apiKey = $this->option('api')) {
            $apiConfig = config("siphon.apis.{$apiKey}");

            if ($apiConfig) {
                return [
                    $apiConfig['http_base_url'] ?? null,
                    $apiConfig['headers']        ?? [],
                ];
            }
        }

        if (! empty($definition->meta['http_base_url'])) {
            return [$definition->meta['http_base_url'], []];
        }

        return [null, []];
    }

    private function filterEndpoints(array $endpoints): array
    {
        $pathFilter   = $this->option('path');
        $methodFilter = $this->option('method') ? strtoupper($this->option('method')) : null;

        return array_filter($endpoints, function ($def) use ($pathFilter, $methodFilter) {
            if ($pathFilter   && ! str_contains($def->path, $pathFilter)) return false;
            if ($methodFilter && $def->method !== $methodFilter)          return false;
            return true;
        });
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
