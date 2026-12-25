<?php

use App\Http\Controllers\Admin\DatabaseWorkshopSamplesController;
use App\Http\Requests\Admin\GenerateDatabaseWorkshopSamplesRequest;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

uses(TestCase::class);

/**
 * Resolve and validate the FormRequest through Laravel's real FormRequestServiceProvider pipeline,
 * backed by an in-memory user resolver on the auth manager and without HTTP middleware or database queries.
 */
function resolveWorkshopSamplesRequest(array $payload, bool $authenticated = true): GenerateDatabaseWorkshopSamplesRequest
{
    app('auth')->resolveUsersUsing(
        static fn (?string $guard = null): ?User => $authenticated ? new User : null,
    );

    $base = Request::create(
        '/api/admin/teaching-tools/database-workshop/samples',
        'POST',
        $payload,
        [],
        [],
        ['HTTP_ACCEPT' => 'application/json'],
    );
    app()->instance('request', $base);

    return app()->make(GenerateDatabaseWorkshopSamplesRequest::class);
}

/**
 * @return array<string, array<int, string>>
 */
function workshopSamplesValidationErrors(array $payload): array
{
    try {
        resolveWorkshopSamplesRequest($payload);

        return [];
    } catch (ValidationException $exception) {
        return $exception->errors();
    }
}

function generateWorkshopSamples(array $profiles, int $count = 3, string $locale = 'de_DE'): array
{
    $request = resolveWorkshopSamplesRequest([
        'count' => $count,
        'locale' => $locale,
        'profiles' => $profiles,
    ]);

    $response = (new DatabaseWorkshopSamplesController)($request);

    expect($response)->toBeInstanceOf(JsonResponse::class)
        ->and($response->getStatusCode())->toBe(200);

    $data = $response->getData(true);
    expect(array_keys($data))->toBe(['rows']);

    return $data['rows'];
}

beforeEach(function () {
    $this->executedQueries = 0;
    DB::listen(function () {
        $this->executedQueries++;
    });
});

afterEach(function () {
    expect($this->executedQueries)->toBe(0);
});

it('registers the named POST route with the required teaching middleware stack', function () {
    $route = Route::getRoutes()->getByName('admin.teaching-tools.database-workshop.samples');

    expect($route)->not->toBeNull()
        ->and($route->uri())->toBe('api/admin/teaching-tools/database-workshop/samples')
        ->and($route->methods())->toBe(['POST'])
        ->and($route->getActionName())->toBe(DatabaseWorkshopSamplesController::class);

    $middleware = $route->gatherMiddleware();
    foreach ([
        'auth:sanctum',
        'students-timetables-impersonation',
        'api-allowed:scope:teaching_access',
        'tool-licensed:Lehrertool,auth,scope:teaching_access',
        'throttle:15,1',
    ] as $required) {
        expect($middleware)->toContain($required);
    }
});

it('refuses anonymous callers in the form request authorization', function () {
    resolveWorkshopSamplesRequest([
        'count' => 1,
        'locale' => 'de_DE',
        'profiles' => [['kind' => 'first_name']],
    ], authenticated: false);
})->throws(AuthorizationException::class);

it('accepts every allowlisted profile kind and returns string cells', function () {
    $profiles = array_map(static fn (string $kind): array => ['kind' => $kind], GenerateDatabaseWorkshopSamplesRequest::KINDS);
    $rows = generateWorkshopSamples($profiles, 2);

    expect(GenerateDatabaseWorkshopSamplesRequest::KINDS)->toHaveCount(18)
        ->and($rows)->toHaveCount(2);

    foreach ($rows as $row) {
        expect($row)->toHaveCount(18);
        foreach ($row as $cell) {
            expect($cell)->toBeString();
        }
    }
});

it('rejects non-allowlisted profile kinds', function (string $kind) {
    $errors = workshopSamplesValidationErrors([
        'count' => 1,
        'locale' => 'de_DE',
        'profiles' => [['kind' => $kind]],
    ]);

    expect($errors)->toHaveKey('profiles.0.kind');
})->with([
    'phone number not in allowlist' => 'phone_number',
    'table id' => 'id',
    'sql payload as kind' => 'DROP TABLE users',
    'long kind over 240 chars' => str_repeat('a', 241),
    'locale-specific uuid not allowed' => 'uuid',
    'empty string' => '',
]);

it('rejects non-string kind values', function () {
    $errors = workshopSamplesValidationErrors([
        'count' => 1,
        'locale' => 'de_DE',
        'profiles' => [['kind' => ['first_name']]],
    ]);

    expect($errors)->toHaveKey('profiles.0.kind');
});

