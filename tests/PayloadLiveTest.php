<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;

// Live payload tests — load the real Petstore spec and generate fake payloads.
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

it('generates and displays fake payloads for all Petstore POST endpoints', function () {
    $exitCode = Artisan::call('siphon:payloads', [
        '--api'    => 'petstore',
        '--method' => 'POST',
    ]);

    echo "\n" . Artisan::output();

    expect($exitCode)->toBe(0);
})->group('smoke');

it('generates payloads for a specific operation and returns valid JSON structure', function () {
    $tmp = tempnam(sys_get_temp_dir(), 'siphon_');

    $exitCode = Artisan::call('siphon:payloads', [
        '--api'       => 'petstore',
        '--operation' => 'addPet',
        '--format'    => 'json',
        '--output'    => $tmp,
    ]);

    $raw     = file_get_contents($tmp);
    $decoded = json_decode($raw, true);
    unlink($tmp);

    echo "\n" . json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

    expect($exitCode)->toBe(0);
    expect($decoded)->toHaveKey('addPet');

    $entry = $decoded['addPet'];
    expect($entry['endpoint']['method'])->toBe('POST');
    expect($entry['endpoint']['path'])->toBe('/pet');

    $payload = $entry['payload'];
    expect($payload)->toHaveKeys(['request', 'response', 'parameters']);
    expect($payload['request'])->toBeArray()->toHaveKey('name');
    expect($payload['request']['name'])->toBeString()->not->toBeEmpty();
})->group('smoke');

it('generates only required fields when --only-required is set', function () {
    $tmp = tempnam(sys_get_temp_dir(), 'siphon_');

    Artisan::call('siphon:payloads', [
        '--api'          => 'petstore',
        '--operation'    => 'addPet',
        '--only-required' => true,
        '--format'       => 'json',
        '--output'       => $tmp,
    ]);

    $decoded = json_decode(file_get_contents($tmp), true);
    unlink($tmp);

    echo "\n" . json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

    // POST /pet: required=[name], optional=[status] — status must be absent
    $request = $decoded['addPet']['payload']['request'];
    expect($request)->toHaveKey('name')->not->toHaveKey('status');
})->group('smoke');
