<?php

use App\Http\Middleware\ToolLicensed;
use App\Models\User;
use App\Services\Teaching\DatabaseLabPilot;
use Illuminate\Database\Eloquent\Collection;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    config([
        'schooltool.database_lab_pilot.admin_user_id' => '42',
        'schooltool.database_lab_pilot.phpmyadmin_url' => 'https://exercise.example.test/phpmyadmin/',
    ]);

    $this->withoutMiddleware(ToolLicensed::class);
});

function databaseLabPilotAccount(int $id, string $role): User
{
    $user = (new User)->forceFill(['id' => $id, 'is_active' => true]);
    $user->setRelation('roles', new Collection([new Role(['name' => $role, 'guard_name' => 'web'])]));

    return $user;
}

test('requires a browser login for the exercise', function (): void {
    $this->getJson(route('admin.teaching-tools.database-lab-pilot'))->assertUnauthorized();
});

test('takes the pilot admin to the configured tool with a private redirect', function (): void {
    $this->actingAs(databaseLabPilotAccount(42, 'admin'), 'web')
        ->get(route('admin.teaching-tools.database-lab-pilot', ['url' => 'https://other.example.test/']))
        ->assertRedirect('https://exercise.example.test/phpmyadmin/')
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
});

test('denies access to other accounts and to non-admin roles', function (int $id, string $role): void {
    $this->actingAs(databaseLabPilotAccount($id, $role), 'web')
        ->get(route('admin.teaching-tools.database-lab-pilot'))
        ->assertNotFound();
})->with([
    'other admin' => [43, 'admin'],
    'matching account with teacher role' => [42, 'teacher'],
]);

test('disables the pilot when the destination is missing or not a clean HTTPS URL', function (?string $url): void {
    config(['schooltool.database_lab_pilot.phpmyadmin_url' => $url]);

    $this->actingAs(databaseLabPilotAccount(42, 'admin'), 'web')
        ->get(route('admin.teaching-tools.database-lab-pilot'))
        ->assertNotFound();
})->with([
    'not configured' => [null],
    'HTTP' => ['http://exercise.example.test/phpmyadmin/'],
    'login in URL' => ['https://demo@exercise.example.test/phpmyadmin/'],
    'query in URL' => ['https://exercise.example.test/phpmyadmin/?db=demo'],
]);

test('disables the pilot during impersonation', function (): void {
    expect(app(DatabaseLabPilot::class)->destinationFor(databaseLabPilotAccount(42, 'admin'), true))->toBeNull();
});
