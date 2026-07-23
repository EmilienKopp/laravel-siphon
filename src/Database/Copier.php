<?php

declare(strict_types=1);

namespace Splitstack\Siphon\Database;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Base class for raw and relational copiers.
 *
 * Provides the shared insertIgnore() primitive that both copying strategies
 * need, keeping duplicate-key handling in one place.
 */
abstract class Copier
{
    public function __construct(
        protected readonly string $sourceConnection,
    ) {}

    abstract function run(): void;

    /**
     * Insert rows into the local database, silently ignoring duplicates.
     *
     * Chunks to avoid PDO placeholder limits (~65 535).
     * Returns the number of rows actually inserted.
     */
    protected function insertIgnore(string $table, array $records): int
    {
        if (empty($records)) {
            return 0;
        }

        $driver    = DB::getDriverName();
        $inserted  = 0;
        $chunkSize = max(1, (int) floor(65000 / count(array_keys($records[0]))));

        foreach (array_chunk($records, $chunkSize) as $chunk) {
            try {
                $result = match ($driver) {
                    'mysql'  => DB::table($table)->insertOrIgnore($chunk),
                    'pgsql'  => DB::table($table)->insertOrIgnore($chunk), // ON CONFLICT DO NOTHING
                    'sqlite' => DB::table($table)->insertOrIgnore($chunk), // INSERT OR IGNORE
                    default  => DB::table($table)->insertOrIgnore($chunk),
                };

                $inserted += (int) $result;
            } catch (Throwable) {
                foreach ($chunk as $row) {
                    try {
                        DB::table($table)->insertOrIgnore([$row]);
                        $inserted++;
                    } catch (Throwable) {
                        // Integrity errors (FK violations, etc.) are silently skipped.
                    }
                }
            }
        }

        return $inserted;
    }
}
