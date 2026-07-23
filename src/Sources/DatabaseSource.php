<?php

declare(strict_types=1);

namespace Splitstack\Siphon\Sources;

/**
 * Registers the source database connection from SIPHON_* environment variables.
 *
 * Keeps connection bootstrapping out of the command and makes it testable.
 */
class DatabaseSource
{
    public function __construct(
        private readonly string $connectionName,
    ) {}

    public function connectionName(): string
    {
        return $this->connectionName;
    }

    /**
     * Register the source connection in Laravel's runtime config.
     *
     * Returns a human-readable description of the registered connection
     * so the caller (command) can display it without coupling the source to console.
     */
    public function register(): string
    {
        $driver = env('SIPHON_DRIVER', 'mysql');

        $base = match ($driver) {
            'pgsql'  => config('database.connections.pgsql'),
            'sqlite' => config('database.connections.sqlite'),
            default  => config('database.connections.mysql'),
        };

        $config = array_merge($base ?? [], [
            'driver'   => $driver,
            'host'     => env('SIPHON_HOST',     '127.0.0.1'),
            'port'     => env('SIPHON_PORT',     $driver === 'pgsql' ? '5432' : '3306'),
            'database' => env('SIPHON_DATABASE', ''),
            'username' => env('SIPHON_USERNAME', ''),
            'password' => env('SIPHON_PASSWORD', ''),
            'charset'  => 'utf8mb4',
            'options'  => [],
        ]);

        config(["database.connections.{$this->connectionName}" => $config]);

        return "{$driver}://{$config['username']}@{$config['host']}:{$config['port']}/{$config['database']}";
    }
}
