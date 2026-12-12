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
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Tests\Support\WindowsExplorerTestKey;

require_once dirname(__DIR__).'/Support/VerifiedHopperAccounts.php';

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
    return windowsExplorerPairedDevice($browser)['token'];
}

function windowsExplorerDeviceKey(): OpenSSLAsymmetricKey
{
    return WindowsExplorerTestKey::generate();
}

function windowsExplorerStartInput(string $secret, ?OpenSSLAsymmetricKey $key = null): array
{
    $key ??= windowsExplorerDefaultKey();

    return [
        'device_hash' => hash('sha256', $secret),
        'device_key' => base64_encode(openssl_pkey_get_details($key)['rsa']['n']),
        'device_name' => 'Windows-Prüfgerät',
    ];
}

function windowsExplorerDefaultKey(): OpenSSLAsymmetricKey
{
    static $key;

    return $key ??= windowsExplorerDeviceKey();
}

function windowsExplorerRequestHeaders(string $token, string $endpoint, ?array $payload = null, ?OpenSSLAsymmetricKey $key = null): array
{
    $time = (string) now()->timestamp;
    $nonce = bin2hex(random_bytes(16));
    $body = $payload === null ? '' : json_encode($payload, JSON_THROW_ON_ERROR);
    $message = implode("\n", ['schooltool-explorer-request-v1', $payload === null ? 'GET' : 'POST', 'windows-explorer.'.$endpoint,
        hash('sha256', $token), hash('sha256', $body), $time, $nonce]);
    expect(openssl_sign($message, $signature, $key ?? windowsExplorerDefaultKey(), OPENSSL_ALGO_SHA256))->toBeTrue();

    return ['Authorization' => 'Bearer '.$token, 'X-Schooltool-Device-Time' => $time,
        'X-Schooltool-Device-Nonce' => $nonce, 'X-Schooltool-Device-Signature' => base64_encode($signature)];
}

function windowsExplorerRequest(string $token, string $endpoint, ?array $payload = null, ?OpenSSLAsymmetricKey $key = null): TestResponse
{
    $url = route('windows-explorer.'.$endpoint);
    $headers = windowsExplorerRequestHeaders($token, $endpoint, $payload, $key);

    return $payload === null ? test()->get($url, $headers + ['Accept' => 'application/json']) : test()->postJson($url, $payload, $headers);
}

it('requires a valid device proof for every read and accepts it only once', function (): void {
    $owner = windowsExplorerUser();
    windowsExplorerOvh($owner);
    $token = windowsExplorerPair($owner);
    $url = route('windows-explorer.status');

    $this->get($url, ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])->assertUnauthorized();
    windowsExplorerRequest($token, 'status', key: windowsExplorerDeviceKey())->assertUnauthorized();
    $headers = windowsExplorerRequestHeaders($token, 'status') + ['Accept' => 'application/json'];
    $this->get($url, $headers)->assertNoContent();
    $this->get($url, $headers)->assertUnauthorized();
});

function windowsExplorerPairedDevice(User $browser, ?OpenSSLAsymmetricKey $key = null): array
{
    $secret = bin2hex(random_bytes(32));
    $pair = test()->postJson(route('windows-explorer.start'), windowsExplorerStartInput($secret, $key))->assertCreated();
    app(ImpersonationSession::class)->rememberMfa(app('session.store'), $browser);
    test()->actingAs($browser)->post(route('admin.windows-explorer.approve'), ['code' => $pair->json('code')])->assertRedirect();

    return test()->postJson(route('windows-explorer.claim'), ['id' => $pair->json('id'), 'device_secret' => $secret])
        ->assertOk()->assertJsonPath('device_id', $pair->json('id'))->assertJsonPath('expires_in', 600)->json();
}

function windowsExplorerRenewal(string $id, OpenSSLAsymmetricKey $key): array
{
    $challenge = test()->postJson(route('windows-explorer.challenge'), ['id' => $id])->assertOk()->json('challenge');
    expect(openssl_sign('schooltool-explorer-refresh-v1:'.$id.':'.$challenge, $signature, $key, OPENSSL_ALGO_SHA256))->toBeTrue();

    return ['id' => $id, 'challenge' => $challenge, 'signature' => base64_encode($signature)];
}

