<?php

use App\Models\School;
use App\Models\User;
use App\Services\ImpersonationSession;
use App\Services\OvhPersonalOperationJournal;
use App\Services\OvhProductionStorage;
use App\Services\WindowsExplorerAccess;
use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Psr\Http\Message\RequestInterface;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\WindowsExplorerTestKey;

require_once dirname(__DIR__).'/Support/VerifiedHopperAccounts.php';

uses(RefreshDatabase::class);

class PersonalFolderBucketFake
{
    /** @var array<string, array{body: string, metadata: array}> */
    public array $objects = [];

    private array $journals = [];

    public array $writes = [];

    public array $listRequests = [];

    public ?string $failPut = null;

    public ?string $failDelete = null;

    public ?string $racePut = null;

    public ?string $raceDelete = null;

    public function add(string $key, string $body = '', array $metadata = []): void
    {
        $this->objects[$key] = ['body' => $body, 'metadata' => $metadata];
    }

    public function __invoke(CommandInterface $command, RequestInterface $request): Result
    {
        expect($command['Bucket'])->toBe(OvhProductionStorage::BUCKET);
        $key = $command['Key'];
        if (is_string($key) && str_starts_with($key, OvhPersonalOperationJournal::PREFIX)) {
            return $this->journal($command, $request, $key);
        }
        $object = $this->objects[$key] ?? null;

        return match ($command->getName()) {
            'ListObjectsV2' => $this->list($command),
            'HeadObject' => $this->head($command, $object),
            'GetObject' => $this->get($command, $object),
            'PutObject' => $this->put($command, $request),
            'DeleteObject' => $this->delete($command, $request, $object),
            default => throw new LogicException('Unexpected S3 command.'),
        };
    }

    private function list(CommandInterface $command): Result
    {
        $this->listRequests[] = ['prefix' => $command['Prefix'], 'max' => $command['MaxKeys'], 'delimiter' => $command['Delimiter']];
        $contents = [];
        foreach ($this->objects + $this->journals as $key => $object) {
            if (str_starts_with($key, $command['Prefix'] ?? '')) {
                $contents[] = ['Key' => $key, 'ETag' => $this->etag($object), 'Size' => strlen($object['body'])];
            }
        }

        return new Result(['Contents' => array_slice($contents, 0, $command['MaxKeys'] ?? 1000)]);
    }

    private function journal(CommandInterface $command, RequestInterface $request, string $key): Result
    {
        $previous = $this->journals[$key] ?? null;
        if ($command->getName() === 'GetObject') {
            if ($previous === null) {
                throw $this->failure($command, 404);
            }

            return new Result(['Body' => Utils::streamFor($previous['body']), 'ETag' => $this->etag($previous)]);
        }

        expect($command->getName())->toBe('PutObject')
            ->and($request->getHeaderLine('x-amz-server-side-encryption'))->toBe('AES256')
            ->and($request->getHeaderLine('Content-Type'))->toBe('application/json');
        if ($previous === null ? $request->getHeaderLine('If-None-Match') !== '*'
            : $request->getHeaderLine('If-Match') !== trim($this->etag($previous), '"')) {
            throw $this->failure($command, 412);
        }
        $this->journals[$key] = ['body' => (string) $request->getBody(), 'metadata' => []];

        return new Result(['ETag' => $this->etag($this->journals[$key])]);
    }

    private function head(CommandInterface $command, ?array $object): Result
    {
        if ($object === null) {
            throw $this->failure($command, 404);
        }

        return new Result([
            'ETag' => $this->etag($object),
            'ContentLength' => strlen($object['body']),
            'Metadata' => $object['metadata'],
        ]);
    }

    private function get(CommandInterface $command, ?array $object): Result
    {
        $result = $this->head($command, $object);
        expect($command['IfMatch'])->toBe($result['ETag']);
        fwrite($command['@http']['sink'], $object['body']);

        return $result;
    }

    private function put(CommandInterface $command, RequestInterface $request): Result
    {
        $key = $command['Key'];
        expect($request->getHeaderLine('If-None-Match'))->toBe('*')
            ->and($request->getHeaderLine('x-amz-server-side-encryption'))->toBe('AES256')
            ->and($request->hasHeader('x-amz-acl'))->toBeFalse();
        if ($this->racePut === $key) {
            $this->racePut = null;
            $this->add($key, 'concurrent');
        }
        if (isset($this->objects[$key])) {
            throw $this->failure($command, 412);
        }
        if ($this->failPut === $key) {
            $this->failPut = null;
            throw $this->failure($command, 503);
        }
        $contents = (string) $request->getBody();
        expect((int) $command['ContentLength'])->toBe(strlen($contents));
        if ($command['ContentMD5'] !== null) {
            expect($request->getHeaderLine('Content-MD5'))->toBe(base64_encode(md5($contents, true)))
                ->and($request->hasHeader('x-amz-checksum-crc32'))->toBeFalse();
        }
        $this->writes[] = ['put', $key];
        $this->add($key, $contents, $command['Metadata'] ?? []);

        return new Result(['ETag' => $this->etag($this->objects[$key])]);
    }