it('rejects unknown keys on profile rows and on the top-level payload', function (array $payload, string $expectedErrorKey) {
    $errors = workshopSamplesValidationErrors($payload);

    expect($errors)->toHaveKey($expectedErrorKey);
})->with([
    'profile table key' => [
        ['count' => 1, 'locale' => 'de_DE', 'profiles' => [['kind' => 'first_name', 'table' => 'users']]],
        'profiles.0',
    ],
    'profile sql key' => [
        ['count' => 1, 'locale' => 'de_DE', 'profiles' => [['kind' => 'first_name', 'sql' => 'SELECT 1']]],
        'profiles.0',
    ],
    'profile local file key' => [
        ['count' => 1, 'locale' => 'de_DE', 'profiles' => [['kind' => 'first_name', 'path' => 'C:/temp/x.sql']]],
        'profiles.0',
    ],
    'top-level table key' => [
        ['count' => 1, 'locale' => 'de_DE', 'table' => 'users', 'profiles' => [['kind' => 'first_name']]],
        'payload',
    ],
    'top-level sql key' => [
        ['count' => 1, 'locale' => 'de_DE', 'sql' => 'SELECT * FROM users', 'profiles' => [['kind' => 'first_name']]],
        'payload',
    ],
]);

it('validates count, locale and profile list bounds', function (array $override, string $expectedKey) {
    $payload = [
        'count' => 1,
        'locale' => 'de_DE',
        'profiles' => [['kind' => 'first_name']],
    ];
    foreach ($override as $key => $value) {
        if ($value === '__OMIT__') {
            unset($payload[$key]);
        } else {
            $payload[$key] = $value;
        }
    }

    expect(workshopSamplesValidationErrors($payload))->toHaveKey($expectedKey);
})->with([
    'count zero' => [['count' => 0], 'count'],
    'count over 100' => [['count' => 101], 'count'],
    'missing count' => [['count' => '__OMIT__'], 'count'],
    'unsupported locale' => [['locale' => 'fr_FR'], 'locale'],
    'locale injection string' => [['locale' => 'de_DE/../../etc'], 'locale'],
    'empty profiles' => [['profiles' => []], 'profiles'],
    '65 profiles' => [['profiles' => array_fill(0, 65, ['kind' => 'word'])], 'profiles'],
    'non-list profiles map' => [['profiles' => ['a' => ['kind' => 'word']]], 'profiles'],
    'scalar profile row' => [['profiles' => ['first_name']], 'profiles.0'],
]);

it('validates min and max bounds and min less than or equal to max', function (array $profile, bool $shouldPass) {
    $errors = workshopSamplesValidationErrors([
        'count' => 1,
        'locale' => 'de_DE',
        'profiles' => [$profile],
    ]);

    expect($errors === [])->toBe($shouldPass);
})->with([
    'integer min above max' => [['kind' => 'integer', 'min' => 50, 'max' => 10], false],
    'equal min and max allowed' => [['kind' => 'integer', 'min' => 10, 'max' => 10], true],
    'negative bounds' => [['kind' => 'integer', 'min' => -200, 'max' => -100], true],
    'min below signed 32-bit bound' => [['kind' => 'integer', 'min' => -2147483648], false],
    'max above signed 32-bit bound' => [['kind' => 'decimal', 'max' => 2147483648], false],
    'lower signed bound accepted' => [['kind' => 'integer', 'min' => -2147483647, 'max' => -2147483647], true],
    'upper signed bound accepted' => [['kind' => 'integer', 'min' => 2147483647, 'max' => 2147483647], true],
    'decimal fractional min rejected' => [['kind' => 'decimal', 'min' => 1.5], false],
    'decimal bounds accepted' => [['kind' => 'decimal', 'min' => -5, 'max' => 5], true],
    'year bounds accepted' => [['kind' => 'year', 'min' => 1990, 'max' => 1995], true],
    'year min above max rejected' => [['kind' => 'year', 'min' => 2020, 'max' => 2010], false],
    'nullable min and max allowed' => [['kind' => 'integer', 'min' => null, 'max' => null], true],
    'single min below default max allowed' => [['kind' => 'integer', 'min' => 50], true],
    'single min above default max rejected' => [['kind' => 'integer', 'min' => 5000], false],
    'min on text profile rejected' => [['kind' => 'first_name', 'min' => 1], false],
    'max on text profile rejected' => [['kind' => 'email', 'max' => 10], false],
    'limit zero rejected' => [['kind' => 'word', 'limit' => 0], false],
    'limit null accepted' => [['kind' => 'word', 'limit' => null], true],
]);

