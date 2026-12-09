<?php

use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\ImpersonationSession;
use App\Services\OvhPersonalOperationJournal;
use App\Services\OvhProductionStorage;
use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function windowsExplorerUser(string $role = 'super_admin'): User
{
    $school = School::factory()->create();
    $year = Schoolyear::factory()->create(['school_id' => $school->id]);
    $user = User::factory()->create([
        'school_id' => $school->id,
        'schoolyear_id' => $year->id,
        'is_active' => true,
        'confirmed_at' => now(),
        'email_verified_at' => now(),
    ]);
    $user->assignRole(Role::findOrCreate($role, 'web'));
    if ($role === 'super_admin') {
        confirmImpersonationMfaForTests($user);
    }

    return $user;
}

function windowsExplorerOvh(User $owner, ?Closure $isOffline = null): void
{
    $root = "Users/{$owner->id}/Explorer/";
    $body = 'Dateiinhalt aus dem Test.';
    $handler = new MockHandler;
    $respond = static function (CommandInterface $command) use ($handler, $root, $body, $isOffline, &$respond): Result {
        $handler->append($respond);
        if ($isOffline?->__invoke()) {
            throw new AwsException('private upstream details', $command);
        }
        if ($command->getName() === 'GetObject') {
            if (str_starts_with($command['Key'], OvhPersonalOperationJournal::PREFIX)) {
                expect($command['Key'])->toBe(OvhPersonalOperationJournal::PREFIX.hash('sha256', OvhProductionStorage::BUCKET.'/'.rtrim($root, '/')).'/status.json');
                $status = ['schema' => 1, 'lease_until' => 0, 'transfer' => null, 'operation' => ['id' => 'example', 'action' => 'move', 'phase' => 'done']];

                return new Result(['ETag' => '"status-etag"', 'Body' => Utils::streamFor(json_encode($status, JSON_THROW_ON_ERROR))]);
            }

            expect($command['Key'])->toBe($root.'Testordner/Datei.txt');
            expect($command['Range'])->toBe('bytes=0-4');
            expect($command['IfMatch'])->toBe('"f11e"');

            return new Result(['ContentLength' => 5, 'Body' => Utils::streamFor(substr($body, 0, 5))]);
        }
        expect($command->getName())->toBe('ListObjectsV2');

        return new Result(match ($command['Prefix']) {
            $root => ($command['Delimiter'] ?? null) === '/'
                ? ['CommonPrefixes' => [['Prefix' => $root.'Testordner/']]]
                : ['Contents' => [['Key' => $root.'Testordner/Datei.txt']]],
            $root.'Testordner/' => ['Contents' => [['Key' => $root.'Testordner/Datei.txt', 'Size' => strlen($body), 'ETag' => '"f11e"']]],
            default => ['Contents' => []],
        });
    };
    $handler->append($respond);
    $disk = Storage::build([
        'driver' => 's3',
        'bucket' => OvhProductionStorage::BUCKET,
        'region' => 'eu-west-par',
        'endpoint' => 'https://storage.example.test',
        'key' => 'synthetic-key',
        'secret' => 'synthetic-secret',
        'handler' => $handler,
    ]);
    test()->mock(OvhProductionStorage::class)->shouldReceive('disk')->andReturn($disk);
}

function windowsExplorerPair(User $browser): string
{
    $secret = bin2hex(random_bytes(32));
    $pair = test()->postJson(route('windows-explorer.start'), ['device_hash' => hash('sha256', $secret)])->assertCreated();
    app(ImpersonationSession::class)->rememberMfa(app('session.store'), $browser);
    test()->actingAs($browser)->post(route('admin.windows-explorer.approve'), ['code' => $pair->json('code')])->assertRedirect();

    return test()->postJson(route('windows-explorer.claim'), ['id' => $pair->json('id'), 'device_secret' => $secret])
        ->assertOk()->json('token');
}

