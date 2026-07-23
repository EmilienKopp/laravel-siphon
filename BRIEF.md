# `splitstack/laravel-siphon` — Design Brief

Handover document for coding agent. Covers all decisions made, architecture, file structure, and open questions. Do not redesign what is already decided here.

---

## 1. What it is

A single Laravel package for working with **remote data sources you depend on but don't own**. Two source types, one package:

- **Database sources** — pull rows from a remote DB into local for seeding
- **API sources** — validate contracts, generate fake payloads, smoke test for drift

The name `siphon` unifies both: you are siphoning data from something remote, either for local use or for contract assurance.

Packagist: `splitstack/laravel-siphon`  
Namespace: `Splitstack\Siphon`  
Config file: `config/siphon.php`  
Min PHP: 8.2 | Laravel: 10 / 11 / 12

---

## 2. Package structure

```
src/
  Commands/
    DbSiphon.php               # php artisan db:siphon
    ConvertSpec.php            # php artisan siphon:convert
    GeneratePayloads.php       # php artisan siphon:payloads
    GenerateTests.php          # php artisan siphon:generate-tests
    SmokeTest.php              # php artisan siphon:smoke  (OpenAPI-driven, live)
    RunSmokeTests.php          # php artisan siphon:smoke-test  (rules-file-driven)

  Database/
    RawCopier.php              # raw mode: copy N rows per table, no FK integrity
    RelationalCopier.php       # relational mode: model-driven recursive copy

  OpenApi/
    SpecLoader.php             # fetch (URL or file), decode JSON/YAML, validate 3.x
    RefResolver.php            # recursive $ref resolution with depth + cycle guard
    EndpointExtractor.php      # flatten paths/methods → Endpoint[]

  Faker/
    SchemaFaker.php            # JSON Schema node → fake PHP value
    PayloadGenerator.php       # orchestrates resolve → fake per endpoint

  Converter/
    SchemaToRulesConverter.php # resolved JSON Schema → flat Laravel rules array
    DefinitionFileWriter.php   # renders rules to .php or .json definition file

  Smoke/
    SmokeRunner.php            # fetch real API + Validator::make against rules
    SmokeResult.php            # value object: passed / failed / skipped

  Validation/
    SpecValidatorFactory.php   # extends Laravel ValidatorFactory, merges spec rules
    OutboundValidator.php      # validates API response bodies in service layer
    SpecValidationException.php

  Attributes/
    ValidateSpec.php           # #[ValidateSpec(path, 'METHOD /path')]

  Contracts/
    Endpoint.php               # VO: path, method, params, schemas, responses
    SpecDefinition.php         # loads + parses a definition file
    EndpointDefinition.php     # VO: rules, request rules, messages, parameters

  SiphonServiceProvider.php

config/
  siphon.php

specforge/                     # convention: definition files live here
  *.php  |  *.json
```

---

## 3. Config file shape (`config/siphon.php`)

```php
return [

    // ── Database siphon ──────────────────────────────────────────────────────
    'database' => [
        'driver'   => env('SIPHON_DRIVER',   'mysql'),   // mysql | pgsql | sqlite
        'host'     => env('SIPHON_HOST',     '127.0.0.1'),
        'port'     => env('SIPHON_PORT',     '3306'),
        'database' => env('SIPHON_DATABASE', ''),
        'username' => env('SIPHON_USERNAME', ''),
        'password' => env('SIPHON_PASSWORD', ''),
    ],

    // ── Named API dependencies ────────────────────────────────────────────────
    'apis' => [
        'payments' => [
            // Remote URL or local file path (absolute)
            'source'        => env('SIPHON_PAYMENTS_SPEC'),
            // Matched against info.version — null = accept any
            'version'       => null,
            // Sent when fetching remote specs
            'headers'       => ['Authorization' => 'Bearer ' . env('SIPHON_PAYMENTS_TOKEN', '')],
            // Base URL for live HTTP calls; falls back to spec servers[0].url
            'http_base_url' => env('SIPHON_PAYMENTS_URL'),
        ],
    ],

    // ── Shared options ────────────────────────────────────────────────────────
    'max_depth'   => env('SIPHON_MAX_DEPTH', 8),      // $ref recursion limit
    'locale'      => env('SIPHON_LOCALE',   'en_US'), // Faker locale

    // ── Test generation ───────────────────────────────────────────────────────
    'test_output_path' => base_path('tests/Siphon'),
    'test_framework'   => 'pest',   // 'pest' | 'phpunit'

    // ── Validator extension (opt-in — see section 8) ──────────────────────────
    'enable_validator_extension' => env('SIPHON_VALIDATOR_EXTENSION', false),

];
```

