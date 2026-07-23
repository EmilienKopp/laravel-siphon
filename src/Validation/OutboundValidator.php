<?php

declare(strict_types=1);

namespace Splitstack\Siphon\Validation;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Splitstack\Siphon\Attributes\ValidateSpec;
use Splitstack\Siphon\Contracts\SpecDefinition;
use Throwable;

/**
 * Validates outbound API responses (data coming back from a 3rd-party API)
 * against a Siphon definition file's 'rules' key.
 *
 * Intended for use in service classes or HTTP client wrappers.
 *
 * Two usage patterns:
 *
 * 1. Programmatic (explicit):
 *
 *    $validator = app(OutboundValidator::class);
 *    $validator->validate(
 *        data:           $response->json(),
 *        definitionPath: base_path('siphon/payments.php'),
 *        method:         'GET',
 *        path:           '/orders',
 *    );
 *
 * 2. Attribute-driven (via a proxy/decorator around your HTTP client):
 *
 *    #[ValidateSpec(base_path('siphon/payments.php'), 'GET /orders')]
 *    public function fetchOrders(): array
 *    {
 *        return Http::get('...')->json();
 *        // OutboundValidationMiddleware (see below) intercepts the return value
 *    }
 *
 * Failures either throw SpecValidationException (throwOnFailure: true, default)
 * or log a warning and continue (throwOnFailure: false).
 */
class OutboundValidator
{
    /**
     * @param  array<string,mixed>  $data         The response body to validate
     * @param  string               $definitionPath
     * @param  string               $method        HTTP method
     * @param  string               $path          Concrete URL path
     * @param  bool                 $throwOnFailure
     * @throws SpecValidationException
     */
    public function validate(
        array  $data,
        string $definitionPath,
        string $method,
        string $path,
        bool   $throwOnFailure = true,
    ): void {
        try {
            $definition = SpecDefinition::loadFromFile($definitionPath);
        } catch (Throwable $e) {
            Log::warning('Siphon OutboundValidator: could not load definition', [
                'path'  => $definitionPath,
                'error' => $e->getMessage(),
            ]);
            return;
        }

        $def = $definition->matchEndpoint($method, $path);

        if ($def === null || ! $def->hasResponseRules()) {
            return; // Nothing to validate against
        }

        // Wrap list responses so dot-notation works
        $validatable = is_array($data) && ! array_is_list($data)
            ? $data
            : ['_root' => $data];

        $validator = Validator::make($validatable, $def->rules, $def->messages);

        if ($validator->fails()) {
            $errors = $validator->errors()->all();

            Log::warning('Siphon OutboundValidator: response validation failed', [
                'endpoint' => strtoupper($method) . ' ' . $path,
                'errors'   => $errors,
            ]);

            if ($throwOnFailure) {
                throw new SpecValidationException(
                    endpoint: strtoupper($method) . ' ' . $path,
                    errors:   $errors,
                );
            }
        }
    }

    /**
     * Convenience: resolve attribute from a reflected method and validate.
     * Used by the AOP-style interceptor if you wire one up.
     */
    public function validateFromAttribute(ValidateSpec $attr, mixed $returnValue, string $method, string $path): void
    {
        if (! is_array($returnValue)) {
            return;
        }

        $this->validate(
            data:           $returnValue,
            definitionPath: $attr->definitionPath,
            method:         $method,
            path:           $attr->endpoint ? explode(' ', $attr->endpoint, 2)[1] : $path,
            throwOnFailure: $attr->throwOnFailure,
        );
    }
}