    private function delete(CommandInterface $command, RequestInterface $request, ?array $object): Result
    {
        $key = $command['Key'];
        if ($this->raceDelete === $key) {
            $this->raceDelete = null;
            $this->add($key, 'concurrent update');
            $object = $this->objects[$key];
        }
        $result = $this->head($command, $object);
        expect($request->getHeaderLine('If-Match'))->not->toBe('');
        if ($request->getHeaderLine('If-Match') !== trim($result['ETag'], '"')) {
            throw $this->failure($command, 412);
        }
        if ($this->failDelete === $key) {
            $this->failDelete = null;
            throw $this->failure($command, 503);
        }
        $this->writes[] = ['delete', $key];
        unset($this->objects[$key]);

        return new Result;
    }

    private function etag(array $object): string
    {
        return '"'.md5($object['body']).'"';
    }

    private function failure(CommandInterface $command, int $status): AwsException
    {
        return new AwsException('Synthetic provider error', $command, ['response' => new Response($status)]);
    }
}

function personalFolderAccount(string $role = 'super_admin'): User
{
    $user = User::factory()->create([
        'school_id' => School::factory(), 'is_active' => true, 'confirmed_at' => now(), 'email_verified_at' => now(),
    ]);
    $user->assignRole(Role::findOrCreate($role, 'web'));

    return $user;
}

/** @return array{User, User, string, PersonalFolderBucketFake} */
function personalFolderFixture(): array
{
    $owner = personalFolderAccount();
    $linked = personalFolderAccount();
    linkSameEmailHopperAccountsForTests($owner, $linked);
    $root = "Users/{$owner->id}/Explorer/";
    $bucket = new PersonalFolderBucketFake;
    $bucket->add($root);

    config(['cache.stores.file' => ['driver' => 'array']]);
    Cache::purge('file');
    $disk = Storage::build([
        'driver' => 's3', 'bucket' => OvhProductionStorage::BUCKET, 'region' => 'eu-west-par',
        'endpoint' => 'https://storage.example.test', 'key' => 'fixture', 'secret' => 'fixture',
        'retries' => 0,
        'handler' => new MockHandler(array_fill(0, 250, $bucket)),
    ]);
    test()->mock(OvhProductionStorage::class)->shouldReceive('disk')->andReturn($disk);

    return [$owner, $linked, $root, $bucket];
}

it('keeps folder actions behind the storage authorization and rejects nonrelative or invalid paths', function (): void {
    [$owner, , $root, $bucket] = personalFolderFixture();
    $ordinaryAdmin = personalFolderAccount('admin');
    $unlinked = personalFolderAccount();
    $create = route('admin.ovh-storage-explorer.create-folder');
    $rename = route('admin.ovh-storage-explorer.rename-folder');
    $this->postJson($create, ['name' => 'Notizen'])->assertUnauthorized();
    $this->patchJson($rename, ['source' => 'Alt', 'name' => 'Neu'])->assertUnauthorized();
    $this->actingAs($ordinaryAdmin)->postJson($create, ['name' => 'Notizen'])->assertForbidden();
    $this->patchJson($rename, ['source' => 'Alt', 'name' => 'Neu'])->assertForbidden();
    $this->actingAs($unlinked)->postJson($create, ['name' => 'Notizen'])->assertNotFound();
    $this->patchJson($rename, ['source' => 'Alt', 'name' => 'Neu'])->assertNotFound();

    foreach (['../Alt', '/Alt', 'Alt//Ordner', 'Alt/../Ordner', 'Alt\Ordner', ''] as $invalid) {
        $this->actingAs($owner)->patchJson($rename, ['source' => $invalid, 'name' => 'Neu'])
            ->assertUnprocessable()->assertJsonValidationErrors('source');
    }
    $this->postJson($create, ['parent' => '../', 'name' => 'Notizen'])->assertUnprocessable()->assertJsonValidationErrors('parent');
    $this->postJson($create, ['name' => 'Anders/Wo'])->assertUnprocessable()->assertJsonValidationErrors('name');
    expect($bucket->objects)->toHaveKeys([$root])->toHaveCount(1)
        ->and($bucket->writes)->toBe([]);
});

it('creates an empty marker for either login and rejects files, existing folders and a concurrent action', function (): void {
    [$owner, $linked, $root, $bucket] = personalFolderFixture();
    $endpoint = route('admin.ovh-storage-explorer.create-folder');
    $bucket->add($root.'Bericht', 'untouched');

    $this->actingAs($linked)->postJson($endpoint, ['name' => 'Entwürfe'])->assertCreated()->assertJsonPath('path', 'Entwürfe');
    $this->actingAs($owner)->postJson($endpoint, ['parent' => 'Entwürfe', 'name' => '2027'])
        ->assertCreated()->assertJsonPath('path', 'Entwürfe/2027');
    $this->postJson($endpoint, ['parent' => 'Entwürfe/2027', 'name' => 'Leer '])
        ->assertCreated()->assertJsonPath('path', 'Entwürfe/2027/Leer ');
    $this->postJson($endpoint, ['name' => 'Entwürfe'])->assertConflict();
    $this->postJson($endpoint, ['name' => 'Bericht'])->assertConflict();
    $this->postJson($endpoint, ['parent' => 'Fehlt', 'name' => '2027'])->assertNotFound();

    $lock = Cache::store('file')->lock('ovh-personal-folder:'.hash('sha256', OvhProductionStorage::BUCKET.'/'.rtrim($root, '/')).':lock', 120);
    expect($lock->get())->toBeTrue();
    try {
        $this->actingAs($linked)->postJson($endpoint, ['name' => 'Parallel'])->assertConflict();
    } finally {
        $lock->release();
    }

    expect($bucket->objects[$root.'Entwürfe/']['body'])->toBe('')
        ->and($bucket->objects[$root.'Entwürfe/2027/']['body'])->toBe('')
        ->and($bucket->objects[$root.'Entwürfe/2027/Leer /']['body'])->toBe('')
        ->and($bucket->objects[$root.'Bericht']['body'])->toBe('untouched')
        ->and($bucket->objects)->not->toHaveKey("Users/{$linked->id}/Explorer/");
});