it('revokes an existing device grant after a password change', function () {
    $browser = windowsExplorerUser();
    windowsExplorerOvh($browser);
    $token = windowsExplorerPair($browser);
    $browser->setPassword('synthetic-new-password');

    $this->withToken($token)->getJson(route('windows-explorer.status'))
        ->assertUnauthorized()->assertHeader('X-Schooltool-Access', 'revoked');
});

function windowsExplorerReleasePackage(string $packageVersion = '4.5.6.1', bool $withSignature = true): string
{
    $directory = storage_path('app/private/windows-explorer/releases');
    File::ensureDirectoryExists($directory);

    $temp = tempnam($directory, 'msix-');
    $archive = new ZipArchive;
    expect($archive->open($temp, ZipArchive::OVERWRITE))->toBeTrue();
    $archive->addFromString('AppxManifest.xml', <<<XML
        <Package xmlns="http://schemas.microsoft.com/appx/manifest/foundation/windows10">
            <Identity Name="Schooltool.Explorer" Publisher="CN=Fixture" Version="{$packageVersion}" />
        </Package>
        XML);
    if ($withSignature) {
        $archive->addFromString('AppxSignature.p7x', 'PKCX synthetic signature marker');
    }
    expect($archive->close())->toBeTrue();

    $hash = hash_file('sha256', $temp);
    $path = $directory."/4.5.6-{$hash}.msix";
    expect(File::move($temp, $path))->toBeTrue();
    config(['schooltool.version' => '4.5.6', 'schooltool.windows_explorer_msix_sha256' => strtoupper($hash)]);

    return $path;
}

it('uses the same personal root from a directly signed-in linked account and returns the selected file bytes', function (): void {
    $owner = windowsExplorerUser();
    $linked = windowsExplorerUser();
    $linked->forceFill(['email' => $owner->email])->save();
    $owner->forceFill(['hopper_account_ids' => [$linked->id]])->save();
    $linked->forceFill(['hopper_account_ids' => [$owner->id]])->save();
    windowsExplorerOvh($owner);

    $token = windowsExplorerPair($linked);
    $headers = ['Authorization' => 'Bearer '.$token];
    $this->postJson(route('windows-explorer.folders'), ['path' => ''], $headers)
        ->assertOk()->assertJsonPath('entries.0.name', 'Testordner')
        ->assertJsonPath('operation_status.id', 'example')->assertJsonPath('operation_status.phase', 'done');
    $this->postJson(route('windows-explorer.folders'), ['path' => 'Testordner'], $headers)
        ->assertOk()->assertJsonPath('entries.0.name', 'Datei.txt');
    $this->postJson(route('windows-explorer.file'), [
        'path' => 'Testordner/Datei.txt', 'version' => '"f11e"', 'offset' => 0, 'length' => 5,
    ], $headers)->assertOk()->assertStreamedContent('Datei');
    $this->postJson(route('windows-explorer.file'), [
        'path' => '../fremd.txt', 'version' => '"f11e"', 'offset' => 0, 'length' => 5,
    ], $headers)->assertUnprocessable();

    $owner->forceFill(['hopper_account_ids' => []])->save();
    $this->getJson(route('windows-explorer.status'), $headers)->assertForbidden();
    $this->postJson(route('windows-explorer.folders'), [], $headers)->assertForbidden();
});

