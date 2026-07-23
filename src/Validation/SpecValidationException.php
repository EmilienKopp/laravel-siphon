<?php

declare(strict_types=1);

namespace Splitstack\Siphon\Validation;

use RuntimeException;

class SpecValidationException extends RuntimeException
{
    public function __construct(
        public readonly string $endpoint,
        public readonly array  $errors,
    ) {
        $summary = implode('; ', array_slice($errors, 0, 3));
        $more    = count($errors) > 3 ? ' (and ' . (count($errors) - 3) . ' more)' : '';

        parent::__construct(
            "Siphon: response from [{$endpoint}] failed validation — {$summary}{$more}"
        );
    }
}