it('renames an empty folder without touching the root and rejects a concurrently occupied target', function (): void {
    [$owner, , $root, $bucket] = personalFolderFixture();
    $endpoint = route('admin.ovh-storage-explorer.rename-folder');
    $bucket->add($root.'Alt/');
    $bucket->racePut = $root.'Belegt/';

    $this->actingAs($owner)->patchJson($endpoint, ['source' => 'Alt', 'name' => 'Belegt'])->assertConflict();
    expect($bucket->objects[$root.'Belegt/']['body'])->toBe('concurrent')
        ->and($bucket->objects)->toHaveKey($root.'Alt/');

    $this->patchJson($endpoint, ['source' => 'Alt', 'name' => 'Neu'])->assertOk()->assertJsonPath('path', 'Neu');
    expect($bucket->objects)->toHaveKeys([$root, $root.'Neu/', $root.'Belegt/'])
        ->and($bucket->objects)->not->toHaveKey($root.'Alt/');
});

it('copies a populated tree before deleting originals and resumes safely after either kind of partial failure', function (string $step): void {
    [$owner, $linked, $root, $bucket] = personalFolderFixture();
    $endpoint = route('admin.ovh-storage-explorer.rename-folder');
    $bucket->add($root.'Alt/');
    $bucket->add($root.'Alt/a.txt', 'alpha', ['custom' => 'preserve']);
    $bucket->add($root.'Alt/Unterordner/b.txt', 'beta');
    $bucket->add($root.'Alt/Leerer Ordner/');
    $bucket->add($root.'Anderer/');
    if ($step === 'copy') {
        $bucket->failPut = $root.'Neu/a.txt';
    } else {
        $bucket->failDelete = $root.'Alt/Unterordner/b.txt';
    }

    $request = ['source' => 'Alt', 'name' => 'Neu'];
    $this->actingAs($owner)->patchJson($endpoint, $request)->assertServiceUnavailable();
    Cache::purge('file');
    $this->patchJson($endpoint, ['source' => 'Anderer', 'name' => 'Anders'])->assertConflict();

    if ($step === 'copy') {
        expect(array_column($bucket->writes, 0))->not->toContain('delete')
            ->and($bucket->objects)->toHaveKeys([$root.'Alt/', $root.'Alt/a.txt', $root.'Alt/Unterordner/b.txt', $root.'Alt/Leerer Ordner/']);
    } else {
        expect($bucket->objects)->toHaveKeys([$root.'Alt/', $root.'Alt/Unterordner/b.txt', $root.'Neu/a.txt', $root.'Neu/Unterordner/b.txt']);
    }

    $completed = $this->actingAs($linked)->patchJson($endpoint, $request)
        ->assertOk()->assertJsonPath('path', 'Neu')->assertJsonPath('operation_status.phase', 'done')
        ->assertJsonPath('operation_status.verified_objects', 4);
    $this->patchJson($endpoint, $request)->assertOk()->assertJsonPath('path', 'Neu')
        ->assertJsonPath('operation_status.id', $completed->json('operation_status.id'));
    expect(array_keys($bucket->objects))->toEqualCanonicalizing([
        $root, $root.'Anderer/', $root.'Neu/', $root.'Neu/a.txt', $root.'Neu/Unterordner/b.txt', $root.'Neu/Leerer Ordner/',
    ])->and($bucket->objects[$root.'Neu/a.txt']['body'])->toBe('alpha')
        ->and($bucket->objects[$root.'Neu/a.txt']['metadata']['custom'])->toBe('preserve')
        ->and($bucket->objects[$root.'Neu/Unterordner/b.txt']['body'])->toBe('beta');

    $written = array_column(array_filter($bucket->writes, fn (array $write) => $write[0] === 'put'), 1);
    expect($written)->toHaveCount(4)->toBe(array_values(array_unique($written)));
})->with(['copy', 'delete']);

