<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Splitstack\Siphon\Database\RawCopier;
use Splitstack\Siphon\Database\RelationalCopier;

require_once __DIR__ . '/Fixtures/NullCommand.php';
require_once __DIR__ . '/Fixtures/Models/SiphonTestUser.php';
require_once __DIR__ . '/Fixtures/Models/SiphonTestPost.php';
require_once __DIR__ . '/Fixtures/Models/SiphonTestRole.php';

// ─────────────────────────────────────────────────────────────────────────────
// Helpers
// ─────────────────────────────────────────────────────────────────────────────

/** DDL helper — runs raw SQL on the given connection (default = sqlite / local). */
function ddl(string $sql, string $connection = 'sqlite'): void
{
    DB::connection($connection)->unprepared($sql);
}

// ─────────────────────────────────────────────────────────────────────────────
// Test setup
// ─────────────────────────────────────────────────────────────────────────────

beforeEach(function () {
    // Register a second, independent in-memory SQLite database as the "source".
    // Because PDO creates a fresh :memory: DB per connection name, this is
    // completely separate from Testbench's default 'sqlite' connection.
    config(['database.connections.siphon_source' => [
        'driver'                  => 'sqlite',
        'database'                => ':memory:',
        'prefix'                  => '',
        'foreign_key_constraints' => false,
    ]]);

    // Purge any cached PDO instances so each test gets a clean in-memory DB.
    DB::purge('sqlite');
    DB::purge('siphon_source');
});

// ─────────────────────────────────────────────────────────────────────────────
// RawCopier
// ─────────────────────────────────────────────────────────────────────────────

describe('RawCopier', function () {
    beforeEach(function () {
        // Source table with data
        ddl('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT, price REAL)', 'siphon_source');
        DB::connection('siphon_source')->table('products')->insert([
            ['id' => 1, 'name' => 'Apple',  'price' => 1.50],
            ['id' => 2, 'name' => 'Banana', 'price' => 0.75],
            ['id' => 3, 'name' => 'Cherry', 'price' => 3.00],
        ]);

        // Matching empty table in the local (target) DB
        ddl('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT, price REAL)');
    });

    it('copies all rows when limit exceeds the row count', function () {
        (new RawCopier('siphon_source'))->run(new NullCommand(), rows: 100, dryRun: false);

        expect(DB::table('products')->count())->toBe(3);
    });

    it('respects the row limit', function () {
        (new RawCopier('siphon_source'))->run(new NullCommand(), rows: 2, dryRun: false);

        expect(DB::table('products')->count())->toBe(2);
    });

    it('copies the correct rows (first N by natural order)', function () {
        (new RawCopier('siphon_source'))->run(new NullCommand(), rows: 2, dryRun: false);

        $names = DB::table('products')->orderBy('id')->pluck('name')->toArray();
        expect($names)->toBe(['Apple', 'Banana']);
    });

    it('skips empty source tables without writing anything', function () {
        ddl('CREATE TABLE empty_table (id INTEGER PRIMARY KEY)');
        DB::connection('siphon_source')->unprepared('CREATE TABLE empty_table (id INTEGER PRIMARY KEY)');

        (new RawCopier('siphon_source'))->run(new NullCommand(), rows: 10, dryRun: false, tables: ['empty_table']);

        expect(DB::table('empty_table')->count())->toBe(0);
    });

    it('does not insert anything in dry-run mode', function () {
        (new RawCopier('siphon_source'))->run(new NullCommand(), rows: 100, dryRun: true);

        expect(DB::table('products')->count())->toBe(0);
    });

    it('copies only the specified tables when a table filter is provided', function () {
        // Second table in source — should NOT be copied
        ddl('CREATE TABLE orders (id INTEGER PRIMARY KEY, total REAL)', 'siphon_source');
        DB::connection('siphon_source')->table('orders')->insert([['id' => 1, 'total' => 50.0]]);
        ddl('CREATE TABLE orders (id INTEGER PRIMARY KEY, total REAL)');

        (new RawCopier('siphon_source'))->run(new NullCommand(), rows: 100, dryRun: false, tables: ['products']);

        expect(DB::table('products')->count())->toBe(3);
        expect(DB::table('orders')->count())->toBe(0);
    });

    it('silently ignores duplicate rows (insertOrIgnore)', function () {
        (new RawCopier('siphon_source'))->run(new NullCommand(), rows: 100, dryRun: false);
        (new RawCopier('siphon_source'))->run(new NullCommand(), rows: 100, dryRun: false);

        expect(DB::table('products')->count())->toBe(3);
    });

    it('auto-discovers all tables when no filter is given', function () {
        ddl('CREATE TABLE categories (id INTEGER PRIMARY KEY, label TEXT)', 'siphon_source');
        DB::connection('siphon_source')->table('categories')->insert([['id' => 1, 'label' => 'Fruit']]);
        ddl('CREATE TABLE categories (id INTEGER PRIMARY KEY, label TEXT)');

        (new RawCopier('siphon_source'))->run(new NullCommand(), rows: 100, dryRun: false);

        expect(DB::table('products')->count())->toBe(3);
        expect(DB::table('categories')->count())->toBe(1);
    });
});

// ─────────────────────────────────────────────────────────────────────────────
// RelationalCopier
// ─────────────────────────────────────────────────────────────────────────────

