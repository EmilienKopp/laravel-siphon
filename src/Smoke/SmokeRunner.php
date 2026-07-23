<?php

declare(strict_types=1);

namespace Splitstack\Siphon\Smoke;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Splitstack\Siphon\Contracts\EndpointDefinition;
use Splitstack\Siphon\Contracts\SpecDefinition;
use Throwable;

/**
 * Executes a smoke test for one endpoint:
 *   1. Builds the HTTP request from the definition + optional overrides
 *   2. Hits the real API
 *   3. Runs Laravel Validator against the response body
 *   4. Returns a SmokeResult
 */
class SmokeRunner
{
    /**
     * HTTP methods considered safe (non-mutating) for smoke testing.
     *
     * Smoke tests run ONLY these methods by default. Mutating methods
     * (POST, PUT, PATCH, DELETE) require --allow-writes to be set explicitly,
     * because sending fake data to a live API you don't control can cause
     * real side-effects: created records, sent emails, charged cards.
     */
    public const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function __construct(
        private readonly string $baseUrl,
        private readonly array  $headers = [],
        private readonly int    $timeout = 10,
    ) {}

    public function run(
        EndpointDefinition $def,
        array              $pathParams   = [],
        array              $queryParams  = [],
        array              $requestBody  = [],
    ): SmokeResult {
        if (! $def->hasResponseRules()) {
            return SmokeResult::skipped($def, 'No response rules defined for this endpoint.');
        }

        // ── Build URL ────────────────────────────────────────────────────────
        $path = $def->path;
        foreach ($pathParams as $name => $value) {
            $path = str_replace('{' . $name . '}', urlencode((string) $value), $path);
        }

        // Replace any remaining {placeholders} with '1' as a safe default
        $path = preg_replace('/\{[^}]+\}/', '1', $path);
        $url  = rtrim($this->baseUrl, '/') . $path;

        if (! empty($queryParams)) {
            $url .= '?' . http_build_query($queryParams);
        }

        // ── Send request ─────────────────────────────────────────────────────
        try {
            $client   = Http::withHeaders($this->headers)->timeout($this->timeout);
            $method   = strtolower($def->method);
            $response = empty($requestBody)
                ? $client->{$method}($url)
                : $client->{$method}($url, $requestBody);
        } catch (Throwable $e) {
            return SmokeResult::failed($def, $url, 0, [], ["HTTP request failed: {$e->getMessage()}"]);
        }

        $status = $response->status();

        // ── Validate HTTP status ─────────────────────────────────────────────
        if (! $response->successful()) {
            return SmokeResult::failed(
                $def, $url, $status, [],
                ["Non-2xx response: HTTP {$status}"],
            );
        }

        // ── Parse body ───────────────────────────────────────────────────────
        $body = $response->json();

        if ($body === null) {
            // Status was 2xx but body was empty/non-JSON — only fail if rules exist
            if ($def->hasResponseRules()) {
                return SmokeResult::failed($def, $url, $status, [], [
                    'Response body was empty or not JSON, but rules are defined.',
                ]);
            }

            return SmokeResult::passed($def, $url, $status, []);
        }

        // Wrap scalar/array responses in a keyed envelope so dot-notation works
        // e.g. a top-level array becomes ['_root' => [...]]
        $validatable = is_array($body) && ! array_is_list($body)
            ? $body
            : ['_root' => $body];

        // ── Run Laravel validator ─────────────────────────────────────────────
        $validator = Validator::make($validatable, $def->rules, $def->messages);

        if ($validator->fails()) {
            $errors = $validator->errors()->all();
            return SmokeResult::failed($def, $url, $status, $body, $errors);
        }

        return SmokeResult::passed($def, $url, $status, $body);
    }
}
