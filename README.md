# splitstack/laravel-siphon

Two tools in one package:

1. **DB Siphon** — copy rows from a remote database into your local one for seeding
2. **API Siphon** — generate fake payloads, smoke tests, and contract validators from OpenAPI 3.x specs

```bash
composer require splitstack/laravel-siphon
php artisan vendor:publish --tag=siphon-config
```

---

## Table of contents

- [DB Siphon — `db:siphon`](#db-siphon)
- [API Siphon — spec commands](#api-siphon)
  - [`siphon:payloads`](#siphonpayloads)
  - [`siphon:generate-tests`](#siphongenerate-tests)
  - [`siphon:smoke`](#siphonsmoke)
  - [`siphon:convert`](#siphonconvert)
  - [`siphon:smoke-test`](#siphonsmoke-test)
- [Configuration](#configuration)
- [Validator extension — `#[ValidateSpec]`](#validator-extension)
- [Requirements](#requirements)

---

## DB Siphon

Copies rows from a remote database into your local one. Two modes: a fast raw bulk copy, or a model-driven recursive relationship walker.

### Environment variables

```dotenv
SIPHON_DRIVER=mysql          # mysql | pgsql | sqlite
SIPHON_HOST=prod.db.internal
SIPHON_PORT=3306             # default: 3306 (mysql) / 5432 (pgsql)
SIPHON_DATABASE=myapp_prod
SIPHON_USERNAME=readonly_user
SIPHON_PASSWORD=secret
```

> Provision a `SELECT`-only DB user on the remote side. The command never writes to the source, but a restricted user is the safest guarantee.

### Raw mode

Copies N rows from every table with no relational integrity guarantee. Fast and simple; good for bulk seeds with FK constraints disabled locally.

```bash
# Copy 50 rows from every table
php artisan db:siphon --mode=raw --rows=50

# Only specific tables
php artisan db:siphon --mode=raw --rows=100 --tables=users,products,categories

# Preview without writing
php artisan db:siphon --mode=raw --rows=50 --dry-run
```

### Relational mode

Takes N root model rows, then recursively walks every discovered Eloquent relationship and copies up to M rows per level. Duplicate key errors are silently ignored at every level.

```bash
# 10 User rows, 20 rows per relation, 3 levels deep
php artisan db:siphon \
  --mode=relational \
  --rows=10 \
  --relation-rows=20 \
  --depth=3 \
  --models="App\Models\User"

# Multiple root models
php artisan db:siphon \
  --mode=relational \
  --rows=5 \
  --relation-rows=15 \
  --models="App\Models\User,App\Models\Product"

# Dry run
php artisan db:siphon --mode=relational --rows=5 --models="App\Models\User" --dry-run
```

Relationship discovery reflects over every public zero-argument method on each model — no annotation or registration needed.

| Relation type | Behaviour |
|---|---|
| `HasMany` / `MorphMany` | Fetches up to `--relation-rows` records |
| `HasOne` / `MorphOne` / `BelongsTo` | Fetches 1 record |
| `BelongsToMany` | Fetches up to `--relation-rows` + copies the pivot row |
| `MorphTo` | **Skipped** — target type cannot be resolved without the record's `*_type` value |

### `db:siphon` options reference

| Option | Default | Description |
|---|---|---|
| `--mode` | `raw` | `raw` or `relational` |
| `--rows` | `25` | Root rows per table / model |
| `--relation-rows` | `10` | Rows per relationship level (relational mode) |
| `--depth` | `3` | Max recursion depth |
| `--models` | — | Comma-separated model FQCNs (relational mode) |
| `--tables` | — | Comma-separated table names (raw mode restrict) |
| `--connection` | `siphon` | Laravel connection name used for the source |
| `--dry-run` | `false` | Preview without writing |

### Local DB prerequisites

If your local DB enforces FK constraints, either disable them before running:

```sql
-- MySQL
SET FOREIGN_KEY_CHECKS = 0;

-- PostgreSQL
SET session_replication_role = replica;
```

Or use relational mode — `BelongsTo` parents are fetched before their children, which satisfies most FK constraints naturally.

---

## API Siphon

Connects to an OpenAPI 3.x spec (remote URL or local file) and gives you five commands for working with that contract.

### Configuration — `config/siphon.php`

Add one entry under `apis` per dependency:

```php
'apis' => [
    'payments' => [
        'source'        => env('SIPHON_PAYMENTS_SPEC', 'https://api.payments.example.com/openapi.json'),
        'version'       => '3',                             // null = accept any version
        'headers'       => ['Authorization' => 'Bearer ' . env('SIPHON_PAYMENTS_TOKEN')],
        'http_base_url' => env('SIPHON_PAYMENTS_BASE_URL'), // falls back to spec servers[0].url
    ],

    'shipping' => [
        'source'        => base_path('specs/shipping.yaml'),
        'version'       => null,
        'headers'       => [],
        'http_base_url' => env('SIPHON_SHIPPING_BASE_URL'),
    ],
],
```

---

### `siphon:payloads`

Generates fake request/response payloads from the spec and prints them. Good for exploring what an endpoint expects and returns.

```bash
php artisan siphon:payloads --api=payments
php artisan siphon:payloads --api=payments --only-required
php artisan siphon:payloads --api=payments --path=/orders --method=POST
php artisan siphon:payloads --api=payments --tag=Orders
php artisan siphon:payloads --api=payments --format=pretty-json --output=storage/fake/payments.json
```

Sample output:

```
POST /orders
  Parameters:    { page: 1 }
  Request Body:  { "customer_id": "f47ac10b-...", "items": [...] }
  Response Body: { "id": "f47ac10b-...", "status": "pending" }
```

**Faker resolution order** for each field:

1. `enum` — random value from the list
2. `format` — direct map: `uuid`, `date-time`, `email`, `uri`, `ipv4`, `currency`, `timezone`, and 20+ others
3. `example` — the spec's own example, verbatim
4. Field-name heuristics — substring matches on `email`, `uuid`, `sku`, `phone`, `price`, `slug`, `jwt`, `latitude`, `barcode`, and 60+ others
5. Generic — `fake()->word()` / `fake()->text()` with `minLength`/`maxLength` awareness

---

### `siphon:generate-tests`

Writes Pest or PHPUnit test files, one per OpenAPI tag group, to `tests/Siphon/`.

```bash
php artisan siphon:generate-tests --api=payments               # Pest (default)
php artisan siphon:generate-tests --api=payments --framework=phpunit
php artisan siphon:generate-tests --api=payments --tag=Orders --only-required
php artisan siphon:generate-tests --api=payments --dry-run     # preview, no files written
php artisan siphon:generate-tests --api=payments --force       # overwrite existing files
```

Generated Pest test (example):

```php
test('Create Order', function () {
    $response = Http::withHeaders($this->headers)
        ->post($this->baseUrl . '/orders', [
            'customer_id' => 'f47ac10b-58cc-4372-a567-0e02b2c3d479',
            'items'       => [['sku' => 'SKU-1234-abc', 'qty' => 2]],
        ]);

    expect($response->successful())->toBeTrue("Expected 2xx, got " . $response->status());
    expect($response->status())->toBeIn([200, 201]);
    expect($response->json())->toHaveKey('id');
    expect($response->json())->toHaveKey('status');
});
```

Keep generated tests in their own group so they don't run in standard CI:

```bash
php artisan test --group=siphon        # Pest
php artisan test --testsuite=Siphon    # PHPUnit
```

---

### `siphon:smoke`

Runs live checks inline — no files generated. Good for a scheduled job or deployment gate.

**Only GET, HEAD, and OPTIONS endpoints run by default.** POST, PUT, PATCH, and DELETE are skipped unless you pass `--allow-writes`, because sending fake payloads to a live API you don't control can create real records, trigger emails, or charge cards.

```bash
php artisan siphon:smoke --api=payments
php artisan siphon:smoke --api=payments --tag=Orders --bail
php artisan siphon:smoke --api=payments --method=GET --timeout=5

# ⚠ Only against APIs you own or control:
php artisan siphon:smoke --api=payments --allow-writes
```

```
Smoke-testing 12 endpoint(s) against https://api.payments.example.com
Non-read endpoints will be skipped. Pass --allow-writes to include them.

  PASS  GET  /orders               [HTTP 200]
  SKIP  POST /orders               — mutating method, skipped (pass --allow-writes to run)
  FAIL  GET  /orders/{id}          [HTTP 404]
         ↳ Non-2xx response: HTTP 404

Results: 1 passed / 1 failed / 1 skipped
```

Exit code is non-zero on any failure — plays nicely with CI pipelines.

---

### `siphon:convert`

Converts an OpenAPI spec into a plain PHP definition file containing Laravel validation rules for each endpoint. Run this once to capture the current contract, then edit the file freely.

```bash
php artisan siphon:convert --api=payments
php artisan siphon:convert --api=payments --output=siphon/payments.php
php artisan siphon:convert --api=payments --format=json
php artisan siphon:convert --api=payments --include-request --tag=Orders
php artisan siphon:convert --api=payments --force   # overwrite existing file
```

The generated file looks like:

```php
return [
    'GET /orders' => [
        'rules' => [
            'data'            => 'required|array',
            'data.*.id'       => 'required|uuid',
            'data.*.status'   => 'required|string|in:pending,shipped,delivered',
            'total'           => 'required|integer|min:0',
        ],
    ],

    'POST /orders' => [
        'request' => [           // inbound request rules (used by #[ValidateSpec])
            'customer_id' => 'required|uuid',
            'items'       => 'required|array|min:1',
        ],
        'rules' => [             // expected response shape
            'id'         => 'required|uuid',
            'status'     => 'required|string|in:pending',
        ],
    ],
];
```

---

### `siphon:smoke-test`

Loads a definition file and hits the real API, validating each response body against the Laravel rules. Designed for scheduled runs.

Same read-only default as `siphon:smoke` — mutating endpoints are skipped unless `--allow-writes` is set.

```bash
php artisan siphon:smoke-test --definition=siphon/payments.php
php artisan siphon:smoke-test --definition=siphon/payments.php --base-url=https://staging.api.com
php artisan siphon:smoke-test --definition=siphon/payments.php --path=/orders --bail

# ⚠ Only against APIs you own or control:
php artisan siphon:smoke-test --definition=siphon/payments.php --allow-writes
```

Schedule it in `routes/console.php`:

```php
Schedule::command('siphon:smoke-test --definition=siphon/payments.php')
         ->hourly()
         ->emailOutputOnFailure('ops@example.com');
```

---

## Configuration

Full `config/siphon.php` reference:

```php
'apis' => [ /* ... see above ... */ ],

'max_depth' => 8,           // $ref recursion limit before circular sentinel is emitted
'locale'    => 'en_US',     // Faker locale

'test_output_path' => base_path('tests/Siphon'),
'test_framework'   => 'pest',    // 'pest' | 'phpunit'

'enable_validator_extension' => false,   // see Validator extension below
```

### `$ref` resolution

All `$ref` pointers are resolved recursively before faking or converting. Circular references are broken at `max_depth` with a sentinel value:

```php
['$circular_ref' => '#/components/schemas/Category']
```

External file refs (`$ref: './other.yaml'`) are left as `['$unresolved_external_ref' => '...']` — cross-file resolution would require re-fetching remote documents.

`allOf` sub-schemas are merged (property union). `oneOf`/`anyOf` use the first concrete branch and emit a `TODO` comment in the output file.

---

## Validator extension

When `enable_validator_extension` is `true`, the package replaces Laravel's validator factory. Any controller method or `FormRequest` annotated with `#[ValidateSpec]` will automatically have spec rules merged in — without touching your existing rules.

```php
// Inbound: merges spec request rules with FormRequest::rules()
#[ValidateSpec(base_path('siphon/payments.php'), 'POST /orders')]
class StoreOrderRequest extends FormRequest { ... }

// Outbound: validates the response body returned by a service method
#[ValidateSpec(base_path('siphon/payments.php'), 'GET /orders')]
public function fetchOrders(): array { ... }
```

Spec rules win on conflict. Failures on outbound validation throw `SpecValidationException` by default; pass `throwOnFailure: false` to log and continue instead.

Enable in `.env`:

```dotenv
SIPHON_VALIDATOR_EXTENSION=true
```

---

## Requirements

- PHP 8.2+
- Laravel 10 / 11 / 12
- `fakerphp/faker ^1.23`
- `symfony/yaml ^6|^7`