describe('RelationalCopier', function () {
    beforeEach(function () {
        // ── Source schema + data ──────────────────────────────────────────────
        ddl('CREATE TABLE siphon_users (id INTEGER PRIMARY KEY, name TEXT)', 'siphon_source');
        ddl('CREATE TABLE siphon_posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT)', 'siphon_source');
        ddl('CREATE TABLE siphon_roles (id INTEGER PRIMARY KEY, name TEXT)', 'siphon_source');
        ddl('CREATE TABLE siphon_user_role (user_id INTEGER, role_id INTEGER)', 'siphon_source');

        DB::connection('siphon_source')->table('siphon_users')->insert([
            ['id' => 1, 'name' => 'Alice'],
            ['id' => 2, 'name' => 'Bob'],
        ]);
        DB::connection('siphon_source')->table('siphon_posts')->insert([
            ['id' => 1, 'user_id' => 1, 'title' => 'Hello'],
            ['id' => 2, 'user_id' => 1, 'title' => 'World'],
            ['id' => 3, 'user_id' => 2, 'title' => 'Hey'],
        ]);
        DB::connection('siphon_source')->table('siphon_roles')->insert([
            ['id' => 1, 'name' => 'admin'],
            ['id' => 2, 'name' => 'editor'],
        ]);
        DB::connection('siphon_source')->table('siphon_user_role')->insert([
            ['user_id' => 1, 'role_id' => 1],
            ['user_id' => 1, 'role_id' => 2],
        ]);

        // ── Local (target) schema, empty ──────────────────────────────────────
        ddl('CREATE TABLE siphon_users (id INTEGER PRIMARY KEY, name TEXT)');
        ddl('CREATE TABLE siphon_posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT)');
        ddl('CREATE TABLE siphon_roles (id INTEGER PRIMARY KEY, name TEXT)');
        ddl('CREATE TABLE siphon_user_role (user_id INTEGER, role_id INTEGER)');
    });

    it('copies root model records into the local database', function () {
        (new RelationalCopier('siphon_source'))->run(
            command:      new NullCommand(),
            modelFqcns:   [SiphonTestUser::class],
            rows:         10,
            relationRows: 0,
            maxDepth:     0,
            dryRun:       false,
        );

        expect(DB::table('siphon_users')->count())->toBe(2);
        expect(DB::table('siphon_users')->pluck('name')->toArray())->toContain('Alice', 'Bob');
    });

    it('follows HasMany and copies related records', function () {
        (new RelationalCopier('siphon_source'))->run(
            command:      new NullCommand(),
            modelFqcns:   [SiphonTestUser::class],
            rows:         10,
            relationRows: 10,
            maxDepth:     1,
            dryRun:       false,
        );

        expect(DB::table('siphon_users')->count())->toBe(2);
        expect(DB::table('siphon_posts')->count())->toBe(3);
    });

    it('limits the number of related rows fetched per relationship', function () {
        (new RelationalCopier('siphon_source'))->run(
            command:      new NullCommand(),
            modelFqcns:   [SiphonTestUser::class],
            rows:         10,
            relationRows: 1,   // at most 1 post per user
            maxDepth:     1,
            dryRun:       false,
        );

        // Alice and Bob each contribute at most 1 post → max 2 total
        expect(DB::table('siphon_posts')->count())->toBeLessThanOrEqual(2);
    });

    it('does not follow relations when maxDepth is 0', function () {
        (new RelationalCopier('siphon_source'))->run(
            command:      new NullCommand(),
            modelFqcns:   [SiphonTestUser::class],
            rows:         10,
            relationRows: 10,
            maxDepth:     0,
            dryRun:       false,
        );

        expect(DB::table('siphon_users')->count())->toBe(2);
        expect(DB::table('siphon_posts')->count())->toBe(0);
    });

    it('copies the pivot row when following a BelongsToMany relationship', function () {
        (new RelationalCopier('siphon_source'))->run(
            command:      new NullCommand(),
            modelFqcns:   [SiphonTestUser::class],
            rows:         10,
            relationRows: 10,
            maxDepth:     1,
            dryRun:       false,
        );

        expect(DB::table('siphon_roles')->count())->toBe(2);
        expect(DB::table('siphon_user_role')->count())->toBe(2);
    });

    it('does not insert anything in dry-run mode', function () {
        (new RelationalCopier('siphon_source'))->run(
            command:      new NullCommand(),
            modelFqcns:   [SiphonTestUser::class],
            rows:         10,
            relationRows: 10,
            maxDepth:     2,
            dryRun:       true,
        );

        expect(DB::table('siphon_users')->count())->toBe(0);
        expect(DB::table('siphon_posts')->count())->toBe(0);
    });

    it('does not insert a record twice when the same row is reached via multiple paths', function () {
        // Alice's posts reach Alice via BelongsTo — Alice would be visited twice without the guard.
        (new RelationalCopier('siphon_source'))->run(
            command:      new NullCommand(),
            modelFqcns:   [SiphonTestPost::class],
            rows:         10,
            relationRows: 10,
            maxDepth:     2,
            dryRun:       false,
        );

        // Even though multiple posts belong to Alice, she should only appear once.
        expect(DB::table('siphon_users')->where('name', 'Alice')->count())->toBe(1);
    });

    it('skips a root model class that does not exist', function () {
        (new RelationalCopier('siphon_source'))->run(
            command:      new NullCommand(),
            modelFqcns:   ['App\\Models\\DoesNotExist', SiphonTestUser::class],
            rows:         10,
            relationRows: 0,
            maxDepth:     0,
            dryRun:       false,
        );

        // Non-existent model is skipped; valid one still runs.
        expect(DB::table('siphon_users')->count())->toBe(2);
    });
});