it('previews and deletes only the confirmed personal subtree with files and nested folders', function (): void {
    [$owner, $linked, $root, $bucket] = personalFolderFixture();
    $foreign = personalFolderAccount();
    $outside = "Users/{$foreign->id}/Explorer/Projekte/extern.txt";
    $bucket->add($outside, 'outside');
    $bucket->add($root.'Projekt/');
    $bucket->add($root.'Projekt/Notiz.txt', 'one');
    $bucket->add($root.'Projekt/2027/Woche 1/Plan.txt', 'two');
    $bucket->add($root.'Projekt/Leer/');
    $bucket->add($root.'Projekte/Behalten.txt', 'neighbour');
    $bucket->add($root.'Projekt', 'exact file');

    $preview = route('admin.ovh-storage-explorer.preview-folder-deletion');
    $delete = route('admin.ovh-storage-explorer.delete-folder');
    $this->postJson($preview, ['source' => 'Projekt'])->assertUnauthorized();
    $this->actingAs(personalFolderAccount('admin'))->postJson($preview, ['source' => 'Projekt'])->assertForbidden();
    $this->actingAs($owner)->postJson($preview, ['source' => ''])->assertUnprocessable();
    $this->deleteJson($delete, ['source' => '', 'token' => (string) Str::uuid()])->assertUnprocessable();
    $this->postJson($preview, ['source' => "../Users/{$foreign->id}/Explorer/Projekte"])->assertUnprocessable();
    $this->deleteJson($delete, ['source' => 'Projekt'])->assertUnprocessable();
    $token = $this->actingAs($linked)->postJson($preview, ['source' => 'Projekt'])->assertOk()
        ->assertJsonPath('source', 'Projekt')->assertJsonPath('files', 2)->assertJsonPath('folders', 3)->json('token');
    expect($bucket->writes)->toBe([]);

    $this->deleteJson($delete, ['source' => 'Projekte', 'token' => $token])->assertConflict();
    $this->actingAs($owner)->deleteJson($delete, ['source' => 'Projekt', 'token' => $token])->assertConflict();
    $this->actingAs($foreign)->deleteJson($delete, ['source' => 'Projekt', 'token' => $token])->assertConflict();
    expect($bucket->writes)->toBe([]);

    $this->actingAs($linked)->deleteJson($delete, ['source' => 'Projekt', 'token' => $token])
        ->assertOk()->assertJsonPath('path', 'Projekt');
    expect(array_keys($bucket->objects))->toEqualCanonicalizing([$root, $outside, $root.'Projekte/Behalten.txt', $root.'Projekt']);
});

it('publishes the same confirmed personal changes to independent Windows devices without idle inventory scans', function (): void {
    [$owner, $linked, $root, $bucket] = personalFolderFixture();
    confirmImpersonationMfaForTests($owner);
    confirmImpersonationMfaForTests($linked);
    linkSameEmailHopperAccountsForTests($owner, $linked);
    unset($bucket->objects[$root]);
    $bucket->add($root.'Alt/Unterordner/Datei.txt', 'synthetic');
    $bucket->add('Users/other/Explorer/extern.txt', 'outside');
    $access = app(WindowsExplorerAccess::class);
    $connect = function (User $user) use ($access, $root): Closure {
        $key = WindowsExplorerTestKey::generate();
        $deviceKey = base64_encode(openssl_pkey_get_details($key)['rsa']['n']);
        app(ImpersonationSession::class)->rememberMfa(app('session.store'), $user);
        $secret = bin2hex(random_bytes(32));
        $pairing = $access->start(hash('sha256', $secret), $deviceKey, null);
        expect($access->approve($user, rtrim($root, '/'), $pairing['code']))->toBeTrue();
        $token = $access->claim($pairing['id'], $secret)['token'];

        return function (string $endpoint, ?array $payload = null) use ($key, $token): TestResponse {
            $url = route('windows-explorer.'.$endpoint);
            $headers = WindowsExplorerTestKey::requestHeaders($key, $token, $endpoint, $payload);

            return $payload === null ? $this->get($url, $headers + ['Accept' => 'application/json']) : $this->postJson($url, $payload, $headers);
        };
    };
    $first = $connect($owner);
    $second = $connect($linked);
    $phase = 'X-Schooltool-Storage-Revision';
    $first('status')->assertNoContent()->assertHeader($phase, 'initial');
    $second('status')->assertNoContent()->assertHeader($phase, 'initial');
    expect(array_column($bucket->listRequests, 'max'))->toBe([1, 1, 1]);
    $first('folders', ['recursive' => true])->assertOk()
        ->assertJsonPath('entries.0.name', 'Alt/Unterordner/Datei.txt')->assertJsonCount(1, 'entries');
    $first('folders', ['recursive' => true, 'path' => 'Alt'])->assertUnprocessable();
    expect(end($bucket->listRequests)['prefix'])->toBe($root);

    $this->actingAs($linked)->patchJson(route('admin.ovh-storage-explorer.rename-folder'), ['source' => 'Alt', 'name' => 'Neu'])->assertOk();
    $renamed = $first('status')->assertNoContent()->headers->get($phase);
    expect($renamed)->not->toBe('initial')->and(Str::isUuid($renamed))->toBeTrue();
    $second('status')->assertNoContent()->assertHeader($phase, $renamed);
    $updated = $second('folders', ['recursive' => true])->assertOk()->json('entries');
    expect(array_column($updated, 'name'))->toContain('Neu/Unterordner/Datei.txt')->not->toContain('Alt/Unterordner/Datei.txt');

    $token = $this->postJson(route('admin.ovh-storage-explorer.preview-folder-deletion'), ['source' => 'Neu'])->assertOk()->json('token');
    $this->deleteJson(route('admin.ovh-storage-explorer.delete-folder'), ['source' => 'Neu', 'token' => $token])->assertOk();
    $deleted = $first('status')->assertNoContent()->headers->get($phase);
    expect($deleted)->not->toBe($renamed);
    $second('status')->assertNoContent()->assertHeader($phase, $deleted);
    $first('folders', ['recursive' => true])->assertOk()->assertJsonCount(0, 'entries');
});