it('returns rows in requested profile order with count and string cells', function () {
    $rows = generateWorkshopSamples([
        ['kind' => 'integer', 'min' => 7, 'max' => 7],
        ['kind' => 'email'],
        ['kind' => 'integer', 'min' => 42, 'max' => 42],
    ], 5, 'en_US');

    expect($rows)->toHaveCount(5);

    foreach ($rows as $row) {
        expect($row)->toHaveCount(3)
            ->and($row[0])->toBe('7')
            ->and($row[2])->toBe('42')
            ->and($row[1])->toBeString()
            ->and(str_ends_with($row[1], '@example.com') || str_ends_with($row[1], '@example.org') || str_ends_with($row[1], '@example.net'))->toBeTrue();
    }
});

it('generates entry-compatible values with safe emails, bounded numbers, dates and hex', function () {
    $rows = generateWorkshopSamples([
        ['kind' => 'email'],
        ['kind' => 'integer', 'min' => -50, 'max' => -10],
        ['kind' => 'integer'],
        ['kind' => 'decimal', 'min' => 1, 'max' => 2],
        ['kind' => 'boolean'],
        ['kind' => 'date'],
        ['kind' => 'time'],
        ['kind' => 'datetime'],
        ['kind' => 'year', 'min' => 2015, 'max' => 2018],
        ['kind' => 'hex'],
    ], 40, 'en_US');

    $today = date('Y-m-d');

    foreach ($rows as $row) {
        $emailParts = explode('@', $row[0]);
        expect($emailParts)->toHaveCount(2)
            ->and(in_array($emailParts[1] ?? '', ['example.com', 'example.org', 'example.net'], true))->toBeTrue();

        $intRange = (int) $row[1];
        expect($row[1])->toBe((string) $intRange)->and($intRange)->toBeGreaterThanOrEqual(-50)->toBeLessThanOrEqual(-10);

        $defaultInt = (int) $row[2];
        expect($row[2])->toBe((string) $defaultInt)->and($defaultInt)->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(1000);

        expect($row[3])->toMatch('/^\d+\.\d{2}$/');
        expect((float) $row[3])->toBeGreaterThanOrEqual(1.0)->toBeLessThanOrEqual(2.0);

        expect(in_array($row[4], ['0', '1'], true))->toBeTrue();

        expect($row[5])->toMatch('/^\d{4}-\d{2}-\d{2}$/');
        expect($row[5] >= '2000-01-01' && $row[5] <= $today)->toBeTrue();

        expect($row[6])->toMatch('/^\d{2}:\d{2}:\d{2}$/');

        expect($row[7])->toMatch('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/');
        expect($row[7] >= '2000-01-01 00:00:00' && $row[7] <= date('Y-m-d H:i:s'))->toBeTrue();

        $year = (int) $row[8];
        expect($row[8])->toBe((string) $year)->and($year)->toBeGreaterThanOrEqual(2015)->toBeLessThanOrEqual(2018);

        expect($row[9])->toMatch('/^[0-9a-f]{8}$/');
    }
});

it('uses the requested locale for localized formats', function () {
    $germanRows = generateWorkshopSamples([['kind' => 'postcode'], ['kind' => 'city']], 40, 'de_DE');
    $austrianRows = generateWorkshopSamples([['kind' => 'postcode'], ['kind' => 'city']], 5, 'de_AT');
    $englishRows = generateWorkshopSamples([['kind' => 'postcode']], 40, 'en_US');

    foreach ($germanRows as $row) {
        expect($row[0])->toMatch('/^\d{5}$/');
    }

    foreach ($austrianRows as $row) {
        expect($row[0])->toMatch('/^[1-9]\d{3}$/')
            ->and($row[1])->not->toBeEmpty();
    }

    foreach ($englishRows as $row) {
        expect($row[0])->toMatch('/^\d{5}(-\d{4})?$/');
    }
});

it('shortens values with mb_substr to strict multibyte-safe character limits', function () {
    $rows = generateWorkshopSamples([
        ['kind' => 'first_name', 'limit' => 3],
        ['kind' => 'sentence', 'limit' => 12],
        ['kind' => 'name', 'limit' => 1],
    ], 30, 'de_DE');

    foreach ($rows as $row) {
        expect(mb_strlen($row[0], 'UTF-8'))->toBeLessThanOrEqual(3)
            ->and(mb_strlen($row[1], 'UTF-8'))->toBeLessThanOrEqual(12)
            ->and(mb_strlen($row[2], 'UTF-8'))->toBeLessThanOrEqual(1);
    }
});
