<?php

declare(strict_types=1);

namespace Splitstack\Siphon\Commands;

use Illuminate\Console\Command;
use Splitstack\Siphon\Database\RawCopier;
use Splitstack\Siphon\Database\RelationalCopier;
use Splitstack\Siphon\Sources\DatabaseSource;

/**
 * Siphons rows from a remote database into the local one for seeding.
 *
 * Environment variables (source connection):
 *   SIPHON_HOST      – remote DB host
 *   SIPHON_PORT      – remote DB port       (default: 3306 / 5432)
 *   SIPHON_DATABASE  – remote DB name
 *   SIPHON_USERNAME  – remote DB user
 *   SIPHON_PASSWORD  – remote DB password
 *   SIPHON_DRIVER    – mysql | pgsql | sqlite (default: mysql)
 *
 * Usage:
 *   php artisan db:siphon --mode=raw --rows=50
 *   php artisan db:siphon --mode=relational --rows=10 --relation-rows=20 \
 *       --models=App\\Models\\User,App\\Models\\Order
 */
class DatabaseSiphon extends Command
{
    protected $signature = 'db:siphon
        {--mode=raw            : raw | relational}
        {--rows=25             : root rows to copy per table / model}
        {--relation-rows=10    : rows per relationship level (relational mode)}
        {--depth=3             : max recursion depth for relationships}
        {--models=             : comma-separated model FQCNs (relational mode)}
        {--tables=             : comma-separated table names to restrict raw mode}
        {--connection=siphon   : name of the source DB connection to use}
        {--dry-run             : preview what would be copied without writing}';

    protected $description = 'Siphon rows from a remote database into the local database for seeding.';

    public function handle(): int
    {
        $connectionName = $this->option('connection');
        $source         = new DatabaseSource($connectionName);

        $this->info('Source: ' . $source->register());

        $mode   = $this->option('mode');
        $dryRun = (bool) $this->option('dry-run');

        match ($mode) {
            'raw'        => $this->runRaw($connectionName, $dryRun),
            'relational' => $this->runRelational($connectionName, $dryRun),
            default      => $this->error("Unknown mode [{$mode}]. Use --mode=raw or --mode=relational."),
        };

        return self::SUCCESS;
    }

    // =========================================================================

    private function runRaw(string $connection, bool $dryRun): void
    {
        $tables = $this->option('tables')
            ? array_map('trim', explode(',', $this->option('tables')))
            : [];

        (new RawCopier($connection))->run(
            command: $this,
            rows:    (int) $this->option('rows'),
            dryRun:  $dryRun,
            tables:  $tables,
        );
    }

    private function runRelational(string $connection, bool $dryRun): void
    {
        $modelList = $this->option('models');

        if (! $modelList) {
            $this->error('--models is required for relational mode. Example: --models=App\\\\Models\\\\User');
            return;
        }

        (new RelationalCopier($connection))->run(
            command:      $this,
            modelFqcns:   array_map('trim', explode(',', $modelList)),
            rows:         (int) $this->option('rows'),
            relationRows: (int) $this->option('relation-rows'),
            maxDepth:     (int) $this->option('depth'),
            dryRun:       $dryRun,
        );
    }
}