---

## 4. Database siphon (`php artisan db:siphon`)

### Connection

Registered at runtime from `config('siphon.database')` — never written to `config/database.php`. The connection name is `siphon` (internal). Only `SELECT` / `GET` are ever issued against it. Consumers should provide a read-only DB user on the remote side.

### Mode: raw

```bash
php artisan db:siphon --mode=raw --rows=50
php artisan db:siphon --mode=raw --rows=100 --tables=users,orders
php artisan db:siphon --mode=raw --rows=50 --dry-run
```

- Lists all tables from the source (driver-aware: `SHOW TABLES` / `pg_tables` / `sqlite_master`)
- Copies up to `--rows` rows per table with `insertOrIgnore` (no FK integrity guaranteed)
- Chunks inserts to stay under PDO placeholder limits (≈65k)
- Duplicate key errors silently swallowed at every level

### Mode: relational

```bash
php artisan db:siphon --mode=relational --rows=10 --relation-rows=20 --depth=3 \
    --models="App\Models\User,App\Models\Order"
```

- Takes `--rows` root model rows from the source connection
- Reflects every zero-argument public method on the model; if return value is an Eloquent relation instance, it is included automatically — no annotation needed
- Recurses up to `--depth` levels
- `BelongsTo` parents inserted before children (natural FK ordering)
- `BelongsToMany` pivot rows copied explicitly
- `MorphTo` skipped (type unknowable without live record)
- Visited set keyed `"table:pk"` prevents cycles and re-processing

### Supported relation types

| Type | Behaviour |
|---|---|
| `HasMany` | up to `--relation-rows` records |
| `HasOne` | 1 record |
| `BelongsTo` | 1 parent record |
| `BelongsToMany` | up to `--relation-rows` + pivot row |
| `MorphMany` | up to `--relation-rows` records |
| `MorphOne` | 1 record |
| `MorphTo` | **skipped** |

### Insert strategy

Driver-aware:

- MySQL/MariaDB → `insertOrIgnore` (compiles to `INSERT IGNORE`)
- PostgreSQL → `insertOrIgnore` (compiles to `ON CONFLICT DO NOTHING`)
- SQLite → `insertOrIgnore` (`INSERT OR IGNORE`)
- Last resort: row-by-row with individual try/catch

---

## 5. OpenAPI spec loading

- **OpenAPI 3.x only** at v1. No 2.x/Swagger support.
- Source per named API entry: remote URL (fetched with configured headers) or local file path.
- Decoding: JSON first, YAML fallback (requires `symfony/yaml`), extension-aware.
- `version` in config is matched against `info.version` as a string prefix (`'3'` matches `'3.1.0'`). `null` accepts any version.

### `$ref` resolution

- Internal refs only (`#/components/...`). External file refs left as `{$unresolved_external_ref: '...'}` sentinel.
- Depth guard: `max_depth` (default 8) stops deep-but-not-circular chains.
- Cycle guard: resolution stack catches A → B → A. Emits `{$circular: '#/components/schemas/Foo'}` sentinel.
- `allOf` → merged (property union, required union).
- `oneOf` / `anyOf` → first concrete non-sentinel branch used.

---

## 6. Faker (API payload generation)

### Resolution priority per field

1. `enum` → `fake()->randomElement($enum)`
2. `format` → mapped to specific faker method (see below)
3. `example` in schema → used verbatim
4. Field name heuristics → only when `format` is absent and type is `string`
5. Generic for declared `type` with `minLength`/`maxLength`/`minimum`/`maximum` awareness

### Format map (partial — see `SchemaFaker::fakeByFormat`)

