<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;

// Live smoke tests — these hit the REAL Petstore API with no Http::fake().
// Run with:  vendor/bin/pest --group=smoke
// Keep out of normal CI by not passing --group=smoke in your pipeline.

beforeEach(function () {
    $this->app['config']->set('siphon.apis.petstore', [
        'source'        => 'https://petstore3.swagger.io/api/v3/openapi.json',
        'version'       => null,
        'headers'       => [],
        'http_base_url' => 'https://petstore3.swagger.io/api/v3',
    ]);
});

function smokeRun(array $args): array
{
    $exitCode = Artisan::call('siphon:smoke', $args);
    $output   = Artisan::output();

    echo "\n" . $output;

    return [$exitCode, $output];
}

it('loads the real Petstore spec and reports a result for GET /store/inventory', function () {
    [$exitCode, $output] = smokeRun([
        '--api'    => 'petstore',
        '--method' => 'GET',
        '--path'   => '/store/inventory',
    ]);

    expect($output)
        ->toContain('Smoke-testing 1 endpoint')
        ->toContain('/store/inventory')
        ->toContain('Results:');
})->group('smoke');

it('loads the real Petstore spec and reports results for all GET endpoints', function () {
    [$exitCode, $output] = smokeRun([
        '--api'    => 'petstore',
        '--method' => 'GET',
    ]);

    expect($output)
        ->toContain('Smoke-testing')
        ->toContain('Results:');
})->group('smoke');

it('reports FAIL and the HTTP status when an endpoint returns non-2xx', function () {
    // GET /pet/{petId} uses a faker-generated ID that almost certainly does not exist → 404.
    [$exitCode, $output] = smokeRun([
        '--api'    => 'petstore',
        '--method' => 'GET',
        '--path'   => '/pet/{petId}',
    ]);

    expect($output)
        ->toContain('FAIL')
        ->toContain('Non-2xx response')
        ->toContain('Results:');

    expect($exitCode)->toBe(1);
})->group('smoke');

it('stops immediately on the first failure when --bail is set', function () {
    [$exitCode, $output] = smokeRun([
        '--api'    => 'petstore',
        '--method' => 'GET',
        '--path'   => '/pet/{petId}',
        '--bail'   => true,
    ]);

    expect($output)
        ->toContain('FAIL')
        ->toContain('Bailing on first failure');
})->group('smoke');

it('skips non-GET methods and reports the skipped count in results', function () {
    [$exitCode, $output] = smokeRun([
        '--api'  => 'petstore',
        '--path' => '/pet',
    ]);

    expect($output)
        ->toContain('Non-read endpoints will be skipped')
        ->toContain('SKIP')
        ->toContain('Results:');
})->group('smoke');
