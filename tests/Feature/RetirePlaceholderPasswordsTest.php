<?php

use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->manifest = storage_path('app/private/'.Str::uuid().'.json');
    $this->proof = fn (User $user): array => [
        'user_id' => $user->id,
        'password_hash_sha256' => hash('sha256', $user->password),
    ];
});

afterEach(function () {
    if (isset($this->manifest) && is_file($this->manifest)) {
        unlink($this->manifest);
    }
});

it('previews without changes and retires only school scoped, still matching credentials', function () {
    $school = School::factory()->create();
    $affected = User::factory()->create(['school_id' => $school->id, 'is_active' => true]);
    $changed = User::factory()->create(['school_id' => $school->id]);
    $untargeted = User::factory()->create(['school_id' => $school->id]);
    $outside = User::factory()->create(['school_id' => School::factory()->create()->id]);
    $alreadyRetired = User::factory()->create(['school_id' => $school->id]);
    file_put_contents($this->manifest, json_encode([
        'school_id' => $school->id,
        'accounts' => array_map($this->proof, [$affected, $changed, $outside, $alreadyRetired]),
    ], JSON_THROW_ON_ERROR));
    $changed->forceFill(['password' => Hash::make(Str::password(24))])->save();
    $alreadyRetired->forceFill(['password' => null])->save();

    $args = ['manifest' => $this->manifest];
    expect(Artisan::call('users:retire-placeholder-passwords', $args))->toBe(0);
    $preview = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($preview)->toMatchArray(['matched' => 1, 'already_without_password' => 1, 'unconfirmed' => 2, 'retired' => 0])
        ->and($affected->fresh()->password)->toBe($affected->password);

    expect(Artisan::call('users:retire-placeholder-passwords', $args + ['--apply' => true, '--expected' => $preview['digest']]))->toBe(0);
    expect(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['retired'])->toBe(1)
        ->and($affected->fresh()->password)->toBeNull()
        ->and((bool) $affected->fresh()->is_active)->toBeTrue()
        ->and($changed->fresh()->password)->toBe($changed->password)
        ->and($untargeted->fresh()->password)->toBe($untargeted->password)
        ->and($outside->fresh()->password)->toBe($outside->password)
        ->and($alreadyRetired->fresh()->password)->toBeNull();
});

it('rejects applying an outdated preview after a credential was changed', function () {
    $school = School::factory()->create();
    $unchanged = User::factory()->create(['school_id' => $school->id]);
    $changed = User::factory()->create(['school_id' => $school->id]);
    file_put_contents($this->manifest, json_encode([
        'school_id' => $school->id,
        'accounts' => array_map($this->proof, [$unchanged, $changed]),
    ], JSON_THROW_ON_ERROR));
    $args = ['manifest' => $this->manifest];

    expect(Artisan::call('users:retire-placeholder-passwords', $args))->toBe(0);
    $preview = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $changed->forceFill(['password' => Hash::make(Str::password(24))])->save();

    expect(Artisan::call('users:retire-placeholder-passwords', $args + ['--apply' => true, '--expected' => $preview['digest']]))->toBe(1)
        ->and($unchanged->fresh()->password)->toBe($unchanged->password)
        ->and($changed->fresh()->password)->toBe($changed->password);
});

it('refuses ambiguous manifests and apply without a preview digest', function () {
    $user = User::factory()->create();
    $proof = ($this->proof)($user);
    file_put_contents($this->manifest, json_encode([
        'school_id' => $user->school_id,
        'accounts' => [$proof, $proof],
    ], JSON_THROW_ON_ERROR));

    $args = ['manifest' => $this->manifest];
    expect(Artisan::call('users:retire-placeholder-passwords', $args))->toBe(1);
    file_put_contents($this->manifest, json_encode([
        'school_id' => $user->school_id,
        'accounts' => [$proof],
    ], JSON_THROW_ON_ERROR));
    expect(Artisan::call('users:retire-placeholder-passwords', $args + ['--apply' => true]))->toBe(1)
        ->and($user->fresh()->password)->toBe($user->password);
});
