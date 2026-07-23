<?php

declare(strict_types=1);

use Splitstack\Siphon\Faker\PayloadGenerator;
use Splitstack\Siphon\Faker\SchemaFaker;
use Splitstack\Siphon\OpenApi\EndpointExtractor;
use Splitstack\Siphon\OpenApi\RefResolver;

// ─────────────────────────────────────────────────────────────────────────────
// Helpers
// ─────────────────────────────────────────────────────────────────────────────

function fixtureSpec(): array
{
    return json_decode(file_get_contents(__DIR__ . '/Fixtures/petstore.json'), true);
}

function fixtureEndpoints(): array
{
    $endpoints = (new EndpointExtractor())->extract(fixtureSpec());

    // keyed by "METHOD /path" for easy lookup
    $map = [];
    foreach ($endpoints as $ep) {
        $map[$ep->method . ' ' . $ep->path] = $ep;
    }
    return $map;
}

function makeGenerator(): PayloadGenerator
{
    $spec = fixtureSpec();
    return new PayloadGenerator(new SchemaFaker(), new RefResolver(8), $spec);
}

// ─────────────────────────────────────────────────────────────────────────────
// SchemaFaker — primitive types
// ─────────────────────────────────────────────────────────────────────────────

describe('SchemaFaker primitive types', function () {
    beforeEach(fn () => $this->faker = new SchemaFaker());

    it('returns a string for type:string',  fn () => expect($this->faker->fake(['type' => 'string']))->toBeString());
    it('returns an int for type:integer',   fn () => expect($this->faker->fake(['type' => 'integer']))->toBeInt());
    it('returns a float for type:number',   fn () => expect($this->faker->fake(['type' => 'number']))->toBeFloat());
    it('returns a bool for type:boolean',   fn () => expect($this->faker->fake(['type' => 'boolean']))->toBeBool());

    it('returns a non-empty array for type:array', function () {
        $value = $this->faker->fake(['type' => 'array', 'items' => ['type' => 'string']]);
        expect($value)->toBeArray()->not->toBeEmpty();
    });

    it('returns an array (object) for type:object with properties', function () {
        $value = $this->faker->fake([
            'type'       => 'object',
            'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string']],
        ]);
        expect($value)->toBeArray()->toHaveKeys(['id', 'name']);
    });
});

// ─────────────────────────────────────────────────────────────────────────────
// SchemaFaker — format handling
// ─────────────────────────────────────────────────────────────────────────────

describe('SchemaFaker format handling', function () {
    beforeEach(fn () => $this->faker = new SchemaFaker());

    it('generates a valid email for format:email', function () {
        $value = $this->faker->fake(['type' => 'string', 'format' => 'email']);
        expect($value)->toBeString()->toContain('@');
    });

    it('generates a UUID for format:uuid', function () {
        $value = $this->faker->fake(['type' => 'string', 'format' => 'uuid']);
        expect($value)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i');
    });

    it('generates a date string for format:date', function () {
        $value = $this->faker->fake(['type' => 'string', 'format' => 'date']);
        expect($value)->toMatch('/^\d{4}-\d{2}-\d{2}$/');
    });

    it('generates an ISO 8601 string for format:date-time', function () {
        $value = $this->faker->fake(['type' => 'string', 'format' => 'date-time']);
        expect((bool) strtotime($value))->toBeTrue();
    });

    it('generates a URL for format:uri', function () {
        $value = $this->faker->fake(['type' => 'string', 'format' => 'uri']);
        expect(filter_var($value, FILTER_VALIDATE_URL))->not->toBeFalse();
    });

    it('generates a valid IPv4 address for format:ipv4', function () {
        $value = $this->faker->fake(['type' => 'string', 'format' => 'ipv4']);
        expect(filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))->not->toBeFalse();
    });
});

// ─────────────────────────────────────────────────────────────────────────────
// SchemaFaker — enum and heuristics
// ─────────────────────────────────────────────────────────────────────────────

