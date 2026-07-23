<?php

declare(strict_types=1);

namespace Splitstack\SpecForge;

use Illuminate\Support\ServiceProvider;
use Splitstack\SpecForge\Commands\GeneratePayloads;
use Splitstack\SpecForge\Commands\GenerateTests;
use Splitstack\SpecForge\Commands\SmokeTest;
use Splitstack\SpecForge\OpenApi\SpecLoader;

class SpecForgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../config/specforge.php',
            'specforge',
        );

        $this->app->singleton(SpecLoader::class, function ($app) {
            return new SpecLoader($app->make('Illuminate\Http\Client\Factory'));
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/specforge.php' => config_path('specforge.php'),
            ], 'specforge-config');

            $this->commands([
                GeneratePayloads::class,
                GenerateTests::class,
                SmokeTest::class,
            ]);
        }
    }
}