it('preserves significant spaces when deleting an empty folder beside a similarly named folder', function (): void {
    [$owner, , $root, $bucket] = personalFolderFixture();
    $bucket->add($root.'Leer/');
    $bucket->add($root.'Leer /');
    $bucket->add($root.'Leer/Nicht löschen.txt', 'preserve');
    $this->actingAs($owner);
    $token = $this->postJson(route('admin.ovh-storage-explorer.preview-folder-deletion'), ['source' => 'Leer '])
        ->assertOk()->assertJsonPath('source', 'Leer ')->assertJsonPath('files', 0)->assertJsonPath('folders', 0)->json('token');
    $this->deleteJson(route('admin.ovh-storage-explorer.delete-folder'), ['source' => 'Leer ', 'token' => $token])->assertOk();
    expect($bucket->objects)->toHaveKeys([$root, $root.'Leer/', $root.'Leer/Nicht löschen.txt'])->not->toHaveKey($root.'Leer /');
});

it('stops on new objects and safely resumes a confirmed deletion after a partial provider failure', function (): void {
    [$owner, , $root, $bucket] = personalFolderFixture();
    $bucket->add($root.'Alt/');
    $bucket->add($root.'Alt/a.txt', 'alpha');
    $bucket->add($root.'Alt/z.txt', 'zeta');
    $preview = route('admin.ovh-storage-explorer.preview-folder-deletion');
    $delete = route('admin.ovh-storage-explorer.delete-folder');
    $this->actingAs($owner);
    $original = $this->postJson($preview, ['source' => 'Alt'])->assertOk()->json('token');
    $bucket->add($root.'Alt/m.txt', 'new data');
    $this->deleteJson($delete, ['source' => 'Alt', 'token' => $original])->assertConflict();
    expect($bucket->writes)->toBe([]);

    $token = $this->postJson($preview, ['source' => 'Alt'])->assertOk()->assertJsonPath('files', 3)->json('token');
    $bucket->failDelete = $root.'Alt/m.txt';
    $request = ['source' => 'Alt', 'token' => $token];
    $this->deleteJson($delete, $request)->assertServiceUnavailable();
    expect($bucket->objects)->toHaveKeys([$root, $root.'Alt/', $root.'Alt/a.txt', $root.'Alt/m.txt'])
        ->not->toHaveKey($root.'Alt/z.txt');

    $this->deleteJson($delete, $request)->assertOk();
    $bucket->add($root.'Alt/Neue Datei.txt', 'new version of the folder');
    $this->deleteJson($delete, $request)->assertOk();
    expect(array_keys($bucket->objects))->toEqualCanonicalizing([$root, $root.'Alt/Neue Datei.txt']);
});

it('leaves a file that changes between the deletion check and the S3 request', function (): void {
    [$owner, , $root, $bucket] = personalFolderFixture();
    $bucket->add($root.'Alt/');
    $bucket->add($root.'Alt/Neu.txt', 'original');
    $this->actingAs($owner);
    $token = $this->postJson(route('admin.ovh-storage-explorer.preview-folder-deletion'), ['source' => 'Alt'])->assertOk()->json('token');
    $bucket->raceDelete = $root.'Alt/Neu.txt';
    $this->deleteJson(route('admin.ovh-storage-explorer.delete-folder'), ['source' => 'Alt', 'token' => $token])->assertConflict();
    expect($bucket->objects[$root.'Alt/Neu.txt']['body'])->toBe('concurrent update')->and($bucket->writes)->toBe([]);
});

it('uploads to the exact personal root or active subfolder for either login without overwriting', function (): void {
    [$owner, $linked, $root, $bucket] = personalFolderFixture();
    $bucket->add($root.'Materialien /');
    $bucket->add($root.'Materialien/');
    $bucket->add($root.'Materialien /Ordner.txt/');
    $url = route('admin.ovh-storage-explorer.upload-file');
    $upload = fn (string $parent, string $name, string $body) => $this->post($url, [
        'target' => json_encode(['parent' => $parent], JSON_THROW_ON_ERROR),
        'file' => UploadedFile::fake()->createWithContent($name, $body),
    ], ['Accept' => 'application/json']);

    $upload('', 'Unauth.txt', 'file')->assertUnauthorized();
    $this->actingAs(personalFolderAccount('admin'));
    $upload('', 'Admin.txt', 'file')->assertForbidden();
    $this->actingAs(personalFolderAccount());
    $upload('', 'Fremd.txt', 'file')->assertNotFound();
    $this->actingAs($owner);
    config(['schooltool.upload_scanner' => 'configured-scanner']);
    Process::fake(['*' => Process::result(exitCode: 2)]);
    $upload('', 'Pruefdatei.txt', 'ordinary text')->assertServiceUnavailable();
    Process::assertRanTimes(fn ($process) => ($process->command[0] ?? null) === 'configured-scanner', 1);
    expect($bucket->objects)->not->toHaveKey($root.'Pruefdatei.txt');
    config(['schooltool.upload_scanner' => null]);

    $upload('', 'Notizen.txt', 'at root')->assertCreated()->assertJsonPath('path', 'Notizen.txt');
    $upload('Materialien /../', 'Falsches Ziel.txt', 'path')->assertUnprocessable();
    $this->actingAs($linked);
    $upload('Materialien ', 'Notizen.txt', 'in the selected folder')->assertCreated()->assertJsonPath('path', 'Materialien /Notizen.txt');
    $upload('Materialien ', 'Notizen.txt ', 'distinct name')->assertCreated()->assertJsonPath('path', 'Materialien /Notizen.txt ');
    $upload('Materialien ', 'Notizen.txt', 'discard')->assertConflict();
    $upload('Materialien ', 'Ordner.txt', 'discard')->assertConflict();
    $upload('Fehlt', 'Datei.txt', 'discard')->assertNotFound();

    $bucket->racePut = $root.'Materialien /Parallel.txt';
    $upload('Materialien ', 'Parallel.txt', 'discard')->assertConflict();
    expect($bucket->objects[$root.'Notizen.txt']['body'])->toBe('at root')
        ->and($bucket->objects[$root.'Materialien /Notizen.txt']['body'])->toBe('in the selected folder')
        ->and($bucket->objects[$root.'Materialien /Notizen.txt ']['body'])->toBe('distinct name')
        ->and($bucket->objects[$root.'Materialien /Parallel.txt']['body'])->toBe('concurrent')
        ->and($bucket->objects)->not->toHaveKey($root.'Materialien/Notizen.txt');
});