it('revokes an existing device grant after a password change', function () {
    $browser = windowsExplorerUser();
    windowsExplorerOvh($browser);
    $token = windowsExplorerPair($browser);
    $browser->setPassword('synthetic-new-password');

    windowsExplorerRequest($token, 'status')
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
    linkSameEmailHopperAccountsForTests($owner, $linked);
    windowsExplorerOvh($owner);

    $token = windowsExplorerPair($linked);
    windowsExplorerRequest($token, 'folders', ['path' => ''])
        ->assertOk()->assertJsonPath('entries.0.name', 'Testordner')
        ->assertJsonPath('operation_status.id', 'example')->assertJsonPath('operation_status.phase', 'done');
    windowsExplorerRequest($token, 'folders', ['path' => 'Testordner'])
        ->assertOk()->assertJsonPath('entries.0.name', 'Datei.txt');
    windowsExplorerRequest($token, 'file', [
        'path' => 'Testordner/Datei.txt', 'version' => '"f11e"', 'offset' => 0, 'length' => 5,
    ])->assertOk()->assertStreamedContent('Datei');
    windowsExplorerRequest($token, 'file', [
        'path' => '../fremd.txt', 'version' => '"f11e"', 'offset' => 0, 'length' => 5,
    ])->assertUnprocessable();

    $owner->forceFill(['hopper_account_ids' => []])->save();
    windowsExplorerRequest($token, 'status')->assertForbidden();
    windowsExplorerRequest($token, 'folders', [])->assertForbidden();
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
    $pair = $this->postJson(route('windows-explorer.start'), windowsExplorerStartInput($secret))->assertCreated()->json();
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
    $pair = $this->postJson(route('windows-explorer.start'), windowsExplorerStartInput($secret))->assertCreated()->json();
    $this->actingAs($another)->post(route('admin.windows-explorer.approve'), ['code' => $pair['code']])->assertForbidden();

    $token = windowsExplorerPair($owner);
    $this->actingAs($another)->post(route('admin.windows-explorer.revoke'))->assertRedirect();
    windowsExplorerRequest($token, 'folders', [])->assertOk();
    $offline = true;
    windowsExplorerRequest($token, 'folders', [])
        ->assertServiceUnavailable()->assertDontSee('private upstream details');
});

it('revokes access and approved pending pairings for only the addressed account', function (): void {
    $owner = windowsExplorerUser();
    $linked = windowsExplorerUser();
    linkSameEmailHopperAccountsForTests($owner, $linked);
    windowsExplorerOvh($owner);

    $token = windowsExplorerPair($owner);
    $linkedToken = windowsExplorerPair($linked);
    $deviceSecret = bin2hex(random_bytes(32));
    $pending = $this->postJson(route('windows-explorer.start'), windowsExplorerStartInput($deviceSecret))
        ->assertCreated()->json();
    $anonymousSecret = bin2hex(random_bytes(32));
    $anonymous = $this->postJson(route('windows-explorer.start'), windowsExplorerStartInput($anonymousSecret))
        ->assertCreated()->json();
    app(ImpersonationSession::class)->rememberMfa(app('session.store'), $owner);
    $this->actingAs($owner)->post(route('admin.windows-explorer.approve'), ['code' => $pending['code']])->assertRedirect();
    $this->get(route('admin.windows-explorer.setup'))->assertSee('Dein Code wurde bestätigt.');
    windowsExplorerRequest($token, 'status')->assertNoContent();
    $file = ['path' => 'Testordner/Datei.txt', 'version' => '"f11e"', 'offset' => 0, 'length' => 5];
    windowsExplorerRequest($token, 'file', $file)->assertStreamedContent('Datei');

    $this->post(route('admin.windows-explorer.revoke'))->assertRedirect();
    $this->get(route('admin.windows-explorer.setup'))->assertSee('Windows-Zugriff widerrufen')->assertSee('Erneut verbinden');
    windowsExplorerRequest($token, 'status')->assertUnauthorized()->assertHeader('X-Schooltool-Access', 'revoked');
    windowsExplorerRequest($token, 'folders', [])->assertUnauthorized()->assertHeader('X-Schooltool-Access', 'revoked');
    windowsExplorerRequest($token, 'file', $file)->assertUnauthorized()->assertHeader('X-Schooltool-Access', 'revoked');
    $this->postJson(route('windows-explorer.claim'), ['id' => $pending['id'], 'device_secret' => $deviceSecret])
        ->assertUnauthorized()->assertHeader('X-Schooltool-Access', 'revoked');
    $this->postJson(route('windows-explorer.claim'), ['id' => $anonymous['id'], 'device_secret' => $anonymousSecret])
        ->assertAccepted();
    windowsExplorerRequest($linkedToken, 'status')->assertNoContent();
    windowsExplorerRequest($linkedToken, 'file', $file)->assertStreamedContent('Datei');

    $renewed = windowsExplorerPair($owner);
    windowsExplorerRequest($renewed, 'folders', [])->assertOk();
    windowsExplorerRequest($renewed, 'file', $file)->assertStreamedContent('Datei');
    windowsExplorerRequest($token, 'status')->assertUnauthorized();
});