it('offers only the verified pilot ZIP to signed-in users on the local localhost instance', function (): void {
    $directory = storage_path('app/private/windows-explorer');
    $name = 'Schooltool-Explorer-LOKAL-localhost-8000.zip';
    $package = $directory.'/'.$name;
    $setup = route('admin.windows-explorer.setup', absolute: false);
    $download = route('admin.windows-explorer.package', absolute: false);
    $localSetup = 'http://localhost:8000'.$setup;
    $localDownload = 'http://localhost:8000'.$download;
    File::ensureDirectoryExists($directory);
    File::put($package, 'synthetic local pilot');

    try {
        app()->instance('env', 'local');
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        $this->head($localDownload)->assertUnauthorized();
        $this->actingAs(windowsExplorerUser());
        $this->head($localDownload)->assertNotFound();

        File::put($package.'.sha256', hash_file('sha256', $package)."\n");
        $this->get($localSetup)
            ->assertSee('Code eingeben')
            ->assertDontSee($download, escape: false);
        $this->head($localDownload)->assertOk()->assertHeader('Content-Type', 'application/zip');
        $this->get($localDownload)->assertDownload($name)->assertHeader('Content-Type', 'application/zip');
        $this->head('http://127.0.0.1:8000'.$download)->assertNotFound();
        $this->head('http://localhost:9000'.$download)->assertNotFound();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])->get($localDownload)->assertNotFound();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);

        app()->instance('env', 'production');
        $this->get($localDownload)->assertNotFound();
        app()->instance('env', 'local');
        File::append($package, 'changed');
        $this->head($localDownload)->assertNotFound();
    } finally {
        File::delete([$package, $package.'.sha256']);
    }
});

it('offers the approved MSIX of the current Schooltool release as a private direct download', function (): void {
    $path = windowsExplorerReleasePackage();
    try {
        app()->instance('env', 'production');
        $this->actingAs(windowsExplorerUser());
        $this->get(route('admin.windows-explorer.setup'))
            ->assertSee('Code eingeben')
            ->assertDontSee(route('admin.windows-explorer.package', absolute: false), escape: false);

        $url = route('admin.windows-explorer.package');
        $download = $this->get($url)
            ->assertDownload('Schooltool-Explorer-4.5.6.msix')
            ->assertHeader('Content-Type', 'application/msix')
            ->assertHeader('Content-Length', (string) filesize($path));
        expect($download->headers->get('Cache-Control'))->toContain('private', 'no-store');
        expect($download->baseResponse->getFile()->getContent())->toBe(File::get($path));
        $this->head($url)->assertOk()->assertHeader('Content-Length', (string) filesize($path));
    } finally {
        File::delete($path);
    }
});

it('withholds the production download when the release checks fail', function (string $problem): void {
    $path = windowsExplorerReleasePackage(
        packageVersion: $problem === 'different version' ? '4.5.60.0' : '4.5.6.0',
        withSignature: $problem !== 'unsigned',
    );
    try {
        app()->instance('env', 'production');
        $this->actingAs(windowsExplorerUser());
        match ($problem) {
            'no approved hash' => config(['schooltool.windows_explorer_msix_sha256' => null]),
            'missing file' => File::delete($path),
            'modified file' => File::append($path, 'altered bytes'),
            default => null,
        };

        $this->get(route('admin.windows-explorer.setup'))
            ->assertOk()
            ->assertSee('Windows-PC verbinden')
            ->assertSee('Code eingeben')
            ->assertDontSee(route('admin.windows-explorer.package', absolute: false), escape: false);
        $this->get(route('admin.windows-explorer.package'))->assertNotFound();
    } finally {
        File::delete($path);
    }
})->with(['no approved hash', 'missing file', 'modified file', 'unsigned', 'different version']);

it('restricts the production MSIX to eligible signed-in accounts', function (): void {
    $path = windowsExplorerReleasePackage();
    try {
        app()->instance('env', 'production');
        $this->get(route('admin.windows-explorer.setup'))
            ->assertDontSee(route('admin.windows-explorer.package', absolute: false), escape: false);
        $this->get(route('admin.windows-explorer.package'))->assertUnauthorized();

        $teacher = windowsExplorerUser('teacher');
        $this->actingAs($teacher)->get(route('admin.windows-explorer.package'))->assertForbidden();
        $this->get(route('admin.windows-explorer.setup'))->assertForbidden();

        $inactive = windowsExplorerUser()->forceFill(['is_active' => false]);
        $this->actingAs($inactive)->get(route('admin.windows-explorer.package'))->assertRedirect('/admin/login');
    } finally {
        File::delete($path);
    }
});