it('renames exactly one file, preserves metadata and resumes after a failure without replacing an occupied target', function (): void {
    [$owner, $linked, $root, $bucket] = personalFolderFixture();
    $bucket->add($root.'Alt/Archiv.tar.gz', 'datei', ['custom' => 'bewahren']);
    $bucket->add($root.'Alt/Archiv.tar.gz/nachbar.txt', 'ordner');
    $bucket->add($root.'Alt/Belegt.gz', 'vorhanden');
    $rename = route('admin.ovh-storage-explorer.rename-file');
    $this->actingAs($owner)->patchJson($rename, ['source' => 'Alt/Archiv.tar.gz', 'name' => 'Belegt.gz'])->assertConflict();
    $bucket->failDelete = $root.'Alt/Archiv.tar.gz';
    $request = ['source' => 'Alt/Archiv.tar.gz', 'name' => 'Neu.tar.gz'];
    $this->patchJson($rename, $request)->assertServiceUnavailable();
    expect($bucket->objects[$root.'Alt/Archiv.tar.gz']['body'])->toBe('datei')
        ->and($bucket->objects[$root.'Alt/Neu.tar.gz']['body'])->toBe('datei');

    $this->actingAs($linked)->patchJson($rename, $request)->assertOk()->assertJsonPath('path', 'Alt/Neu.tar.gz');
    expect($bucket->objects[$root.'Alt/Neu.tar.gz']['metadata']['custom'])->toBe('bewahren')
        ->and($bucket->objects[$root.'Alt/Archiv.tar.gz/nachbar.txt']['body'])->toBe('ordner')
        ->and($bucket->objects[$root.'Alt/Belegt.gz']['body'])->toBe('vorhanden')
        ->and($bucket->objects)->not->toHaveKey($root.'Alt/Archiv.tar.gz');
});

it('requires a separate opt-in when changing the last extension', function (string $original, string $next): void {
    [$owner, , $root, $bucket] = personalFolderFixture();
    $bucket->add($root.$original, 'gleiches Format');
    $endpoint = route('admin.ovh-storage-explorer.rename-file');
    $data = ['source' => $original, 'name' => $next];
    $this->actingAs($owner)->patchJson($endpoint, $data)->assertUnprocessable()->assertJsonValidationErrors('name');
    expect($bucket->writes)->toBe([]);
    $this->patchJson($endpoint, $data + ['change_extension' => true])->assertOk()->assertJsonPath('path', $next);
    expect($bucket->objects[$root.$next]['body'])->toBe('gleiches Format');
})->with([['.env', '.env.local'], ['README', 'README.txt'], ['Archiv.tar.gz', 'Archiv.tar.zip'], ['Bericht.PDF', 'Bericht']]);

it('requires exact file deletion confirmation and keeps a same-name folder and adjacent files', function (): void {
    [$owner, , $root, $bucket] = personalFolderFixture();
    $bucket->add($root.'Datei.txt', 'target');
    $bucket->add($root.'Datei.txt/bewahren.txt', 'folder file');
    $bucket->add($root.'Datei.txt.bak', 'adjacent');
    $this->actingAs($owner);
    $delete = route('admin.ovh-storage-explorer.delete-file');
    $this->deleteJson($delete, ['source' => 'Datei.txt'])->assertUnprocessable();
    $token = $this->postJson(route('admin.ovh-storage-explorer.preview-file-deletion'), ['source' => 'Datei.txt'])
        ->assertOk()->assertJsonPath('files', 1)->assertJsonPath('folders', 0)->json('token');
    expect($bucket->writes)->toBe([]);
    $this->deleteJson(route('admin.ovh-storage-explorer.delete-folder'), ['source' => 'Datei.txt', 'token' => $token])->assertConflict();
    $this->deleteJson($delete, ['source' => 'Datei.txt.bak', 'token' => $token])->assertConflict();
    $this->deleteJson($delete, ['source' => 'Datei.txt', 'token' => $token])->assertOk();
    expect($bucket->objects)->toHaveKeys([$root.'Datei.txt/bewahren.txt', $root.'Datei.txt.bak'])->not->toHaveKey($root.'Datei.txt');
});

