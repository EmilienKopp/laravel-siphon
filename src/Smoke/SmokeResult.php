<?php

declare(strict_types=1);

namespace Splitstack\Siphon\Smoke;

use Splitstack\Siphon\Contracts\EndpointDefinition;

final class SmokeResult
{
    public const STATUS_PASSED  = 'passed';
    public const STATUS_FAILED  = 'failed';
    public const STATUS_SKIPPED = 'skipped';

    private function __construct(
        public readonly string             $status,
        public readonly EndpointDefinition $endpoint,
        public readonly string             $url,
        public readonly int                $httpStatus,
        public readonly array              $responseBody,
        public readonly array              $errors,
    ) {}

    public static function passed(EndpointDefinition $def, string $url, int $status, array $body): self
    {
        return new self(self::STATUS_PASSED, $def, $url, $status, $body, []);
    }

    public static function failed(EndpointDefinition $def, string $url, int $status, array $body, array $errors): self
    {
        return new self(self::STATUS_FAILED, $def, $url, $status, $body, $errors);
    }

    public static function skipped(EndpointDefinition $def, string $reason): self
    {
        return new self(self::STATUS_SKIPPED, $def, '', 0, [], [$reason]);
    }

    public function hasPassed(): bool  { return $this->status === self::STATUS_PASSED;  }
    public function hasFailed(): bool  { return $this->status === self::STATUS_FAILED;  }
    public function hasSkipped(): bool { return $this->status === self::STATUS_SKIPPED; }

    public function label(): string
    {
        return $this->endpoint->method . ' ' . $this->endpoint->path;
    }
}