`date`, `date-time`, `time`, `email`, `uuid`, `uri`/`url`, `ipv4`, `ipv6`, `hostname`, `byte`, `binary`, `password`, `int32`, `int64`, `float`/`double`, `phone`, `color`, `currency`, `country`, `timezone`

### Heuristics (fire only when format absent)

60+ fragment → faker method mappings. Examples: `uuid` → `uuid()`, `email` → `safeEmail()`, `sku` → `SKU-####-???`, `price`/`amount` → `randomFloat(2)`, `slug` → `slug()`, `jwt` → fake JWT string, `latitude`/`longitude`, `barcode`/`ean`, etc. Ordered most-specific → least-specific.

### `--only-required` flag

Skips any property not listed in the schema's `required` array. Applies recursively.

### `siphon:payloads` command

```bash
php artisan siphon:payloads --api=payments
php artisan siphon:payloads --api=payments --only-required
php artisan siphon:payloads --api=payments --path=/orders --method=POST
php artisan siphon:payloads --api=payments --tag=Orders
php artisan siphon:payloads --api=payments --format=pretty-json --output=storage/fake/payments.json
```

Output per endpoint: parameters, request body, primary 2xx response body.

---

## 7. Rules-based workflow (the main v2 addition)

### The workflow

```
CAPTURE (intentional, one-shot)
  php artisan siphon:convert --api=payments --output=specforge/payments.php
  → OpenAPI spec → SchemaToRulesConverter → .php definition file
  → Commit to repo

DRIFT DETECTION (scheduled)
  php artisan siphon:smoke-test --definition=specforge/payments.php --api=payments
  → Loads definition file → fetches real API → Validator::make($response, $rules)
  → Non-zero exit on failure → CI / email / Slack

INBOUND GUARD (always-on)
  #[ValidateSpec(base_path('specforge/payments.php'), 'POST /orders')]
  → Merges 'request' rules into FormRequest; spec wins on conflict

OUTBOUND GUARD (explicit)
  app(OutboundValidator::class)->validate($response->json(), ...) 
  → Throws SpecValidationException or logs on drift
```

### Definition file format

Plain PHP file returning an array keyed by `"METHOD /path"`. Supports `{placeholders}`.

```php
<?php
return [
    '_meta' => [
        'source'        => 'https://api.payments.example.com/openapi.json',
        'generated_at'  => '2026-07-23T10:00:00+09:00',
        'http_base_url' => 'https://api.payments.example.com',
        'warnings'      => [...],
    ],

    'GET /orders' => [
        'rules' => [                          // validates the response body
            'data'            => 'required|array',
            'data.*.id'       => 'required|uuid',
            'data.*.status'   => 'required|string|in:pending,shipped',
            'total'           => 'required|integer|min:0',
        ],
        'messages' => [                       // optional custom messages
            'data.required' => 'Response must contain a data array.',
        ],
    ],

    'POST /orders' => [
        'request' => [                        // validates the inbound request (layer 3)
            'customer_id' => 'required|uuid',
            'items'       => 'required|array|min:1',
            'items.*.sku' => 'required|string',
        ],
        'rules' => [                          // validates the response body
            'id'         => 'required|uuid',
            'status'     => 'required|string|in:pending',
            'created_at' => 'required|date',
        ],
    ],
];
```