it('copies a subtree and moves a file to the personal root without merging existing paths', function (): void {
    [$owner, $linked, $root, $bucket] = personalFolderFixture();
    $bucket->add($root.'Alt/');
    $bucket->add($root.'Alt/Leer/');
    $bucket->add($root.'Alt/Datei.txt', 'source');
    $bucket->add($root.'Ziel/');
    $endpoint = route('admin.ovh-storage-explorer.transfer-entry');
    $copy = ['source' => 'Alt', 'parent' => 'Ziel', 'file' => false, 'action' => 'copy'];
    $this->actingAs($owner)->postJson($endpoint, array_replace($copy, ['parent' => 'Alt/Leer']))->assertUnprocessable();
    $this->postJson($endpoint, array_replace($copy, ['parent' => '']))->assertUnprocessable();
    $this->postJson($endpoint, array_replace($copy, ['source' => '']))->assertUnprocessable();
    $this->postJson($endpoint, array_replace($copy, ['parent' => '../Anderer']))->assertUnprocessable();
    $this->postJson($endpoint, array_replace($copy, ['parent' => 'Alt/Datei.txt']))->assertUnprocessable();

    $bucket->failPut = $root.'Ziel/Alt/Datei.txt';
    $this->postJson($endpoint, $copy)->assertServiceUnavailable();
    expect(array_column($bucket->writes, 0))->not->toContain('delete');
    $this->actingAs($linked)->postJson($endpoint, $copy)->assertOk()->assertJsonPath('path', 'Ziel/Alt');
    $this->postJson($endpoint, $copy)->assertOk()->assertJsonPath('path', 'Ziel/Alt');
    expect($bucket->objects)->toHaveKeys([$root.'Alt/Datei.txt', $root.'Ziel/Alt/Leer/', $root.'Ziel/Alt/Datei.txt']);
    $this->postJson($endpoint, array_replace($copy, ['action' => 'move']))->assertConflict();
    $this->postJson($endpoint, ['source' => 'Alt/Datei.txt', 'parent' => '', 'file' => true, 'action' => 'move'])
        ->assertOk()->assertJsonPath('path', 'Datei.txt');
    expect($bucket->objects[$root.'Datei.txt']['body'])->toBe('source')
        ->and($bucket->objects[$root.'Ziel/Alt/Datei.txt']['body'])->toBe('source')
        ->and($bucket->objects)->not->toHaveKey($root.'Alt/Datei.txt');
});

it('copies a folder with two files into a higher ancestor and keeps the original and a same-named conflict intact', function (): void {
    [$owner, $linked, $root, $bucket] = personalFolderFixture();
    $files = ['' => '', 'Eins.txt' => 'first', 'Zwei.txt' => 'second', 'Archiv/' => ''];
    foreach ($files as $suffix => $body) {
        $bucket->add($root.'Zwischenordner/Beispielordner/'.$suffix, $body);
    }
    $bucket->add($root.'Anderer/Beispielordner/Nachbar.txt', 'untouched');
    $endpoint = route('admin.ovh-storage-explorer.transfer-entry');
    $copy = ['source' => 'Zwischenordner/Beispielordner', 'parent' => '', 'file' => false, 'action' => 'copy'];
    $this->actingAs($owner)->postJson($endpoint, array_replace($copy, ['parent' => 'Zwischenordner']))
        ->assertUnprocessable()->assertJsonValidationErrors('parent');
    expect($bucket->writes)->toBe([]);
    $this->actingAs($linked)->postJson($endpoint, $copy)->assertOk()->assertJsonPath('path', 'Beispielordner');
    foreach ($files as $suffix => $body) {
        expect($bucket->objects[$root.'Beispielordner/'.$suffix]['body'])->toBe($body)
            ->and($bucket->objects[$root.'Zwischenordner/Beispielordner/'.$suffix]['body'])->toBe($body);
    }
    $this->postJson($endpoint, array_replace($copy, ['source' => 'Anderer/Beispielordner']))->assertConflict();
    expect($bucket->objects[$root.'Anderer/Beispielordner/Nachbar.txt']['body'])->toBe('untouched')
        ->and(array_column($bucket->writes, 0))->toBe(array_fill(0, 4, 'put'));
});

