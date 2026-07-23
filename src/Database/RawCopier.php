<?php

declare(strict_types=1);

namespace Splitstack\Siphon\Database;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Copies rows from every table in the source database into the local one,
 * with no relational integrity checks — fast bulk seeding.
 */
class RawCopier extends Copier
{
    /**
     * @param  string[]  $tables  Explicit table list; empty = copy all tables in the source.
     */
    public function run(Command $command, int $rows, bool $dryRun, array $tables = []): void
    {
        $tableList = empty($tables) ? $this->getTableList() : $tables;

        $command->info("RAW MODE — {$rows} rows/table, " . count($tableList) . ' tables');
        $command->newLine();

        foreach ($tableList as $table) {
            $this->copyTable($command, $table, $rows, $dryRun);
        }
    }

    // =========================================================================

    private function getTableList(): array
    {
        $driver = DB::connection($this->sourceConnection)->getDriverName();

        $rows = match ($driver) {
            'pgsql'  => DB::connection($this->sourceConnection)
                           ->select("SELECT tablename AS name FROM pg_tables WHERE schemaname = 'public'"),
            'sqlite' => DB::connection($this->sourceConnection)
                           ->select("SELECT name FROM sqlite_master WHERE type='table'"),
            default  => DB::connection($this->sourceConnection)->select('SHOW TABLES'),
        };

        return array_map(fn ($row) => array_values((array) $row)[0], $rows);
    }

    private function copyTable(Command $command, string $table, int $limit, bool $dryRun): void
    {
        try {
            $records = DB::connection($this->sourceConnection)
                ->table($table)
                ->limit($limit)
                ->get()
                ->map(fn ($r) => (array) $r)
                ->toArray();

            $count = count($records);

            if ($dryRun) {
                $command->line("  [dry-run] {$table}: would insert {$count} rows");
                return;
            }

            if ($count === 0) {
                $command->line("  {$table}: empty — skipped");
                return;
            }

            $inserted = $this->insertIgnore($table, $records);
            $command->line("  {$table}: {$inserted}/{$count} rows inserted");
        } catch (Throwable $e) {
            $command->warn("  {$table}: FAILED — {$e->getMessage()}");
        }
    }
}
