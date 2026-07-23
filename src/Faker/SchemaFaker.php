<?php

declare(strict_types=1);

namespace Splitstack\Siphon\Faker;

use Faker\Factory;
use Faker\Generator;
use Illuminate\Support\Arr;

/**
 * Generates fake data from a resolved OpenAPI 3.x JSON Schema node.
 *
 * Resolution priority for a string field:
 *   1. schema 'format'  (date, date-time, email, uuid, uri, …)
 *   2. schema 'enum'    (pick random)
 *   3. schema 'example' (use verbatim)
 *   4. field name heuristics (only when type is 'string' and format absent)
 *   5. generic faker for the declared 'type'
 */
class SchemaFaker
{
    private Generator $faker;

    /** Field-name fragments → faker method closure */
    private array $heuristics;

    public function __construct(string $locale = 'en_US')
    {
        $this->faker      = Factory::create($locale);
        $this->heuristics = $this->buildHeuristics();
    }

    /**
     * Generate a fake value for $schema.
     *
     * @param  array<string, mixed>  $schema    Fully resolved schema node
     * @param  bool                  $onlyRequired  Skip optional properties
     * @param  string|null           $fieldName  Parent key name, used for heuristics
     */
    public function fake(array $schema, bool $onlyRequired = false, ?string $fieldName = null): mixed
    {
        // Sentinels from RefResolver — emit a recognisable placeholder
        if (isset($schema['$circular'])) {
            return ['$circular_ref' => $schema['$circular']];
        }

        if (isset($schema['$unresolved_external_ref'])) {
            return null;
        }

        // Nullable: 20% chance of null
        if (($schema['nullable'] ?? false) && $this->faker->boolean(20)) {
            return null;
        }

        // enum always wins over type
        if (! empty($schema['enum'])) {
            return $this->faker->randomElement($schema['enum']);
        }

        // Use the provided example verbatim when present and no type info
        if (isset($schema['example']) && ! isset($schema['type']) && ! isset($schema['properties'])) {
            return $schema['example'];
        }

        $type = $schema['type'] ?? $this->inferType($schema);

        return match ($type) {
            'object'  => $this->fakeObject($schema, $onlyRequired),
            'array'   => $this->fakeArray($schema, $onlyRequired, $fieldName),
            'string'  => $this->fakeString($schema, $fieldName),
            'integer',
            'number'  => $this->fakeNumber($schema, $type),
            'boolean' => $this->faker->boolean(),
            'null'    => null,
            default   => $schema['example'] ?? $this->faker->word(),
        };
    }

    // =========================================================================
    // Type handlers
    // =========================================================================

    private function fakeObject(array $schema, bool $onlyRequired): array
    {
        $properties = $schema['properties'] ?? [];
        $required   = $schema['required']   ?? [];
        $result     = [];

        foreach ($properties as $name => $propSchema) {
            if ($onlyRequired && ! in_array($name, $required, true)) {
                continue;
            }

            $result[$name] = $this->fake($propSchema, $onlyRequired, $name);
        }

        // additionalProperties: true / schema — generate a sample extra key
        if (isset($schema['additionalProperties']) && $schema['additionalProperties'] !== false) {
            $extraKey          = $this->faker->word();
            $extraSchema       = is_array($schema['additionalProperties'])
                ? $schema['additionalProperties']
                : ['type' => 'string'];
            $result[$extraKey] = $this->fake($extraSchema, $onlyRequired);
        }

        return $result;
    }

    private function fakeArray(array $schema, bool $onlyRequired, ?string $fieldName = null): array
    {
        $itemSchema = $schema['items'] ?? ['type' => 'string'];
        $minItems   = $schema['minItems'] ?? 1;
        $maxItems   = $schema['maxItems'] ?? max($minItems, 3);
        $count      = $this->faker->numberBetween($minItems, $maxItems);

        return array_map(
            fn () => $this->fake($itemSchema, $onlyRequired, $fieldName),
            array_fill(0, $count, null),
        );
    }

    private function fakeString(array $schema, ?string $fieldName): string
    {
        // 1. format
        if (isset($schema['format'])) {
            $fromFormat = $this->fakeByFormat($schema['format'], $schema);
            if ($fromFormat !== null) {
                return $fromFormat;
            }
        }

        // 2. example
        if (isset($schema['example'])) {
            return (string) $schema['example'];
        }

        // 3. heuristics on field name
        if ($fieldName !== null) {
            $fromHeuristic = $this->fakeByFieldName($fieldName);
            if ($fromHeuristic !== null) {
                return $fromHeuristic;
            }
        }

        // 4. minLength / maxLength aware generic
        $min = $schema['minLength'] ?? 3;
        $max = $schema['maxLength'] ?? 32;

        if ($max <= 10) {
            return substr($this->faker->lexify('??????????'), 0, $max);
        }

        return $this->faker->text(min($max, 200));
    }

