<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Named API Dependencies
    |--------------------------------------------------------------------------
    | Each key becomes the --api= handle used in artisan commands.
    |
    | 'source' can be:
    |   - a remote URL:  'https://api.example.com/openapi.json'
    |   - a local path:  base_path('specs/payments.yaml')
    |
    | 'version' is matched against the OpenAPI info.version string using
    | an exact or semver-prefix match (e.g. '3' matches '3.1.0').
    |
    | 'headers' are sent when fetching remote specs (auth tokens, etc).
    |
    | 'http_base_url' is the actual base for smoke-test HTTP calls.
    | Falls back to the spec's 'servers[0].url' when omitted.
    */

    'apis' => [

        'payments' => [
            'source'        => env('SIPHON_PAYMENTS_SPEC', 'https://api.payments.example.com/openapi.json'),
            'version'       => env('SIPHON_PAYMENTS_VERSION', null), // null = latest
            'headers'       => [
                'Authorization' => 'Bearer ' . env('SIPHON_PAYMENTS_TOKEN', ''),
            ],
            'http_base_url' => env('SIPHON_PAYMENTS_BASE_URL', null),
        ],

        'shipping' => [
            'source'        => base_path('specs/shipping.yaml'),
            'version'       => '2',
            'headers'       => [],
            'http_base_url' => env('SIPHON_SHIPPING_BASE_URL', 'https://api.shipping.example.com'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Faker Resolution
    |--------------------------------------------------------------------------
    | max_depth   – maximum $ref recursion depth before a placeholder is emitted
    | locale      – Faker locale passed to Factory::create()
    */

    'max_depth' => env('SIPHON_MAX_DEPTH', 8),

    'locale' => env('SIPHON_FAKER_LOCALE', 'en_US'),

    /*
    |--------------------------------------------------------------------------
    | Generated Test Output
    |--------------------------------------------------------------------------
    | Where 'siphon:generate-tests' writes its Pest / PHPUnit files.
    */

    'test_output_path' => env('SIPHON_TEST_PATH', base_path('tests/Siphon')),

    'test_framework' => env('SIPHON_TEST_FRAMEWORK', 'pest'), // 'pest' | 'phpunit'

    /*
    |--------------------------------------------------------------------------
    | Validator Extension
    |--------------------------------------------------------------------------
    | When enabled, the package replaces Laravel's validator factory so that
    | controllers and FormRequests carrying #[ValidateSpec] automatically have
    | spec rules merged in. Opt-in to avoid unexpected behaviour in projects
    | that do not use the attribute.
    */

    'enable_validator_extension' => env('SIPHON_VALIDATOR_EXTENSION', false),

];