it('requires a one-time browser confirmation and the original device secret', function (): void {
    $owner = windowsExplorerUser();
    windowsExplorerOvh($owner);
    $this->get(route('admin.windows-explorer.setup'))->assertOk()->assertSee('Bei Schooltool anmelden');
    $this->get(route('admin.windows-explorer.package'))->assertUnauthorized();
    $secret = bin2hex(random_bytes(32));
    $pair = $this->postJson(route('windows-explorer.start'), ['device_hash' => hash('sha256', $secret)])->assertCreated()->json();
    $claim = ['id' => $pair['id'], 'device_secret' => $secret];

    $this->postJson(route('windows-explorer.claim'), $claim)->assertAccepted();
    $this->postJson(route('windows-explorer.claim'), array_replace($claim, ['device_secret' => str_repeat('a', 64)]))->assertUnauthorized();
    $this->post(route('admin.windows-explorer.approve'), ['code' => $pair['code']])->assertUnauthorized();
    $this->actingAs(windowsExplorerUser('teacher'))->post(route('admin.windows-explorer.approve'), ['code' => $pair['code']])->assertForbidden();
    $this->actingAs($owner)->post(route('admin.windows-explorer.approve'), ['code' => $pair['code']])->assertRedirect();
    $token = $this->postJson(route('windows-explorer.claim'), $claim)->assertOk()->json('token');
    expect(DB::table('windows_explorer_access')->where('id', $pair['id'])->value('access_hash'))->toBe(hash('sha256', $token));
    $this->postJson(route('windows-explorer.claim'), $claim)->assertUnauthorized();

    $this->post(route('admin.windows-explorer.revoke'))->assertRedirect();
    $this->postJson(route('windows-explorer.folders'), [], ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
});

it('protects another account and turns provider failures into a safe unavailable response', function (): void {
    $owner = windowsExplorerUser();
    $another = windowsExplorerUser();
    $offline = false;
    windowsExplorerOvh($owner, static function () use (&$offline): bool {
        return $offline;
    });
    $secret = bin2hex(random_bytes(32));
    $pair = $this->postJson(route('windows-explorer.start'), ['device_hash' => hash('sha256', $secret)])->assertCreated()->json();
    $this->actingAs($another)->post(route('admin.windows-explorer.approve'), ['code' => $pair['code']])->assertForbidden();

    $token = windowsExplorerPair($owner);
    $this->actingAs($another)->post(route('admin.windows-explorer.revoke'))->assertRedirect();
    $this->postJson(route('windows-explorer.folders'), [], ['Authorization' => 'Bearer '.$token])->assertOk();
    $offline = true;
    $this->postJson(route('windows-explorer.folders'), [], ['Authorization' => 'Bearer '.$token])
        ->assertServiceUnavailable()->assertDontSee('private upstream details');
});

it('revokes access and approved pending pairings for only the addressed account', function (): void {
    $owner = windowsExplorerUser();
    $linked = windowsExplorerUser();
    $linked->forceFill(['email' => $owner->email])->save();
    $owner->forceFill(['hopper_account_ids' => [$linked->id]])->save();
    $linked->forceFill(['hopper_account_ids' => [$owner->id]])->save();
    windowsExplorerOvh($owner);

    $headers = ['Authorization' => 'Bearer '.windowsExplorerPair($owner)];
    $linkedHeaders = ['Authorization' => 'Bearer '.windowsExplorerPair($linked)];
    $deviceSecret = bin2hex(random_bytes(32));
    $pending = $this->postJson(route('windows-explorer.start'), ['device_hash' => hash('sha256', $deviceSecret)])
        ->assertCreated()->json();
    $anonymousSecret = bin2hex(random_bytes(32));
    $anonymous = $this->postJson(route('windows-explorer.start'), ['device_hash' => hash('sha256', $anonymousSecret)])
        ->assertCreated()->json();
    app(ImpersonationSession::class)->rememberMfa(app('session.store'), $owner);
    $this->actingAs($owner)->post(route('admin.windows-explorer.approve'), ['code' => $pending['code']])->assertRedirect();
    $this->get(route('admin.windows-explorer.setup'))->assertSee('Dein Code wurde bestätigt.');
    $this->getJson(route('windows-explorer.status'), $headers)->assertNoContent();
    $file = ['path' => 'Testordner/Datei.txt', 'version' => '"f11e"', 'offset' => 0, 'length' => 5];
    $this->postJson(route('windows-explorer.file'), $file, $headers)->assertStreamedContent('Datei');

    $this->post(route('admin.windows-explorer.revoke'))->assertRedirect();
    $this->get(route('admin.windows-explorer.setup'))->assertSee('Windows-Zugriff widerrufen')->assertSee('Erneut verbinden');
    $this->getJson(route('windows-explorer.status'), $headers)->assertUnauthorized()->assertHeader('X-Schooltool-Access', 'revoked');
    $this->postJson(route('windows-explorer.folders'), [], $headers)->assertUnauthorized()->assertHeader('X-Schooltool-Access', 'revoked');
    $this->postJson(route('windows-explorer.file'), $file, $headers)->assertUnauthorized()->assertHeader('X-Schooltool-Access', 'revoked');
    $this->postJson(route('windows-explorer.claim'), ['id' => $pending['id'], 'device_secret' => $deviceSecret])
        ->assertUnauthorized()->assertHeader('X-Schooltool-Access', 'revoked');
    $this->postJson(route('windows-explorer.claim'), ['id' => $anonymous['id'], 'device_secret' => $anonymousSecret])
        ->assertAccepted();
    $this->getJson(route('windows-explorer.status'), $linkedHeaders)->assertNoContent();
    $this->postJson(route('windows-explorer.file'), $file, $linkedHeaders)->assertStreamedContent('Datei');

    $renewed = ['Authorization' => 'Bearer '.windowsExplorerPair($owner)];
    $this->postJson(route('windows-explorer.folders'), [], $renewed)->assertOk();
    $this->postJson(route('windows-explorer.file'), $file, $renewed)->assertStreamedContent('Datei');
    $this->getJson(route('windows-explorer.status'), $headers)->assertUnauthorized();
});

it('disconnects only the Windows device presenting its own access', function (): void {
    $owner = windowsExplorerUser();
    windowsExplorerOvh($owner);
    $first = ['Authorization' => 'Bearer '.windowsExplorerPair($owner)];
    $second = ['Authorization' => 'Bearer '.windowsExplorerPair($owner)];
    $storageId = $this->getJson(route('windows-explorer.status'), $first)->assertNoContent()->headers->get('X-Schooltool-Storage-Id');
    expect($storageId)->toMatch('/\A[0-9a-f]{64}\z/');

    $this->postJson(route('windows-explorer.disconnect'), ['target' => $second['Authorization']], $first)->assertNoContent();
    $this->postJson(route('windows-explorer.disconnect'), [], $first)->assertNoContent();
    $this->getJson(route('windows-explorer.status'), $first)->assertUnauthorized()->assertHeader('X-Schooltool-Access', 'revoked');
    $this->getJson(route('windows-explorer.status'), $second)->assertNoContent()->assertHeader('X-Schooltool-Storage-Id', $storageId);
    $this->postJson(route('windows-explorer.folders'), [], $second)->assertOk();
    $this->get(route('admin.windows-explorer.setup'))
        ->assertSee('Windows-Zugriff aktiv')
        ->assertSee('Im Windows-Explorer öffnen')
        ->assertSee('Weiteren PC verbinden')
        ->assertSee('Windows-Zugriff verwalten')
        ->assertSee('Alle Windows-Geräte trennen')
        ->assertDontSee(route('admin.windows-explorer.package', absolute: false), escape: false);
});
