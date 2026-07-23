<?php

declare(strict_types=1);

namespace Splitstack\Siphon;

use Illuminate\Support\ServiceProvider;
use Splitstack\Siphon\Commands\ConvertSpec;
use Splitstack\Siphon\Commands\DatabaseSiphon;
use Splitstack\Siphon\Commands\GeneratePayloads;
use Splitstack\Siphon\Commands\GenerateTests;
use Splitstack\Siphon\Commands\RunSmokeTests;
use Splitstack\Siphon\Commands\SmokeTest;
use Splitstack\Siphon\OpenApi\SpecLoader;
use Splitstack\Siphon\Validation\OutboundValidator;
use Splitstack\Siphon\Validation\SpecValidatorFactory;

class SiphonServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/siphon.php', 'siphon');

        $this->app->singleton(SpecLoader::class, function ($app) {
            return new SpecLoader($app->make('Illuminate\Http\Client\Factory'));
        });

        $this->app->singleton(OutboundValidator::class);

        // Replace the Laravel validator factory only when the feature is enabled.
        // This is opt-in to avoid surprising behaviour in projects that don't
        // use the #[ValidateSpec] attribute.
        if (config('siphon.enable_validator_extension', false)) {
            $this->app->extend('validator', function ($factory, $app) {
                return new SpecValidatorFactory(
                    $app['translator'],
                    $app,
                );
            });
        }
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/siphon.php' => config_path('siphon.php'),
            ], 'siphon-config');

            $this->commands([
                DatabaseSiphon::class,    // db:siphon     — copy DB rows from a remote source
                GeneratePayloads::class,  // siphon:payloads        — generate fake payloads from spec
                GenerateTests::class,     // siphon:generate-tests  — write Pest/PHPUnit files
                SmokeTest::class,         // siphon:smoke           — live OpenAPI-driven check
                ConvertSpec::class,       // siphon:convert         — OpenAPI → definition file
                RunSmokeTests::class,     // siphon:smoke-test      — definition file smoke test
            ]);
        }
    }
}