    private function fakeNumber(array $schema, string $type): int|float
    {
        $min = $schema['minimum'] ?? ($schema['exclusiveMinimum'] ?? null);
        $max = $schema['maximum'] ?? ($schema['exclusiveMaximum'] ?? null);

        if ($type === 'integer') {
            return $this->faker->numberBetween(
                (int) ($min ?? 1),
                (int) ($max ?? 9999),
            );
        }

        return $this->faker->randomFloat(
            nbMaxDecimals: 2,
            min: (float) ($min ?? 0.01),
            max: (float) ($max ?? 9999.99),
        );
    }

    // =========================================================================
    // Format map
    // =========================================================================

    private function fakeByFormat(string $format, array $schema): ?string
    {
        return match ($format) {
            'date'              => $this->faker->date('Y-m-d'),
            'date-time'         => $this->faker->dateTime()->format('Y-m-d\TH:i:sP'),
            'time'              => $this->faker->time('H:i:s'),
            'duration'          => 'P' . $this->faker->numberBetween(1, 365) . 'D',
            'email'             => $this->faker->safeEmail(),
            'idn-email'         => $this->faker->safeEmail(),
            'hostname'          => $this->faker->domainName(),
            'idn-hostname'      => $this->faker->domainName(),
            'ipv4'              => $this->faker->ipv4(),
            'ipv6'              => $this->faker->ipv6(),
            'uri', 'url'        => $this->faker->url(),
            'uri-reference'     => '/' . $this->faker->slug(),
            'uri-template'      => '/resources/{id}',
            'uuid'              => $this->faker->uuid(),
            'password'          => $this->faker->password(minLength: 12),
            'byte'              => base64_encode($this->faker->binary(16)),
            'binary'            => $this->faker->binary(16),
            'int32'             => (string) $this->faker->numberBetween(0, PHP_INT_MAX >> 32),
            'int64'             => (string) $this->faker->numberBetween(0, PHP_INT_MAX),
            'float', 'double'   => (string) $this->faker->randomFloat(2),
            'json-pointer'      => '/foo/bar',
            'relative-json-pointer' => '0/foo',
            'regex'             => '[a-z]+',
            'phone'             => $this->faker->phoneNumber(),
            'color'             => $this->faker->hexColor(),
            'currency'          => $this->faker->currencyCode(),
            'country'           => $this->faker->countryCode(),
            'language'          => $this->faker->locale(),
            'timezone'          => $this->faker->timezone(),
            default             => null, // fall through to heuristics
        };
    }

    // =========================================================================
    // Field name heuristics
    // =========================================================================

    /**
     * Only fires when the schema 'format' is absent or unrecognised.
     *
     * Matching strategy (in priority order per token set):
     *   1. Concatenated tokens equal the fragment — handles camelCase compound
     *      words: "firstName" → tokens ["first","name"] → concat "firstname" matches.
     *   2. Any individual token equals the fragment — "user_email" → "email" matches.
     *   3. Any individual token starts with the fragment — handles plurals:
     *      "photoUrls" → tokens ["photo","urls"] → "urls" starts with "url".
     *
     * Tokenisation splits on _, -, space and camelCase/PascalCase boundaries,
     * then lowercases each part.  This avoids mid-word false positives that
     * the old str_contains(lower_name, fragment) approach produced.
     */
    private function fakeByFieldName(string $name): ?string
    {
        $tokens = $this->tokenize($name);
        $concat = implode('', $tokens);

        foreach ($this->heuristics as $fragment => $closure) {
            if ($concat === $fragment) {
                return $closure();
            }

            foreach ($tokens as $token) {
                if ($token === $fragment || str_starts_with($token, $fragment)) {
                    return $closure();
                }
            }
        }

        return null;
    }

    /**
     * Splits a field name into lowercase word tokens.
     *
     * "photoUrls"      → ["photo", "urls"]
     * "first_name"     → ["first", "name"]
     * "X-Request-ID"   → ["x", "request", "id"]
     * "firstName"      → ["first", "name"]
     * "HTTPSUrl"       → ["https", "url"]   (consecutive caps treated as one word)
     */
    private function tokenize(string $name): array
    {
        // Split on explicit separators
        $parts = preg_split('/[_\-\s]+/', $name, -1, PREG_SPLIT_NO_EMPTY);

        $tokens = [];
        foreach ($parts as $part) {
            // Split camelCase / PascalCase: lowercase→uppercase boundary
            // Also handles runs of uppercase (acronyms): "HTTPSUrl" → ["HTTPS","Url"]
            $words = preg_split(
                '/(?<=[a-z])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/',
                $part,
                -1,
                PREG_SPLIT_NO_EMPTY,
            );

            foreach ($words as $word) {
                $lower = strtolower($word);
                if ($lower !== '') {
                    $tokens[] = $lower;
                }
            }
        }

        return $tokens;
    }

