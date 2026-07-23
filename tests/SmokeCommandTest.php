<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Splitstack\Siphon\Smoke\SmokeRunner;

beforeEach(function () {
    Http::preventStrayRequests();
});

it('defines the correct set of safe HTTP methods', function () {
    expect(SmokeRunner::SAFE_METHODS)->toBe(['GET', 'HEAD', 'OPTIONS']);
});

it('skips mutating endpoints by default', function () {
    Http::fake([
        'https://petstore.test/*' => Http::response(['id' => 1, 'name' => 'Fido'], 200),
    ]);

    // The header line is output without format tags so it's reliable to assert on.
    // Individual SKIP lines use <fg=gray> tags that may be stripped differently per env.
    $this->artisan('siphon:smoke', ['--api' => 'petstore'])
        ->expectsOutputToContain('Non-read endpoints will be skipped')
        ->expectsOutputToContain('SKIP')
        ->assertSuccessful();
});

it('does not skip mutating endpoints when allow-writes is set', function () {
    Http::fake([
        'https://petstore.test/*' => Http::response(['id' => 1, 'name' => 'Fido'], 200),
    ]);

    $this->artisan('siphon:smoke', ['--api' => 'petstore', '--allow-writes' => true])
        ->expectsOutputToContain('--allow-writes is active')
        ->doesntExpectOutputToContain('mutating method, skipped')
        ->assertSuccessful();
});

it('reports PASS when a GET response is 2xx', function () {
    Http::fake([
        'https://petstore.test/*' => Http::response(['id' => 1, 'name' => 'Fido', 'status' => 'available'], 200),
    ]);

    $this->artisan('siphon:smoke', ['--api' => 'petstore', '--method' => 'GET'])
        ->expectsOutputToContain('PASS')
        ->assertSuccessful();
});

it('reports FAIL when a GET response is non-2xx', function () {
    Http::fake([
        'https://petstore.test/*' => Http::response([], 500),
    ]);

    $this->artisan('siphon:smoke', ['--api' => 'petstore', '--method' => 'GET'])
        ->expectsOutputToContain('FAIL')
        ->expectsOutputToContain('Non-2xx response')
        ->assertFailed();
});

it('reports FAIL when required response keys are absent', function () {
    // GET /pet/{petId} has required: [id, name] in its 200 response schema.
    // Return a body that omits both fields — the command should report FAIL.
    Http::fake([
        'https://petstore.test/*' => Http::response(['status' => 'available'], 200),
    ]);

    $this->artisan('siphon:smoke', [
        '--api'    => 'petstore',
        '--method' => 'GET',
        '--path'   => '/{petId}',
    ])
        ->expectsOutputToContain('FAIL')
        ->expectsOutputToContain('missing required key')
        ->assertFailed();
});