it('expires short-lived access and renews only with the approved device key and a fresh proof', function (): void {
    $this->freezeTime();
    $owner = windowsExplorerUser();
    windowsExplorerOvh($owner);
    $key = windowsExplorerDeviceKey();
    $grant = windowsExplorerPairedDevice($owner, $key);
    $id = $grant['device_id'];
    windowsExplorerRequest($grant['token'], 'status', key: $key)->assertNoContent();

    $this->travel(11)->minutes();
    $this->getJson(route('windows-explorer.status'), ['Authorization' => 'Bearer '.$grant['token']])->assertUnauthorized();
    $this->postJson(route('windows-explorer.renew'), windowsExplorerRenewal($id, windowsExplorerDeviceKey()))->assertUnauthorized();
    $stale = windowsExplorerRenewal($id, $key);
    $this->travel(3)->minutes();
    $this->postJson(route('windows-explorer.renew'), $stale)->assertUnauthorized();

    $proof = windowsExplorerRenewal($id, $key);
    $token = $this->postJson(route('windows-explorer.renew'), $proof)->assertOk()->assertJsonPath('expires_in', 600)->json('token');
    windowsExplorerRequest($token, 'status', key: $key)->assertNoContent();
    $this->postJson(route('windows-explorer.renew'), $proof)->assertUnauthorized();

    $this->travel(8)->days();
    $this->postJson(route('windows-explorer.renew'), windowsExplorerRenewal($id, $key))->assertUnauthorized();
});

it('lets the browser revoke only its own individual device and blocks further renewal', function (): void {
    $owner = windowsExplorerUser();
    $other = windowsExplorerUser();
    windowsExplorerOvh($owner);
    $key = windowsExplorerDeviceKey();
    $device = windowsExplorerPairedDevice($owner, $key);
    $sibling = windowsExplorerPairedDevice($owner);

    $url = route('admin.windows-explorer.revoke-device', $device['device_id']);
    $this->actingAs($other)->post($url)->assertNotFound();
    $this->actingAs($owner)->get(route('admin.windows-explorer.setup'))->assertSee('Windows-Prüfgerät')->assertSee('Dieses Gerät trennen');
    $this->post($url)->assertRedirect();
    windowsExplorerRequest($device['token'], 'status', key: $key)
        ->assertUnauthorized()->assertHeader('X-Schooltool-Access', 'revoked');
    $this->postJson(route('windows-explorer.renew'), windowsExplorerRenewal($device['device_id'], $key))
        ->assertUnauthorized()->assertHeader('X-Schooltool-Access', 'revoked');
    windowsExplorerRequest($sibling['token'], 'status')->assertNoContent();
});

it('requires an updated device pairing for already-issued legacy grants', function (): void {
    $this->freezeTime();
    $owner = windowsExplorerUser();
    windowsExplorerOvh($owner);
    $legacy = windowsExplorerPairedDevice($owner);
    DB::table('windows_explorer_access')->where('id', $legacy['device_id'])->update([
        'device_key' => null, 'access_expires_at' => null,
    ]);

    $this->postJson(route('windows-explorer.start'), ['device_hash' => str_repeat('0', 64)])->assertStatus(426);
    $headers = ['Authorization' => 'Bearer '.$legacy['token']];
    $this->getJson(route('windows-explorer.status'), $headers)->assertUnauthorized();
    $this->postJson(route('windows-explorer.renew'), windowsExplorerRenewal($legacy['device_id'], windowsExplorerDeviceKey()))->assertUnauthorized();
});

it('disconnects only the Windows device presenting its own access', function (): void {
    $owner = windowsExplorerUser();
    windowsExplorerOvh($owner);
    $first = windowsExplorerPair($owner);
    $second = windowsExplorerPair($owner);
    $storageId = windowsExplorerRequest($first, 'status')->assertNoContent()->headers->get('X-Schooltool-Storage-Id');
    expect($storageId)->toMatch('/\A[0-9a-f]{64}\z/');

    windowsExplorerRequest($first, 'disconnect', ['target' => 'Bearer '.$second])->assertNoContent();
    windowsExplorerRequest($first, 'disconnect', [])->assertNoContent();
    windowsExplorerRequest($first, 'status')->assertUnauthorized()->assertHeader('X-Schooltool-Access', 'revoked');
    windowsExplorerRequest($second, 'status')->assertNoContent()->assertHeader('X-Schooltool-Storage-Id', $storageId);
    windowsExplorerRequest($second, 'folders', [])->assertOk();
    $this->get(route('admin.windows-explorer.setup'))
        ->assertSee('Windows-Zugriff aktiv')
        ->assertSee('Im Windows-Explorer öffnen')
        ->assertSee('Weiteren PC verbinden')
        ->assertSee('Windows-Zugriff verwalten')
        ->assertSee('Alle Windows-Geräte trennen')
        ->assertDontSee(route('admin.windows-explorer.package', absolute: false), escape: false);
});
