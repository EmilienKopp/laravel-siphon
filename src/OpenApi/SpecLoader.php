<?php

declare(strict_types=1);

namespace Splitstack\Siphon\OpenApi;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Arr;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Loads an OpenAPI 3.x spec from a URL or local file.
 *
 * Returns the raw decoded array — no $ref resolution at this stage.
 */
class SpecLoader
{
    public function __construct(
        private readonly HttpFactory $http,
    ) {}

    /**
     * @param  array{source: string, version: string|null, headers: array<string,string>}  $apiConfig
     * @return array<string, mixed>
     */
    public function load(array $apiConfig): array
    {
        $source  = $apiConfig['source'];
        $headers = $apiConfig['headers'] ?? [];

        $raw = str_starts_with($source, 'http')
            ? $this->fetchRemote($source, $headers)
            : $this->readLocal($source);

        $spec = $this->decode($source, $raw);

        $this->assertOpenApi3($spec, $source);
        $this->assertVersion($spec, $apiConfig['version'] ?? null);

        return $spec;
    }

    // -------------------------------------------------------------------------

    private function fetchRemote(string $url, array $headers): string
    {
        $response = $this->http->withHeaders($headers)->get($url);

        if ($response->failed()) {
            throw new RuntimeException(
                "Siphon: failed to fetch spec from [{$url}] — HTTP {$response->status()}"
            );
        }

        return $response->body();
    }

    private function readLocal(string $path): string
    {
        if (! file_exists($path)) {
            throw new RuntimeException("Siphon: spec file not found at [{$path}]");
        }

        return file_get_contents($path);
    }

    private function decode(string $source, string $raw): array
    {
        $ext = strtolower(pathinfo(parse_url($source, PHP_URL_PATH) ?? $source, PATHINFO_EXTENSION));

        if (in_array($ext, ['yaml', 'yml'], true)) {
            return Yaml::parse($raw);
        }

        // Default: JSON (also handles .json URLs without extensions)
        $decoded = json_decode($raw, associative: true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            // Try YAML as last resort (some APIs serve YAML without extension)
            try {
                return Yaml::parse($raw);
            } catch (\Throwable) {
                throw new RuntimeException('Siphon: could not decode spec as JSON or YAML.');
            }
        }

        return $decoded;
    }

    private function assertOpenApi3(array $spec, string $source): void
    {
        $version = Arr::get($spec, 'openapi', '');

        if (! str_starts_with((string) $version, '3')) {
            throw new RuntimeException(
                "Siphon: [{$source}] is not an OpenAPI 3.x spec (got openapi: \"{$version}\")."
            );
        }
    }

    private function assertVersion(array $spec, ?string $requiredVersion): void
    {
        if ($requiredVersion === null) {
            return;
        }

        $infoVersion = (string) Arr::get($spec, 'info.version', '');

        if (! str_starts_with($infoVersion, $requiredVersion)) {
            throw new RuntimeException(
                "Siphon: spec version \"{$infoVersion}\" does not match required \"{$requiredVersion}\"."
            );
        }
    }
}
