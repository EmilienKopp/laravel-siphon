<?php

declare(strict_types=1);

namespace Tests;

use Orchestra\Testbench\TestCase as OrchestraTestCase;
use Splitstack\Siphon\SiphonServiceProvider;

abstract class TestCase extends OrchestraTestCase
{
    protected function getPackageProviders($app): array
    {
        return [SiphonServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('siphon.apis.petstore', [
            'source'        => __DIR__ . '/Fixtures/petstore.json',
            'version'       => null,
            'headers'       => [],
            'http_base_url' => 'https://petstore.test',
        ]);
    }
}