    /**
     * Map of lowercased name fragment => closure returning a fake string.
     * Ordered from most specific to least specific.
     */
    private function buildHeuristics(): array
    {
        $f = $this->faker;

        return [
            // Identity
            'uuid'        => fn () => $f->uuid(),
            'ulid'        => fn () => strtoupper($f->bothify('01??????????????????????????')),
            'slug'        => fn () => $f->slug(),
            'token'       => fn () => $f->sha256(),
            'secret'      => fn () => $f->sha256(),
            'hash'        => fn () => $f->sha256(),
            'checksum'    => fn () => $f->md5(),
            'fingerprint' => fn () => $f->md5(),

            // Contact
            'email'       => fn () => $f->safeEmail(),
            'phone'       => fn () => $f->phoneNumber(),
            'mobile'      => fn () => $f->phoneNumber(),
            'fax'         => fn () => $f->phoneNumber(),

            // Person
            'firstname'   => fn () => $f->firstName(),
            'lastname'    => fn () => $f->lastName(),
            'username'    => fn () => $f->userName(),
            'nickname'    => fn () => $f->userName(),
            'fullname'    => fn () => $f->name(),
            'name'        => fn () => $f->name(),

            // Location
            'street'      => fn () => $f->streetAddress(),
            'address'     => fn () => $f->address(),
            'city'        => fn () => $f->city(),
            'state'       => fn () => $f->state(),
            'country'     => fn () => $f->countryCode(),
            'postcode'    => fn () => $f->postcode(),
            'zipcode'     => fn () => $f->postcode(),
            'zip'         => fn () => $f->postcode(),
            'latitude'    => fn () => (string) $f->latitude(),
            'longitude'   => fn () => (string) $f->longitude(),
            'timezone'    => fn () => $f->timezone(),

            // Commerce
            'sku'         => fn () => strtoupper($f->bothify('SKU-####-???')),
            'barcode'     => fn () => $f->ean13(),
            'ean'         => fn () => $f->ean13(),
            'isbn'        => fn () => $f->isbn13(),
            'price'       => fn () => (string) $f->randomFloat(2, 0.01, 9999.99),
            'amount'      => fn () => (string) $f->randomFloat(2, 0.01, 9999.99),
            'currency'    => fn () => $f->currencyCode(),
            'tax'         => fn () => (string) $f->randomFloat(2, 0, 100),
            'discount'    => fn () => (string) $f->randomFloat(2, 0, 100),

            // Date / time
            'date'        => fn () => $f->date('Y-m-d'),
            'time'        => fn () => $f->time('H:i:s'),
            'timestamp'   => fn () => (string) $f->unixTime(),
            'year'        => fn () => (string) $f->year(),
            'month'       => fn () => (string) $f->month(),
            'day'         => fn () => (string) $f->dayOfMonth(),

            // Network / web
            'url'         => fn () => $f->url(),
            'uri'         => fn () => $f->url(),
            'link'        => fn () => $f->url(),
            'domain'      => fn () => $f->domainName(),
            'hostname'    => fn () => $f->domainName(),
            'host'        => fn () => $f->domainName(),
            'ip'          => fn () => $f->ipv4(),
            'mac'         => fn () => $f->macAddress(),
            'useragent'   => fn () => $f->userAgent(),

            // Auth
            'password'    => fn () => $f->password(12),
            'apikey'      => fn () => $f->sha256(),
            'jwt'         => fn () => 'eyJhbGciOiJIUzI1NiJ9.' . base64_encode('{}') . '.' . $f->sha1(),

            // Media
            'image'       => fn () => $f->imageUrl(),
            'avatar'      => fn () => $f->imageUrl(128, 128),
            'thumbnail'   => fn () => $f->imageUrl(64, 64),
            'photo'       => fn () => $f->imageUrl(),
            'mime'        => fn () => $f->mimeType(),
            'filename'    => fn () => $f->fileName(),
            'extension'   => fn () => $f->fileExtension(),

            // Generic text (least specific — must come last)
            'description' => fn () => $f->sentence(),
            'summary'     => fn () => $f->sentence(),
            'comment'     => fn () => $f->sentence(),
            'note'        => fn () => $f->sentence(),
            'title'       => fn () => $f->sentence(4),
            'label'       => fn () => $f->words(2, true),
            'tag'         => fn () => $f->word(),
            'category'    => fn () => $f->word(),
            'type'        => fn () => $f->word(),
            'status'      => fn () => $f->randomElement(['active', 'inactive', 'pending']),
            'color'       => fn () => $f->hexColor(),
            'locale'      => fn () => $f->locale(),
            'lang'        => fn () => $f->languageCode(),
        ];
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Infer a type when the schema has no explicit 'type' key.
     */
    private function inferType(array $schema): string
    {
        if (isset($schema['properties'])) {
            return 'object';
        }

        if (isset($schema['items'])) {
            return 'array';
        }

        if (isset($schema['format'])) {
            // Numeric formats
            if (in_array($schema['format'], ['int32', 'int64'], true)) {
                return 'integer';
            }

            if (in_array($schema['format'], ['float', 'double'], true)) {
                return 'number';
            }

            return 'string';
        }

        return 'string';
    }
}
