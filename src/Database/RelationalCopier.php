<?php

declare(strict_types=1);

namespace Splitstack\Siphon\Database;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Copies Eloquent model records from the source database, recursively
 * following declared relationships up to a configurable depth.
 */
class RelationalCopier extends Copier
{
    /** Prevents infinite recursion on circular relationships: "table:pk" => true */
    private array $visited = [];

    /**
     * @param  string[]  $modelFqcns  Fully-qualified class names of root models to copy.
     */
    public function run(
        Command $command,
        array   $modelFqcns,
        int     $rows,
        int     $relationRows,
        int     $maxDepth,
        bool    $dryRun,
    ): void {
        $command->info("RELATIONAL MODE — {$rows} root rows, {$relationRows} relation rows, depth {$maxDepth}");
        $command->newLine();

        foreach ($modelFqcns as $fqcn) {
            if (! class_exists($fqcn)) {
                $command->warn("  Model [{$fqcn}] not found — skipped");
                continue;
            }

            /** @var Model $model */
            $model       = new $fqcn;
            $sourceModel = $this->withSourceConnection($model);

            $command->line("Processing {$fqcn} …");

            foreach ($sourceModel->newQuery()->limit($rows)->get() as $record) {
                $this->siphonRecord($command, $record, $model, $relationRows, $maxDepth, 0, $dryRun);
            }

            $command->newLine();
        }
    }

    // =========================================================================

    private function siphonRecord(
        Command $command,
        Model   $sourceRecord,
        Model   $localPrototype,
        int     $relationRows,
        int     $maxDepth,
        int     $depth,
        bool    $dryRun,
    ): void {
        $table    = $localPrototype->getTable();
        $pkVal    = $sourceRecord->getKey();
        $visitKey = "{$table}:{$pkVal}";

        if (isset($this->visited[$visitKey])) {
            return;
        }
        $this->visited[$visitKey] = true;

        $pad = str_repeat('  ', $depth + 1);

        if ($dryRun) {
            $command->line("{$pad}[dry-run] {$table} #{$pkVal}");
        } else {
            $inserted = $this->insertIgnore($table, [$sourceRecord->getAttributes()]);
            $command->line("{$pad}{$table} #{$pkVal} " . ($inserted ? 'inserted' : 'skipped (exists)'));
        }

        if ($depth >= $maxDepth) {
            return;
        }

        foreach ($this->discoverRelations($localPrototype) as $relationName => $relationType) {
            try {
                $this->siphonRelation(
                    command:      $command,
                    sourceRecord: $sourceRecord,
                    localPrototype: $localPrototype,
                    relationName: $relationName,
                    relationType: $relationType,
                    relationRows: $relationRows,
                    maxDepth:     $maxDepth,
                    depth:        $depth,
                    dryRun:       $dryRun,
                );
            } catch (Throwable $e) {
                $pad2 = str_repeat('  ', $depth + 2);
                $command->warn("{$pad2}Relation [{$relationName}] failed: {$e->getMessage()}");
            }
        }
    }

    private function siphonRelation(
        Command $command,
        Model   $sourceRecord,
        Model   $localPrototype,
        string  $relationName,
        string  $relationType,
        int     $relationRows,
        int     $maxDepth,
        int     $depth,
        bool    $dryRun,
    ): void {
        if ($relationType === MorphTo::class) {
            return; // Inverse polymorphic — target type unknown
        }

        $sourceModel    = $this->withSourceConnection($sourceRecord);
        $relationObject = $sourceModel->{$relationName}();

        $relatedRecords = match (true) {
            $relationObject instanceof HasOne,
            $relationObject instanceof MorphOne,
            $relationObject instanceof BelongsTo => collect([$relationObject->first()])->filter(),

            default => $relationObject->limit($relationRows)->get(),
        };

        $relatedLocalModel = $relationObject->getRelated();

        foreach ($relatedRecords as $relatedRecord) {
            $this->siphonRecord(
                command:        $command,
                sourceRecord:   $relatedRecord,
                localPrototype: $relatedLocalModel,
                relationRows:   $relationRows,
                maxDepth:       $maxDepth,
                depth:          $depth + 1,
                dryRun:         $dryRun,
            );

            if ($relationObject instanceof BelongsToMany) {
                $this->syncPivotRow($relationObject, $sourceRecord, $relatedRecord, $dryRun);
            }
        }
    }

    private function withSourceConnection(Model $model): Model
    {
        // Clone preserves key + attributes so relationship constraints (e.g. WHERE user_id = ?)
        // are built with the correct values.  newInstance([], true) would wipe them.
        return (clone $model)->setConnection($this->sourceConnection);
    }

    /**
     * Introspect public zero-arg methods to discover Eloquent relationships.
     *
     * @return array<string, class-string>  ['methodName' => RelationClass]
     */
    private function discoverRelations(Model $model): array
    {
        $supported = [
            HasMany::class, HasOne::class, BelongsTo::class,
            BelongsToMany::class, MorphMany::class, MorphOne::class, MorphTo::class,
        ];

        $relations  = [];
        $reflection = new \ReflectionClass($model);

        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if (
                $method->class !== get_class($model)
                || $method->isStatic()
                || $method->isConstructor()
                || $method->getNumberOfParameters() > 0
            ) {
                continue;
            }

            try {
                $result = $method->invoke($model);
            } catch (Throwable) {
                continue;
            }

            foreach ($supported as $type) {
                if ($result instanceof $type) {
                    $relations[$method->getName()] = $type;
                    break;
                }
            }
        }

        return $relations;
    }

    private function syncPivotRow(
        BelongsToMany $relation,
        Model         $parent,
        Model         $related,
        bool          $dryRun,
    ): void {
        $pivotTable = $relation->getTable();
        $parentFk   = $relation->getForeignPivotKeyName();
        $relatedFk  = $relation->getRelatedPivotKeyName();

        $pivotData = DB::connection($this->sourceConnection)
            ->table($pivotTable)
            ->where($parentFk,  $parent->getKey())
            ->where($relatedFk, $related->getKey())
            ->first();

        if ($pivotData && ! $dryRun) {
            $this->insertIgnore($pivotTable, [(array) $pivotData]);
        }
    }
}