describe('SchemaFaker enum and heuristics', function () {
    beforeEach(fn () => $this->faker = new SchemaFaker());

    it('picks a value from enum', function () {
        $enum  = ['available', 'pending', 'sold'];
        $value = $this->faker->fake(['type' => 'string', 'enum' => $enum]);
        expect($value)->toBeIn($enum);
    });

    it('prioritises enum over type and format', function () {
        $enum  = ['A', 'B', 'C'];
        $value = $this->faker->fake(['type' => 'string', 'format' => 'email', 'enum' => $enum]);
        expect($value)->toBeIn($enum);
    });

    // ── heuristic matching ────────────────────────────────────────────────────

    it('matches exact field name "email"', function () {
        expect($this->faker->fake(['type' => 'string'], false, 'email'))->toContain('@');
    });

    it('matches snake_case suffix: "user_email"', function () {
        expect($this->faker->fake(['type' => 'string'], false, 'user_email'))->toContain('@');
    });

    it('matches camelCase suffix: "userEmail"', function () {
        expect($this->faker->fake(['type' => 'string'], false, 'userEmail'))->toContain('@');
    });

    it('matches camelCase compound: "firstName" → firstname heuristic', function () {
        // Concatenated tokens "firstname" should match the firstname fragment,
        // not the more-generic "name" fragment.
        $value = $this->faker->fake(['type' => 'string'], false, 'firstName');
        // A first name should not contain spaces (unlike faker->name() which includes surname)
        expect($value)->toBeString()->not->toContain(' ');
    });

    it('matches URL in snake_case: "avatar_url"', function () {
        $value = $this->faker->fake(['type' => 'string'], false, 'avatar_url');
        expect(filter_var($value, FILTER_VALIDATE_URL))->not->toBeFalse();
    });

    it('matches plural array field name: "photoUrls" items are URLs', function () {
        // fakeArray() now forwards fieldName to each item, so the url heuristic fires
        // on the individual string items via the "urls" token starting with "url".
        $value = $this->faker->fake(
            ['type' => 'array', 'items' => ['type' => 'string']],
            false,
            'photoUrls',
        );
        expect($value)->toBeArray()->not->toBeEmpty();
        expect(filter_var($value[0], FILTER_VALIDATE_URL))->not->toBeFalse();
    });

    it('matches plural field name: "emailAddresses" items contain @', function () {
        $value = $this->faker->fake(
            ['type' => 'array', 'items' => ['type' => 'string']],
            false,
            'emailAddresses',
        );
        expect($value[0])->toContain('@');
    });
});

// ─────────────────────────────────────────────────────────────────────────────
// SchemaFaker — onlyRequired
// ─────────────────────────────────────────────────────────────────────────────

describe('SchemaFaker onlyRequired', function () {
    beforeEach(fn () => $this->faker = new SchemaFaker());

    it('includes all properties when onlyRequired is false', function () {
        $value = $this->faker->fake([
            'type'       => 'object',
            'required'   => ['id'],
            'properties' => ['id' => ['type' => 'integer'], 'note' => ['type' => 'string']],
        ], false);

        expect($value)->toHaveKeys(['id', 'note']);
    });

    it('omits optional properties when onlyRequired is true', function () {
        $value = $this->faker->fake([
            'type'       => 'object',
            'required'   => ['id'],
            'properties' => ['id' => ['type' => 'integer'], 'note' => ['type' => 'string']],
        ], true);

        expect($value)->toHaveKey('id')->not->toHaveKey('note');
    });
});

// ─────────────────────────────────────────────────────────────────────────────
// PayloadGenerator — structure and content against the local fixture
// ─────────────────────────────────────────────────────────────────────────────

describe('PayloadGenerator with petstore fixture', function () {
    beforeEach(function () {
        $this->gen       = makeGenerator();
        $this->endpoints = fixtureEndpoints();
    });

    it('returns the three top-level keys for every endpoint', function () {
        $payload = $this->gen->generate($this->endpoints['GET /pet']);
        expect($payload)->toHaveKeys(['request', 'response', 'parameters']);
    });

    it('returns request=null for a GET endpoint with no request body', function () {
        $payload = $this->gen->generate($this->endpoints['GET /pet']);
        expect($payload['request'])->toBeNull();
    });

    it('generates a path parameter for GET /pet/{petId}', function () {
        $payload = $this->gen->generate($this->endpoints['GET /pet/{petId}']);
        expect($payload['parameters'])->toHaveKey('petId');
        expect($payload['parameters']['petId'])->toBeInt();
    });

    it('generates a request body for POST /pet', function () {
        $payload = $this->gen->generate($this->endpoints['POST /pet']);
        expect($payload['request'])->toBeArray()->toHaveKey('name');
        expect($payload['request']['name'])->toBeString();
    });

    it('generates a response body for GET /pet/{petId}', function () {
        $payload = $this->gen->generate($this->endpoints['GET /pet/{petId}']);
        expect($payload['response'])->toBeArray()->toHaveKeys(['id', 'name']);
    });

    it('omits optional request fields when onlyRequired is true', function () {
        // POST /pet: required=[name], optional=[status]
        $payload = $this->gen->generate($this->endpoints['POST /pet'], onlyRequired: true);
        expect($payload['request'])->toHaveKey('name')->not->toHaveKey('status');
    });

    it('includes optional request fields when onlyRequired is false', function () {
        $payload = $this->gen->generate($this->endpoints['POST /pet'], onlyRequired: false);
        expect($payload['request'])->toHaveKeys(['name', 'status']);
    });

    it('generates a status value from the enum for POST /pet', function () {
        $payload = $this->gen->generate($this->endpoints['POST /pet']);
        expect($payload['request']['status'])->toBeIn(['available', 'pending', 'sold']);
    });
});
