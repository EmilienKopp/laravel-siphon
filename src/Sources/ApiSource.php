<?php

declare(strict_types=1);

namespace Splitstack\Siphon\Sources;

use RuntimeException;

/**
 * Wraps a named API entry from config/siphon.php.
 *
 * Provides a typed access point for spec source, headers, base URL, and
 * version — decoupling commands from config key details.
 */
class ApiSource
{
    public function __construct(
        private readonly string $apiKey,
        private readonly array  $config,
    ) {}

    public static function fromConfig(string $apiKey): self
    {
        $config = config("siphon.apis.{$apiKey}");

        if ($config === null) {
            throw new RuntimeException("Siphon: no API config found for [{$apiKey}].");
        }

        return new self($apiKey, $config);
    }

    public function apiKey(): string { return $this->apiKey; }

    public function source(): string { return $this->config['source']; }

    public function headers(): array { return $this->config['headers'] ?? []; }

    public function httpBaseUrl(): ?string { return $this->config['http_base_url'] ?? null; }

    public function version(): ?string { return $this->config['version'] ?? null; }

    public function toArray(): array { return $this->config; }
}