it('moves Excel from Oberordner to the personal root, preserving its tree and other accounts', function (): void {
    [$owner, $linked, $root, $bucket] = personalFolderFixture();
    $foreign = personalFolderAccount();
    $outside = "Users/{$foreign->id}/Explorer/Excel/Extern.txt";
    $source = $root.'Oberordner/Excel/';
    $target = $root.'Excel/';
    $bucket->add($root.'Oberordner/');
    $bucket->add($source);
    $bucket->add($source.'Eins.txt', 'first');
    $bucket->add($source.'Mappe/Zwei.txt', 'second');
    $bucket->add($outside, 'outside');
    $bucket->add($root.'Anderer/Excel/Konflikt.txt', 'untouched');

    $endpoint = route('admin.ovh-storage-explorer.transfer-entry');
    $move = ['source' => 'Oberordner/Excel', 'parent' => '', 'file' => false, 'action' => 'move'];
    $this->actingAs($owner)->postJson($endpoint, array_replace($move, ['parent' => 'Oberordner']))->assertUnprocessable();
    $this->postJson($endpoint, array_replace($move, ['parent' => 'Oberordner/Excel/Mappe']))->assertUnprocessable();
    $this->actingAs($foreign)->postJson($endpoint, $move)->assertNotFound();
    expect($bucket->writes)->toBe([]);

    $this->actingAs($linked)->postJson($endpoint, $move)->assertOk()->assertJsonPath('path', 'Excel')
        ->assertJsonPath('operation_status.action', 'move')->assertJsonPath('operation_status.phase', 'done')
        ->assertJsonPath('operation_status.source', 'Oberordner/Excel')->assertJsonPath('operation_status.target', 'Excel');
    $this->postJson($endpoint, array_replace($move, ['source' => 'Anderer/Excel']))->assertConflict();
    expect(array_keys($bucket->objects))->toEqualCanonicalizing([
        $root, $root.'Oberordner/', $target, $target.'Eins.txt', $target.'Mappe/Zwei.txt', $outside, $root.'Anderer/Excel/Konflikt.txt',
    ])->and($bucket->objects[$target.'Eins.txt']['body'])->toBe('first')
        ->and($bucket->objects[$target.'Mappe/Zwei.txt']['body'])->toBe('second')
        ->and($bucket->objects[$outside]['body'])->toBe('outside')
        ->and(array_column($bucket->writes, 0))->toBe(['put', 'put', 'put', 'delete', 'delete', 'delete']);
});

it('reconciles an obsolete shared transfer and allows the reverse move', function (): void {
    [$owner, $linked, $root, $bucket] = personalFolderFixture();
    $bucket->add($root.'Mappe/');
    $bucket->add($root.'Mappe/Beispiel/');
    $bucket->add($root.'Mappe/Beispiel/Inhalt.txt', 'verified content');
    Cache::store('file')->forever(OvhPersonalOperationJournal::legacyKeyFor(rtrim($root, '/')), [
        'source' => 'Beispiel', 'target' => 'Mappe/Beispiel', 'action' => 'move', 'phase' => 'copy', 'file' => false,
        'token' => (string) Str::uuid(), 'copies' => [],
        'objects' => [
            $root.'Beispiel/' => ['etag' => '"'.md5('').'"', 'bytes' => 0],
            $root.'Beispiel/Inhalt.txt' => ['etag' => '"'.md5('verified content').'"', 'bytes' => 16],
        ],
    ]);

    $index = route('admin.ovh-storage-explorer.index');
    $this->actingAs($linked)->getJson($index.'?personal=1')->assertOk()->assertJsonPath('pending_rename', null)
        ->assertJsonPath('operation_status.phase', 'conflict')->assertJsonPath('personal.folders', ['Mappe', 'Mappe/Beispiel']);
    $client = app(OvhProductionStorage::class)->disk(app('filesystem'), [])->getClient();
    expect((new OvhPersonalOperationJournal($client, rtrim($root, '/')))->transfer()['phase'])->toBe('copy');

    $this->actingAs($owner)->getJson($index)->assertOk();
    $this->actingAs($linked)->getJson($index)->assertOk()->assertJsonPath('pending_rename', null)
        ->assertJsonPath('operation_status.phase', 'conflict')
        ->assertJsonPath('personal.folders', ['Mappe', 'Mappe/Beispiel']);
    expect($bucket->writes)->toBe([]);

    $this->postJson(route('admin.ovh-storage-explorer.transfer-entry'), [
        'source' => 'Mappe/Beispiel', 'parent' => '', 'file' => false, 'action' => 'move',
    ])->assertOk()->assertJsonPath('operation_status.phase', 'done')->assertJsonPath('operation_status.target', 'Beispiel');
    expect($bucket->objects[$root.'Beispiel/Inhalt.txt']['body'])->toBe('verified content')
        ->and($bucket->objects)->not->toHaveKey($root.'Mappe/Beispiel/Inhalt.txt');
});

it('allows only one writer when two devices read the same storage status', function (): void {
    [, , $root, $bucket] = personalFolderFixture();
    $client = app(OvhProductionStorage::class)->disk(app('filesystem'), [])->getClient();
    $personalRoot = rtrim($root, '/');
    $first = new OvhPersonalOperationJournal($client, $personalRoot);
    $second = new OvhPersonalOperationJournal($client, $personalRoot);

    $first->locked(function () use ($client, $personalRoot, $second): void {
        $live = new OvhPersonalOperationJournal($client, $personalRoot);
        expect($live->view()['operation_status']['busy'])->toBeTrue();
        expect(fn () => $second->locked(fn () => throw new LogicException('Both clients acquired the lock.')))
            ->toThrow(HttpException::class, 'Der Speicherstatus wurde auf einem anderen Gerät aktualisiert.');
    });

    $current = new OvhPersonalOperationJournal($client, $personalRoot);
    expect($current->view()['operation_status'])->toBeNull()->and($bucket->writes)->toBe([]);
});