JSON format also supported (same shape, parsed instead of `require`'d). PHP preferred in production — opcache.

### `siphon:convert` command

```bash
php artisan siphon:convert --api=payments
php artisan siphon:convert --api=payments --output=specforge/payments.php
php artisan siphon:convert --api=payments --format=json
php artisan siphon:convert --api=payments --include-request   # also generate 'request' rules
php artisan siphon:convert --api=payments --tag=Orders        # filter by tag
php artisan siphon:convert --api=payments --force             # overwrite existing
```

### `siphon:smoke-test` command

```bash
php artisan siphon:smoke-test --definition=specforge/payments.php --api=payments
php artisan siphon:smoke-test --definition=specforge/payments.php --base-url=https://staging.api
php artisan siphon:smoke-test --definition=specforge/payments.php --method=GET --bail
```

Scheduler usage:

```php
$schedule->command('siphon:smoke-test --definition=specforge/payments.php --api=payments')
         ->hourly()
         ->emailOutputOnFailure('ops@example.com');
```

Exit code is non-zero on any failure.

### JSON Schema → Laravel rules conversion

**Mapping priority:**

1. `nullable` → prepend `'nullable'`
2. `enum` → `'in:a,b,c'`
3. `type: object` → recurse into `properties`, dot-prefix children
4. `type: array` → `'array'`, recurse into `items` with `.*` suffix
5. `type: string` → `format` mapped (see below), then `minLength`/`maxLength`/`pattern`
6. `type: integer` → `'integer'` + `min:`/`max:`
7. `type: number` → `'numeric'` + `min:`/`max:`
8. `type: boolean` → `'boolean'`
9. `allOf` → merge all sub-schemas
10. `oneOf`/`anyOf` → first concrete branch + `// TODO:` warning marker

**Format → Laravel rule:**

| Format | Rule |
|---|---|
| `email`, `idn-email` | `email` |
| `uuid` | `uuid` |
| `uri`, `url` | `url` |
| `ipv4` / `ipv6` | `ipv4` / `ipv6` |
| `date` | `date_format:Y-m-d` |
| `date-time` | `date` |
| `time` | `date_format:H:i:s` |
| `int32`, `int64` | `integer` |
| `float`, `double` | `numeric` |
| others | `string` (no native rule) |

**Unmappable constructs** (`oneOf`, `anyOf`, complex `allOf`, `$circular`, `$unresolved_external_ref`):

- Best-effort: resolve what can be resolved
- Emit `// TODO: <reason>` string as a rule value in the output file
- Add to `_meta.warnings` array at top of file
- These are **not valid Laravel rules** intentionally — they force a human review before the file is usable for that endpoint

---

## 8. Validator extension (layer 3)

### `#[ValidateSpec]` attribute

```php
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::TARGET_FUNCTION)]
final class ValidateSpec {
    public function __construct(
        public readonly string  $definitionPath,  // absolute path to .php definition file
        public readonly ?string $endpoint = null, // 'METHOD /path' — inferred from route if null
        public readonly bool    $throwOnFailure = true,
    ) {}
}
```

### Inbound validation (your own API)

- Attribute on a `FormRequest` class or controller method
- `SpecValidatorFactory` extends `Illuminate\Validation\Factory`, overrides `make()`
- On `make()`: walks the call stack via reflection to find `#[ValidateSpec]` on the active FormRequest class or controller method
- Loads the definition file, matches the endpoint, extracts `'request'` rules
- **Merges** with the caller's own rules — `array_merge($callerRules, $specRules)` so spec wins on conflict
- Falls through to standard Laravel behaviour if no attribute found, file missing, or endpoint not in definition

**Opt-in:** `config('siphon.enable_validator_extension', false)`. Registered via `app->extend('validator', ...)` in the service provider. Must be explicitly enabled.

### Outbound validation (3rd-party API responses)

```php
// Explicit
app(OutboundValidator::class)->validate(
    data:           $response->json(),
    definitionPath: base_path('specforge/payments.php'),
    method:         'GET',
    path:           '/orders',
    throwOnFailure: true,   // default; false = log-and-continue
);
```

- Matches path with `{placeholder}` regex against definition keys
- Wraps bare list responses in `['_root' => $data]` so dot-notation works
- `throwOnFailure: true` → throws `SpecValidationException`
- `throwOnFailure: false` → `Log::warning(...)` and continues

### `SpecValidationException`

```php
new SpecValidationException(endpoint: 'GET /orders', errors: [...]);
// message: "Siphon: response from [GET /orders] failed validation — <first 3 errors> (and N more)"
```

---

## 9. Live OpenAPI smoke test (`siphon:smoke`)

Separate from the rules-file workflow. Hits the real API and validates response *shape* against the OpenAPI spec directly (no definition file needed).

```bash
php artisan siphon:smoke --api=payments
php artisan siphon:smoke --api=payments --tag=Orders --only-required --bail
php artisan siphon:smoke --api=payments --method=GET --timeout=5
```

Assertions per endpoint:

1. Response is 2xx
2. Status code is one of the documented success codes
3. Required keys from the primary response schema are present in the body

---

## 10. Test generation (`siphon:generate-tests`)

Generates Pest or PHPUnit smoke test files from an OpenAPI spec. Groups endpoints by tag into one file per group.

```bash
php artisan siphon:generate-tests --api=payments
php artisan siphon:generate-tests --api=payments --framework=phpunit
php artisan siphon:generate-tests --api=payments --only-required --tag=Orders --dry-run --force
```

Output path: `config('siphon.test_output_path')` (default `tests/Siphon/`).  
Tests tagged `@group siphon` — keep them separate from unit test suite.  
Generated tests use `Illuminate\Support\Facades\Http` for requests.

---

## 11. Dependencies

```json
"require": {
    "php": "^8.2",
    "illuminate/console":  "^10|^11|^12",
    "illuminate/http":     "^10|^11|^12",
    "illuminate/support":  "^10|^11|^12",
    "fakerphp/faker":      "^1.23",
    "symfony/yaml":        "^6|^7"
},
"require-dev": {
    "pestphp/pest":         "^2|^3",
    "orchestra/testbench":  "^8|^9"
}
```

Note: `fakerphp/faker` and `symfony/yaml` are required even if only using the DB siphon feature. Acceptable at v1; can be moved to `suggest` in a later release if needed.

---

## 12. Artisan command summary

| Command | Description |
|---|---|
| `db:siphon` | Copy rows from remote DB into local (raw or relational mode) |
| `siphon:convert` | Convert OpenAPI spec to a Laravel rules definition file |
| `siphon:payloads` | Generate and display fake payloads from an OpenAPI spec |
| `siphon:smoke` | Live smoke test using OpenAPI spec directly (no definition file) |
| `siphon:smoke-test` | Scheduled smoke test using a definition file + Laravel Validator |
| `siphon:generate-tests` | Write Pest/PHPUnit test files from an OpenAPI spec |

---

## 13. Naming decisions

- Package name: `splitstack/laravel-siphon` (check packagist before publishing — `siphon` may be taken under a different vendor; fallbacks in order of preference: `trickle`, `rseed`, `dbpull`)
- Command prefix: `siphon:` for API commands, `db:siphon` for database (matches Laravel convention of `db:*` for database operations)
- Config key: `siphon`
- Definition files convention: `specforge/` directory in project root (name kept from early design; can be `siphon/` if preferred — just a convention, not enforced)

---

## 14. Out of scope for v1

- OpenAPI 2.x / Swagger support
- External `$ref` file resolution (cross-file refs left as unresolved sentinel)
- GraphQL SDL, AsyncAPI, gRPC / protobuf, RAML support (v2 candidates)
- `MorphTo` relationship support in DB siphon
- Per-column ordering in raw DB mode (bare `LIMIT`, no `ORDER BY`)
- `multipleOf` JSON Schema constraint (no Laravel equivalent, silently skipped with warning)
- Auto-detection of definition file format from extension in `SpecDefinition::loadFromFile` (currently PHP-only; JSON support planned)

---

## 15. Open questions for the coding agent

1. **Definition file caching** — should `SpecDefinition::loadFromFile` cache parsed results in memory (static property) to avoid repeated `require` calls within a single request? Probably yes for the validator extension path.

2. **`siphon:smoke-test` path params** — the runner currently substitutes remaining `{placeholders}` with `'1'`. Consider adding a `parameters` key per endpoint in the definition file to allow real values.

3. **Response wrapping** — bare list responses are wrapped as `['_root' => $data]`. This means rules for list endpoints must use `_root` as the prefix (e.g. `'_root' => 'required|array'`, `'_root.*.id' => 'required|uuid'`). The converter should handle this automatically when the primary response schema `type` is `array`.

4. **Service provider registration order** — `app->extend('validator', ...)` must run after the core `ValidationServiceProvider`. Confirm this holds across Laravel 10/11/12.

5. **Test suite separation** — decide whether `tests/Siphon/` generated tests should be a separate PHPUnit testsuite entry in `phpunit.xml` or just rely on `--group=siphon`. The README should give a concrete recommendation.
