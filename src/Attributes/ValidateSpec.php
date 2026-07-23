<?php

declare(strict_types=1);

namespace Splitstack\Siphon\Attributes;

use Attribute;

/**
 * Declares that a controller method or FormRequest should have its
 * input/output validated against a Siphon definition file.
 *
 * Behaviour depends on context:
 *
 *  INBOUND (on a controller method or FormRequest):
 *    The 'request' rules from the matching endpoint definition are MERGED
 *    with any existing FormRequest rules. Spec rules win on conflict.
 *
 *  OUTBOUND (on a service method or HTTP client wrapper):
 *    The 'rules' (response rules) from the matching endpoint definition are
 *    run against whatever data is returned/received. Validation failures
 *    throw a SpecValidationException or are handled by the registered handler.
 *
 * Usage:
 *
 *   // On a controller method — validates the inbound request body
 *   #[ValidateSpec('/path/to/siphon/payments.php', 'POST /orders')]
 *   public function store(StoreOrderRequest $request): JsonResponse { ... }
 *
 *   // On a FormRequest class — merges spec rules with rules() return value
 *   #[ValidateSpec('/path/to/siphon/payments.php', 'POST /orders')]
 *   class StoreOrderRequest extends FormRequest { ... }
 *
 *   // On a service/client method — validates the outbound response
 *   #[ValidateSpec('/path/to/siphon/payments.php', 'GET /orders')]
 *   public function fetchOrders(): array { ... }
 *
 * The $endpoint argument matches the "METHOD /path" key in the definition
 * file. Supports {placeholder} paths:
 *   'GET /orders/{id}' will match a definition key of 'GET /orders/{id}'.
 *
 * If $endpoint is omitted, the attribute will attempt to infer the endpoint
 * from the current route (method + URI), which works for controller methods
 * but not for service methods.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::TARGET_FUNCTION)]
final class ValidateSpec
{
    public function __construct(
        /** Absolute path to the definition file */
        public readonly string  $definitionPath,

        /**
         * "METHOD /path" key, e.g. 'GET /orders' or 'POST /orders/{id}'.
         * When null, inferred from the current route (controller context only).
         */
        public readonly ?string $endpoint = null,

        /**
         * For outbound validation: throw on failure vs log-and-continue.
         * Ignored for inbound (inbound always blocks via validation pipeline).
         */
        public readonly bool    $throwOnFailure = true,
    ) {}
}
