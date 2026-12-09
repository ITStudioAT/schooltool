<?php

use App\Jobs\RunOvhStorageTest;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\OvhAutomaticStorageTest;
use App\Services\OvhBucketInventory;
use App\Services\OvhPersonalOperationJournal;
use App\Services\OvhProductionStorage;
use App\Services\OvhStorageExplorer;
use App\Services\OvhStorageTest;
use App\Services\TeachingWorkSubmissions;
use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function ovhStorageTestUser(string $role = 'super_admin'): User
{
    $school = School::factory()->create();
    $year = Schoolyear::factory()->create(['school_id' => $school->id]);
    $user = User::factory()->create(['school_id' => $school->id, 'schoolyear_id' => $year->id, 'is_active' => true]);
    $user->assignRole(Role::findOrCreate($role, 'web'));

    return $user;
}

function configureOvhStorageTest(): void
{
    config([
        'filesystems.disks.ovh_test.key' => 'fake-placeholder',
        'filesystems.disks.ovh_test.secret' => 'fake-placeholder',
        'filesystems.disks.ovh_test.bucket' => 'local-storage-fixture',
        'filesystems.disks.ovh_test.endpoint' => 'https://storage.example.test',
        'filesystems.disks.ovh_test.region' => 'eu-west-par',
    ]);
}

function missingOvhOperationJournal(CommandInterface $command): never
{
    expect($command->getName())->toBe('GetObject')
        ->and($command['Key'])->toStartWith(OvhPersonalOperationJournal::PREFIX);

    throw new AwsException('Synthetic missing status', $command, ['response' => new Response(404)]);
}

function ovhInventoryFixture(array $responses): MockHandler
{
    configureOvhStorageTest();
    config([
        'cache.stores.file' => ['driver' => 'array'],
        'filesystems.disks.ovh_test.bucket' => OvhStorageTest::BUCKET,
        'filesystems.disks.ovh_test.endpoint' => OvhStorageTest::ENDPOINT,
    ]);
    Cache::purge('file');
    $handler = new MockHandler($responses);
    Storage::set(OvhStorageTest::DISK, Storage::build([...config('filesystems.disks.ovh_test'), 'handler' => $handler]));

    return $handler;
}

test('an OVH recovery write is conditional and preserves a concurrently present object', function (bool $present): void {
    configureOvhStorageTest();
    $handler = new MockHandler([function ($command, $request) use ($present) {
        expect($command->getName())->toBe('PutObject')
            ->and($request->getHeaderLine('If-None-Match'))->toBe('*')
            ->and($request->getHeaderLine('x-amz-server-side-encryption'))->toBe('AES256')
            ->and($request->hasHeader('x-amz-acl'))->toBeFalse()
            ->and((string) $request->getBody())->toBe('fixture');

        return $present ? new AwsException('Precondition failed', $command, [
            'response' => new Response(412),
            'code' => 'PreconditionFailed',
        ]) : new Result;
    }]);
    Storage::set(TeachingWorkSubmissions::OVH_DISK, Storage::build([...config('filesystems.disks.ovh_test'), 'handler' => $handler]));
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, 'fixture');
    rewind($stream);
    try {
        expect(app(OvhProductionStorage::class)->restoreMissingSubmission('teaching/work_submissions/1/1/fixture', $stream, 7))->toBe(! $present);
    } finally {
        fclose($stream);
    }
})->with([false, true]);

test('only superadmins can refresh the production explorer and a failed refresh retains the last complete index', function () {
    $superAdmin = ovhStorageTestUser();
    $ordinaryAdmin = ovhStorageTestUser('admin');
    config(['cache.stores.file' => ['driver' => 'array']]);
    Cache::purge('file');
    $root = OvhProductionStorage::BUCKET;
    $handler = new MockHandler([
        new Result([
            'IsTruncated' => true,
            'NextContinuationToken' => 'second-page',
            'Contents' => [['Key' => 'Unterricht/Öbungen/Änderung.pdf', 'Size' => '123', 'LastModified' => new DateTimeImmutable('@1796566220')]],
        ]),
        function ($command) use ($root): Result {
            expect($command->getName())->toBe('ListObjectsV2')->and($command['Bucket'])->toBe($root)
                ->and($command['ContinuationToken'])->toBe('second-page');

            return new Result(['Contents' => [['Key' => 'Leerer Ordner/', 'Size' => '0'], ['Key' => 'datei.txt', 'Size' => '5']]]);
        },
        function () use (&$old, $superAdmin): Result {
            $explorer = app(OvhStorageExplorer::class);
            expect($explorer->overview($superAdmin, true))->toMatchArray(['refreshing' => true, 'snapshot' => $old]);
            expect($explorer->overview($superAdmin))->toMatchArray(['refreshing' => true, 'snapshot' => $old]);

            return new Result(['Contents' => [['Key' => 'Unterricht/Neu/datei.txt', 'Size' => '7']]]);
        },
        new RuntimeException('provider-error-contains-private-path'),
        new Result(['Contents' => []]),
    ]);
    $disk = Storage::build([
        'driver' => 's3', 'bucket' => $root, 'region' => 'eu-west-par',
        'endpoint' => 'https://storage.example.test', 'key' => 'fixture', 'secret' => 'fixture',
        'handler' => $handler,
    ]);
    $this->mock(OvhProductionStorage::class)->shouldReceive('disk')->times(4)->andReturn($disk);
    $endpoint = route('admin.ovh-storage-explorer.index');
    $forceRefresh = route('admin.ovh-storage-explorer.index', ['refresh' => 1]);
    $this->getJson($endpoint)->assertUnauthorized();
    $this->getJson($forceRefresh)->assertUnauthorized();
    $this->get('/admin/speicher/ovh-explorer')->assertRedirect(route('login'));
    $this->get('/admin/speicher/meine-daten')->assertRedirect(route('login'));
    $this->actingAs($ordinaryAdmin)->getJson($endpoint)->assertForbidden();
    $this->getJson($forceRefresh)->assertForbidden();
    $this->get('/admin/speicher/meine-daten')->assertForbidden();
    $this->travelTo(now()->startOfSecond());
    $this->actingAs($superAdmin)->getJson($endpoint)->assertOk()
        ->assertJsonPath('snapshot', null)->assertJsonPath('refreshing', true)->assertHeader('Cache-Control', 'no-store, private');
    $old = $this->getJson($endpoint)->assertOk()
        ->assertJsonPath('refreshing', false)
        ->assertJsonPath('snapshot.folders', ['Unterricht', 'Unterricht/Öbungen', 'Leerer Ordner'])
        ->assertJsonPath('snapshot.files.0.modified_at', 1796566220)
        ->assertJsonPath('snapshot.files.0.bytes', 123)
        ->assertJsonPath('snapshot.files.1.path', 'datei.txt')->json('snapshot');

    $this->getJson($forceRefresh)->assertOk()->assertJsonPath('snapshot', $old)->assertJsonPath('refreshing', true);
    $new = $this->getJson($endpoint)->assertOk()
        ->assertJsonPath('snapshot.folders', ['Unterricht', 'Unterricht/Neu'])
        ->assertJsonPath('snapshot.files.0.path', 'Unterricht/Neu/datei.txt')
        ->assertJsonPath('snapshot.captured_at', $old['captured_at'])->json('snapshot');
    expect($new['revision'])->not->toBe($old['revision']);
    $this->getJson($forceRefresh)->assertOk()->assertJsonPath('snapshot', $new)->assertJsonPath('refreshing', true);
    $this->getJson($endpoint)->assertOk()->assertJsonPath('snapshot', $new)->assertJsonPath('failed_at', now()->timestamp)
        ->assertJsonPath('refreshing', false)->assertDontSee('provider-error-contains-private-path');
    $this->travel(30)->seconds();
    $this->getJson($endpoint)->assertOk()->assertJsonPath('snapshot', $new)->assertJsonPath('refreshing', true);
    $this->getJson($endpoint)->assertOk()->assertJsonPath('snapshot.folders', [])->assertJsonPath('snapshot.files', [])
        ->assertJsonPath('failed_at', null);
    expect(count($handler))->toBe(0);
});

test('downloads general and personal files without exposing another personal folder', function (): void {
    $owner = ovhStorageTestUser();
    $other = ovhStorageTestUser();
    $ordinaryAdmin = ovhStorageTestUser('admin');
    $path = 'Materialien/Übung + Original.pdf ';
    $body = str_repeat('original', 12000);
    $download = fn (string $key): Closure => function (CommandInterface $command) use ($key, $body): Result {
        expect($command->getName())->toBe('GetObject')->and($command['Key'])->toBe($key);

        return new Result(['Body' => Utils::streamFor($body), 'ContentLength' => strlen($body)]);
    };
    $root = "Users/{$owner->id}/Explorer/";
    $handler = ovhInventoryFixture([
        $download($path),
        function (CommandInterface $command) use ($root): Result {
            expect($command->getName())->toBe('ListObjectsV2')->and($command['Prefix'])->toBe($root);

            return new Result(['Contents' => [['Key' => $root.'Ordner/']]]);
        },
        $download($root.$path),
    ]);
    $this->mock(OvhProductionStorage::class)->shouldReceive('disk')->twice()
        ->andReturn(Storage::disk(OvhStorageTest::DISK));
    $general = route('admin.ovh-storage-explorer.download-file', ['path' => $path]);
    $personal = route('admin.ovh-storage-explorer.download-file', ['path' => $path, 'personal' => 1]);
    $this->getJson($general)->assertUnauthorized();
    $this->actingAs($ordinaryAdmin)->getJson($general)->assertForbidden();
    $this->actingAs($owner)->getJson(route('admin.ovh-storage-explorer.download-file', ['path' => "Users/{$other->id}/Explorer/Datei.txt"]))
        ->assertNotFound();
    $this->getJson(route('admin.ovh-storage-explorer.download-file', ['path' => '../Datei.txt', 'personal' => 1]))
        ->assertNotFound();
    foreach ([$general, $personal] as $url) {
        $response = $this->get($url)->assertOk()->assertDownload()
            ->assertHeader('Cache-Control', 'no-store, private')->assertStreamedContent($body);
        expect($response->headers->get('Content-Disposition'))
            ->toContain("filename*=utf-8''".rawurlencode(basename($path)));
    }
    expect(count($handler))->toBe(0);
});

test('the production explorer only returns the signed-in superadmin’s personal folder from the shared inventory', function () {
    $owner = ovhStorageTestUser();
    $other = ovhStorageTestUser();
    $ownerRoot = "Users/{$owner->id}/Explorer/";
    $otherRoot = "Users/{$other->id}/Explorer/";

    config(['cache.stores.file' => ['driver' => 'array']]);
    Cache::purge('file');
    $bucket = OvhProductionStorage::BUCKET;
    $disk = Storage::build([
        'driver' => 's3', 'bucket' => $bucket, 'region' => 'eu-west-par',
        'endpoint' => 'https://storage.example.test', 'key' => 'fixture', 'secret' => 'fixture',
        'handler' => new MockHandler([new Result(['Contents' => [
            ['Key' => $ownerRoot.'Notizen/Konzept.txt', 'Size' => 12],
            ['Key' => $otherRoot, 'Size' => 0],
            ['Key' => "Users/{$owner->id}/Explorer-Archiv/Alt.txt", 'Size' => 6],
            ['Key' => "Users/{$owner->id}0/Explorer/Fremd.txt", 'Size' => 5],
            ['Key' => 'Users-Archiv/Allgemein.txt', 'Size' => 7],
            ['Key' => OvhPersonalOperationJournal::PREFIX.'test/status.json', 'Size' => 2],
        ]]), missingOvhOperationJournal(...), missingOvhOperationJournal(...)]),
    ]);
    $this->mock(OvhProductionStorage::class)->shouldReceive('disk')->times(3)->andReturn($disk);
    $endpoint = route('admin.ovh-storage-explorer.index');
    $this->actingAs($owner)->getJson($endpoint)->assertOk()->assertJsonPath('personal', null);

    $this->getJson(route('admin.ovh-storage-explorer.index', ['path' => $otherRoot, 'user_id' => $other->id]))
        ->assertOk()
        ->assertJsonPath('snapshot.folders', ['Users-Archiv'])
        ->assertJsonPath('snapshot.files.0.path', 'Users-Archiv/Allgemein.txt')
        ->assertJsonPath('personal.folders', ['Notizen'])
        ->assertJsonPath('personal.files', [['path' => 'Notizen/Konzept.txt', 'bytes' => 12, 'modified_at' => null]])
        ->assertDontSee('Explorer-Archiv')
        ->assertDontSee('Fremd.txt');

    $this->actingAs($other)->getJson(route('admin.ovh-storage-explorer.index', ['path' => $ownerRoot, 'user_id' => $owner->id]))
        ->assertOk()
        ->assertJsonPath('snapshot.folders', ['Users-Archiv'])
        ->assertJsonPath('personal', ['folders' => [], 'files' => []])
        ->assertDontSee('Konzept.txt');
});

test('Meine Daten reads and refreshes only the canonical personal prefix', function () {
    $owner = ovhStorageTestUser();
    $linked = ovhStorageTestUser();
    $ordinaryAdmin = ovhStorageTestUser('admin');
    $owner->forceFill(['hopper_account_ids' => [$linked->id], 'confirmed_at' => now()])->save();
    $linked->forceFill(['hopper_account_ids' => [$owner->id], 'confirmed_at' => now()])->save();
    $prefix = "Users/{$owner->id}/Explorer/";
    $linkedPrefix = "Users/{$linked->id}/Explorer/";
    config(['cache.stores.file' => ['driver' => 'array']]);
    Cache::purge('file');

    $list = function (string $expectedPrefix, array $result, ?string $token = null): Closure {
        return function (CommandInterface $command) use ($expectedPrefix, $result, $token): Result {
            expect($command->getName())->toBe('ListObjectsV2')
                ->and($command['Prefix'])->toBe($expectedPrefix)
                ->and($command['ContinuationToken'])->toBe($token)
                ->and($command['@http']['timeout'])->toBeGreaterThan(0)->toBeLessThanOrEqual(4);

            return new Result($result);
        };
    };
    $handler = new MockHandler([
        $list($prefix, ['Contents' => [['Key' => $prefix, 'Size' => 0]], 'IsTruncated' => true, 'NextContinuationToken' => 'next']),
        $list($prefix, ['Contents' => [['Key' => $prefix.'Test/Alt.txt', 'Size' => 2]]], 'next'),
        missingOvhOperationJournal(...),
        $list($linkedPrefix, []),
        $list($prefix, ['Contents' => [['Key' => $prefix.'Test/Neu.txt', 'Size' => 3]]]),
        missingOvhOperationJournal(...),
        $list($prefix, ['Contents' => [['Key' => $linkedPrefix.'Vertraulich.txt', 'Size' => 1]]]),
    ]);
    $disk = Storage::build([
        'driver' => 's3', 'bucket' => OvhProductionStorage::BUCKET, 'region' => 'eu-west-par',
        'endpoint' => 'https://storage.example.test', 'key' => 'fixture', 'secret' => 'fixture', 'handler' => $handler,
    ]);
    $this->mock(OvhProductionStorage::class)->shouldReceive('disk')->times(3)->andReturn($disk);
    $url = route('admin.ovh-storage-explorer.index', ['personal' => 1, 'user_id' => $linked->id]);

    $this->getJson($url)->assertUnauthorized();
    $this->actingAs($ordinaryAdmin)->getJson($url)->assertForbidden();
    $this->actingAs($owner)->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonStructure(['captured_at'])->assertJsonPath('personal.folders', ['Test'])
        ->assertJsonPath('personal.files.0.path', 'Test/Alt.txt')->assertJsonMissingPath('snapshot');
    $this->actingAs($linked)->getJson($url.'&refresh=1')->assertOk()
        ->assertJsonPath('personal.files.0.path', 'Test/Neu.txt')->assertDontSee('Alt.txt');
    $this->actingAs($owner)->getJson($url.'&refresh=1')->assertServiceUnavailable()
        ->assertJsonPath('message', 'Der persönliche Ordner konnte nicht gelesen werden. Versuche es erneut.')
        ->assertDontSee('Vertraulich.txt');
    expect(count($handler))->toBe(0);
});

test('direct logins and Hopp use the same Explorer when the school accounts are mutually linked', function () {
    $owner = ovhStorageTestUser();
    $linked = ovhStorageTestUser();
    $unlinked = ovhStorageTestUser();
    $owner->forceFill(['hopper_account_ids' => [$linked->id], 'confirmed_at' => now()])->save();
    $linked->forceFill(['hopper_account_ids' => [$owner->id], 'confirmed_at' => now()])->save();
    expect($owner->school_id)->not->toBe($linked->school_id);

    config(['cache.stores.file' => ['driver' => 'array']]);
    Cache::purge('file');
    $bucket = OvhProductionStorage::BUCKET;
    $ownerRoot = "Users/{$owner->id}/Explorer/";
    $disk = Storage::build([
        'driver' => 's3', 'bucket' => $bucket, 'region' => 'eu-west-par',
        'endpoint' => 'https://storage.example.test', 'key' => 'fixture', 'secret' => 'fixture',
        'handler' => new MockHandler([
            new Result(['Contents' => [['Key' => $ownerRoot.'Mein Entwurf.txt', 'Size' => 12]]]),
            ...array_fill(0, 4, missingOvhOperationJournal(...)),
        ]),
    ]);
    $this->mock(OvhProductionStorage::class)->shouldReceive('disk')->times(5)->andReturn($disk);
    $endpoint = route('admin.ovh-storage-explorer.index');
    $this->actingAs($owner)->getJson($endpoint)->assertOk();
    $personal = $this->getJson($endpoint)->assertOk()
        ->assertJsonPath('personal.files.0.path', 'Mein Entwurf.txt')
        ->assertJsonPath('snapshot.files', [])->json('personal');

    $this->actingAs($linked)->getJson($endpoint)->assertOk()->assertJsonPath('personal', $personal);
    $this->postJson('/api/admin/hopper_accounts/switch', ['target_user_id' => $owner->id])->assertNoContent();
    expect(Auth::guard('web')->id())->toBe($owner->id);
    Auth::guard('sanctum')->forgetUser();
    $this->getJson($endpoint)->assertOk()->assertJsonPath('personal', $personal);
    $this->postJson('/api/admin/hopper_accounts/switch', ['target_user_id' => $linked->id])->assertNoContent();
    expect(Auth::guard('web')->id())->toBe($linked->id);
    Auth::guard('sanctum')->forgetUser();
    $this->getJson($endpoint)->assertOk()->assertJsonPath('personal', $personal);

    $this->actingAs($unlinked)->getJson(route('admin.ovh-storage-explorer.index', ['path' => $ownerRoot, 'user_id' => $owner->id]))
        ->assertOk()->assertJsonPath('personal', null)->assertDontSee('Mein Entwurf.txt');
    $this->postJson('/api/admin/hopper_accounts/switch', ['target_user_id' => $owner->id])->assertForbidden();

    $linked->forceFill(['is_2fa' => true])->save();
    $this->actingAs($linked)->getJson($endpoint)->assertOk()->assertJsonPath('personal', null);
    $linked->forceFill(['is_2fa' => false])->save();
    $owner->forceFill(['hopper_account_ids' => []])->save();
    $this->getJson($endpoint)->assertOk()->assertJsonPath('personal', null);
});

test('reports the visible inventory across S3 pages without disclosing object names', function () {
    $prefix = OvhStorageTest::PREFIX.'/';
    $handler = ovhInventoryFixture([
        new Result([
            'IsTruncated' => true,
            'NextContinuationToken' => 'page-two',
            'Contents' => [
                ['Key' => $prefix.'top.bin', 'Size' => 100],
                ['Key' => $prefix.'group/sub/first.bin', 'Size' => 200],
            ],
        ]),
        new Result([
            'IsTruncated' => false,
            'Contents' => [
                ['Key' => $prefix.'group/sub/second.bin', 'Size' => 100],
                ['Key' => $prefix.'group/', 'Size' => 0],
                ['Key' => $prefix.'empty/', 'Size' => 0],
                ['Key' => $prefix.'parent/empty/', 'Size' => 11],
                ['Key' => $prefix, 'Size' => 0],
            ],
        ]),
    ]);
    $inventory = route('admin.ovh-storage-test.inventory');
    $this->getJson($inventory)->assertUnauthorized();
    $this->actingAs(ovhStorageTestUser('admin'))->getJson($inventory)->assertForbidden();
    $this->actingAs(ovhStorageTestUser());

    $this->getJson(route('admin.ovh-storage-test.index', ['include_runs' => 0]))->assertOk()
        ->assertJsonPath('configured', true)->assertJsonPath('runs', []);
    expect($handler->getLastCommand())->toBeNull();

    $result = $this->getJson($inventory)->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertDontSee('second.bin')
        ->assertDontSee('parent/empty')
        ->assertDontSee('page-two')
        ->assertJsonPath('status', 'current')
        ->assertJsonPath('snapshot.folders', 5)
        ->assertJsonPath('snapshot.files', 3)
        ->assertJsonPath('snapshot.bytes', 411)
        ->json('snapshot');
    $command = $handler->getLastCommand();
    expect($command->getName())->toBe('ListObjectsV2')
        ->and($command['Prefix'])->toBe($prefix)
        ->and($command['ContinuationToken'])->toBe('page-two');
    $this->getJson($inventory)->assertJsonPath('snapshot', $result);
    expect($handler->getLastCommand())->toBe($command);

    $this->travel(46)->seconds();
    $lock = Cache::store('file')->lock('ovh-test-inventory:scan', 120);
    expect($lock->get())->toBeTrue();
    try {
        $this->getJson($inventory)->assertJsonPath('status', 'stale')->assertJsonPath('snapshot', $result);
        expect($handler->getLastCommand())->toBe($command);
    } finally {
        $lock->release();
    }

    $handler->append(new Result(['IsTruncated' => true, 'NextContinuationToken' => 'failed-page']), new RuntimeException('fixture-only-provider-detail'));
    $this->getJson($inventory)->assertJsonPath('status', 'stale')->assertJsonPath('snapshot', $result)
        ->assertDontSee('fixture-only-provider-detail');
});

test('distinguishes an unavailable inventory from a successfully read empty test area', function () {
    $handler = ovhInventoryFixture([new RuntimeException('fixture-only-provider-detail'), new Result(['IsTruncated' => false])]);
    $this->actingAs(ovhStorageTestUser());
    $inventory = route('admin.ovh-storage-test.inventory');
    $this->getJson($inventory)->assertOk()
        ->assertJsonPath('status', 'unavailable')->assertJsonPath('snapshot', null)->assertDontSee('fixture-only-provider-detail');

    $this->travel(15)->seconds();
    $this->getJson($inventory)->assertOk()
        ->assertJsonPath('status', 'current')
        ->assertJsonPath('snapshot.folders', 0)
        ->assertJsonPath('snapshot.files', 0)
        ->assertJsonPath('snapshot.bytes', 0);
    expect($handler->getLastCommand()['Prefix'])->toBe(OvhStorageTest::PREFIX.'/');
});

test('reads new objects after the idle refresh interval without starting a test', function () {
    $prefix = OvhStorageTest::PREFIX.'/';
    $handler = ovhInventoryFixture([new Result, new Result([
        'Contents' => [['Key' => $prefix.'external/item.bin', 'Size' => 80]],
    ])]);
    $this->actingAs(ovhStorageTestUser());
    $inventory = route('admin.ovh-storage-test.inventory');
    $this->getJson($inventory)->assertJsonPath('snapshot.files', 0);
    $first = $handler->getLastCommand();
    $this->travel(14)->seconds();
    $this->getJson($inventory)->assertJsonPath('snapshot.files', 0);
    expect($handler->getLastCommand())->toBe($first);
    $this->travel(1)->second();
    $this->getJson($inventory)->assertJsonPath('snapshot.files', 1)->assertJsonPath('snapshot.bytes', 80);
});

test('refreshes the visible inventory during a real run state and on phase changes with a shared minimum interval', function () {
    $prefix = OvhStorageTest::PREFIX.'/';
    $handler = ovhInventoryFixture([
        new Result,
        new Result(['Contents' => [['Key' => $prefix.'standard-test/a.bin', 'Size' => 80]]]),
        new Result(['Contents' => [
            ['Key' => $prefix.'standard-test/a.bin', 'Size' => 80],
            ['Key' => $prefix.'standard-test/b.bin', 'Size' => 120],
        ]]),
        new Result,
    ]);
    $this->actingAs(ovhStorageTestUser());
    config(['queue.default' => 'database']);
    Queue::fake();
    app()->instance('env', 'local');
    try {
        $run = $this->postJson(route('admin.ovh-storage-test.start-automatic'))->assertAccepted()->json('suite');
        $inventory = route('admin.ovh-storage-test.inventory');
        $this->getJson($inventory)->assertJsonPath('snapshot.files', 0);
        $firstRequest = $handler->getLastCommand();
        $cache = Cache::store('file');
        $key = 'ovh-test-automatic-run:'.$run['phases']['standard']['id'];
        $phase = $cache->get($key);
        $phase['steps']['upload'] = ['status' => 'running'];
        $cache->put($key, $phase);

        $this->getJson($inventory)->assertJsonPath('snapshot.files', 0);
        expect($handler->getLastCommand())->toBe($firstRequest);
        $this->travel(3)->seconds();
        $this->getJson($inventory)->assertJsonPath('snapshot.files', 1)->assertJsonPath('snapshot.bytes', 80);

        $this->travel(7)->seconds();
        $this->getJson($inventory)->assertJsonPath('snapshot.files', 1);
        $this->travel(1)->second();
        $this->getJson($inventory)->assertJsonPath('snapshot.files', 2)->assertJsonPath('snapshot.bytes', 200);

        $phase['steps']['upload'] = ['status' => 'success'];
        $phase['steps']['cleanup'] = ['status' => 'success'];
        $cache->put($key, $phase);
        $this->travel(3)->seconds();
        $this->getJson($inventory)->assertJsonPath('snapshot.files', 0)->assertJsonPath('snapshot.bytes', 0);
    } finally {
        app()->instance('env', 'testing');
    }
});

test('captures the completed standard objects before deletion and the next baseline afterwards', function () {
    $prefix = OvhStorageTest::PREFIX.'/';
    $objects = [];
    $order = [];
    $handler = function ($command) use ($prefix, &$objects, &$order): Result {
        switch ($command->getName()) {
            case 'PutObject':
                $order[] = 'put';
                $objects[$command['Key']] = stream_get_contents($command['Body']);

                return new Result;
            case 'GetObject':
                return new Result(['Body' => Utils::streamFor($objects[$command['Key']])]);
            case 'DeleteObjects':
                $order[] = 'delete';
                foreach ($command['Delete']['Objects'] as $object) {
                    unset($objects[$object['Key']]);
                }

                return new Result;
            case 'CreateMultipartUpload':
                $order[] = 'multipart';
                throw new AwsException('fixture rejects the large upload', $command, [
                    'response' => new Response(403),
                ]);
            case 'ListObjectsV2':
                if ($command['Prefix'] === $prefix) {
                    $order[] = 'inventory';
                    $this->travel(10)->seconds();
                }
                $listing = [];
                foreach ($objects as $key => $body) {
                    if (str_starts_with($key, $command['Prefix'])) {
                        $listing[] = ['Key' => $key, 'Size' => strlen($body)];
                    }
                }

                return new Result(['Contents' => $listing]);
            default:
                throw new RuntimeException('unexpected fixture operation');
        }
    };
    ovhInventoryFixture(array_fill(0, 25, $handler));
    $owner = ovhStorageTestUser();
    $this->actingAs($owner);
    config(['queue.default' => 'database']);
    Queue::fake();
    app()->instance('env', 'local');
    try {
        $overview = route('admin.ovh-storage-test.automatic-overview');
        $suite = $this->postJson(route('admin.ovh-storage-test.start-automatic'))->assertAccepted()
            ->assertJsonPath('inventory.standard_before', null)->assertJsonPath('inventory.large_before_cleanup', null)->json('suite');
        $cache = Cache::store('file');
        $key = 'ovh-test-automatic-run:'.$suite['phases']['standard']['id'];
        $phase = $cache->get($key);
        $phase['files'] = array_slice($phase['files'], 0, 2);
        foreach ($phase['files'] as &$file) {
            $file['bytes'] = 16;
        }
        unset($file);
        $cache->put($key, $phase);
        app(OvhAutomaticStorageTest::class)->execute($owner->id, $suite['id']);

        $state = $this->getJson($overview)->assertOk()
            ->assertJsonPath('suite.status', 'failed')
            ->assertJsonPath('suite.preflight.status', 'success')
            ->assertJsonPath('suite.phases.standard.steps.cleanup.status', 'success')
            ->assertJsonPath('inventory.standard_before.snapshot.bytes', 0)
            ->assertJsonPath('inventory.standard_before_cleanup.snapshot.bytes', 32)
            ->assertJsonPath('inventory.standard_before_cleanup.snapshot.files', 2)
            ->assertJsonPath('inventory.standard_before_cleanup.snapshot.folders', 7)
            ->assertJsonPath('inventory.large_before.snapshot.files', 0)
            ->assertJsonPath('inventory.large_before_cleanup.status', 'aborted')->json('inventory');
        expect($order)->toBe(['inventory', 'put', 'put', 'inventory', 'delete', 'inventory', 'multipart']);
        expect($state['large_before']['snapshot']['captured_at'])->toBeGreaterThan($state['standard_before_cleanup']['snapshot']['captured_at']);
        $this->travel(2)->days();
        $this->getJson($overview)->assertJsonPath('suite', null)->assertJsonPath('inventory', $state);
    } finally {
        app()->instance('env', 'testing');
    }
});

test('only records a completed multipart object confirmed before cleanup and cleans up even if the listing fails', function (string $scenario) {
    $bucketPrefix = OvhStorageTest::PREFIX.'/';
    $object = '';
    $present = false;
    $operations = [];
    $bytes = 3 * 1024 ** 3;
    $handler = function ($command) use ($scenario, $bucketPrefix, $bytes, &$object, &$present, &$operations): Result {
        if ($command->getName() === 'DeleteObject' && $command['Key'] === $object) {
            $operations[] = 'delete';
            $present = false;

            return new Result;
        }
        if ($command->getName() !== 'ListObjectsV2') {
            throw new RuntimeException('unexpected fixture operation');
        }
        if ($command['Prefix'] === $bucketPrefix) {
            $operations[] = 'inventory';
            $this->travel(10)->seconds();
            if ($present && $scenario === 'unavailable') {
                throw new RuntimeException('fixture-only-private-key-name');
            }
        }
        if ($present && $scenario !== 'missing' && str_starts_with($object, $command['Prefix'])) {
            return new Result(['Contents' => [['Key' => $object, 'Size' => $scenario === 'wrong-size' ? 100 : $bytes]]]);
        }

        return new Result;
    };
    ovhInventoryFixture(array_fill(0, 8, $handler));
    $owner = ovhStorageTestUser();
    $this->actingAs($owner);
    config(['queue.default' => 'database']);
    Queue::fake();
    app()->instance('env', 'local');
    try {
        $suite = $this->postJson(route('admin.ovh-storage-test.start-automatic'))->assertAccepted()->json('suite');
        $cache = Cache::store('file');
        $key = 'ovh-test-automatic-run:'.$suite['id'];
        $state = $cache->get($key);
        $state['active_mode'] = 'large';
        $state['preflight']['status'] = 'success';
        $cache->put($key, $state);
        $key = 'ovh-test-automatic-run:'.$suite['phases']['standard']['id'];
        $standard = $cache->get($key);
        $standard['done'] = true;
        $cache->put($key, $standard);
        $inventory = app(OvhBucketInventory::class);
        $inventory->beginRun($suite['id']);
        $inventory->beforePhase($suite['id'], 'large');

        $phaseId = $suite['phases']['large']['id'];
        $key = 'ovh-test-automatic-run:'.$phaseId;
        $large = $cache->get($key);
        $large['steps']['upload']['status'] = 'success';
        $large['steps']['download']['status'] = 'running';
        $large['object_touched'] = true;
        $cache->put($key, $large);
        $object = $bucketPrefix.'large-test/'.$owner->id.'/'.$phaseId.'/synthetic-3-gib.bin';
        $present = true;
        app(OvhAutomaticStorageTest::class)->interrupted($owner->id, $suite['id']);

        $result = $this->getJson(route('admin.ovh-storage-test.automatic-overview'))->assertOk()
            ->assertJsonPath('suite.phases.large.steps.cleanup.status', 'success')
            ->assertJsonPath('inventory.large_before.snapshot.bytes', 0)
            ->assertDontSee('fixture-only-private-key-name');
        if ($scenario === 'visible') {
            $result->assertJsonPath('inventory.large_before_cleanup.snapshot.bytes', $bytes)
                ->assertJsonPath('inventory.large_before_cleanup.snapshot.files', 1)
                ->assertJsonPath('inventory.large_before_cleanup.snapshot.folders', 3);
        } else {
            $result->assertJsonPath('inventory.large_before_cleanup.snapshot', null)
                ->assertJsonPath('inventory.large_before_cleanup.status', $scenario === 'unavailable' ? 'unavailable' : 'incomplete');
        }
        expect($operations)->toBe(['inventory', 'inventory', 'delete'])->and($present)->toBeFalse();
    } finally {
        app()->instance('env', 'testing');
    }
})->with(['visible', 'missing', 'wrong-size', 'unavailable']);

test('preserves the valid baseline from older runs without substituting the old post-cleanup reading', function () {
    ovhInventoryFixture([]);
    $owner = ovhStorageTestUser();
    $this->actingAs($owner);
    app()->instance('env', 'local');
    try {
        Cache::store('file')->forever('ovh-test-inventory:last-run', [
            'run' => (string) Str::ulid(),
            'before' => ['status' => 'current', 'snapshot' => ['folders' => 1, 'files' => 1, 'bytes' => 30, 'captured_at' => 123]],
            'after' => ['status' => 'current', 'snapshot' => ['folders' => 0, 'files' => 0, 'bytes' => 0, 'captured_at' => 124]],
        ]);
        $result = $this->getJson(route('admin.ovh-storage-test.automatic-overview'))->assertOk()
            ->assertJsonPath('inventory.standard_before.snapshot.bytes', 30);
        foreach (['standard_before_cleanup', 'large_before', 'large_before_cleanup'] as $point) {
            $result->assertJsonPath("inventory.{$point}.status", 'not_recorded')
                ->assertJsonPath("inventory.{$point}.snapshot", null);
        }
        expect($result->json('inventory'))->toHaveCount(4);
    } finally {
        app()->instance('env', 'testing');
    }
});

test('preflights earlier test remnants under the run lock before capturing the new inventory', function (string $scenario) {
    $standard = OvhStorageTest::PREFIX.'/standard-test/';
    $large = OvhStorageTest::PREFIX.'/large-test/';
    $commands = [];
    $oldObject = null;
    $foreignObject = null;
    $oldPrefix = null;
    $uploadId = 'recorded-upload-id-fixture';
    $remaining = ! str_starts_with($scenario, 'multipart');
    $request = function ($command) use (&$commands, &$oldObject, &$oldPrefix, &$foreignObject, &$remaining, $standard, $large, $scenario): Result {
        $action = $command->getName();
        $prefix = $command['Prefix'];
        $commands[] = [$action, $command->toArray()];
        if ($action === 'AbortMultipartUpload' && $scenario === 'multipart-rejected') {
            throw new RuntimeException('fixture-only abort error');
        }
        if ($action === 'AbortMultipartUpload' && $scenario === 'multipart-gone') {
            throw new AwsException('fixture-only missing upload', $command, ['code' => 'NoSuchUpload']);
        }
        if (in_array($action, ['DeleteObjects', 'DeleteObject'], true) && $scenario !== 'delete-rejected') {
            $remaining = false;
        }
        if ($action !== 'ListObjectsV2') {
            return new Result;
        }
        if (! in_array($prefix, [$standard, $large, $oldPrefix, $oldObject, OvhStorageTest::PREFIX.'/'], true)) {
            throw new RuntimeException('fixture stops the new test at its connection check');
        }
        $contents = [];
        foreach (array_filter([$remaining ? $oldObject : null, $foreignObject]) as $key) {
            if (str_starts_with($key, $prefix)) {
                $contents[] = ['Key' => $key, 'Size' => $key === $foreignObject ? 7 : 100];
            }
        }

        return new Result(['Contents' => $contents]);
    };
    ovhInventoryFixture(array_fill(0, 15, $request));
    $owner = ovhStorageTestUser();
    $this->actingAs($owner);
    config(['queue.default' => 'database']);
    Queue::fake();
    app()->instance('env', 'local');
    try {
        $start = route('admin.ovh-storage-test.start-automatic');
        $overview = route('admin.ovh-storage-test.automatic-overview');
        $old = $this->postJson($start)->assertAccepted()->json('suite');
        $cache = Cache::store('file');
        $rootKey = 'ovh-test-automatic-run:'.$old['id'];
        $oldSuite = $cache->get($rootKey);
        $mode = str_starts_with($scenario, 'multipart') ? 'large' : 'standard';
        $phaseId = $old['phases'][$mode]['id'];
        $phaseKey = 'ovh-test-automatic-run:'.$phaseId;
        $phase = $cache->get($phaseKey);
        $oldPrefix = ($mode === 'large' ? $large : $standard).$owner->id.'/'.$phaseId.'/';
        $foreignObject = $oldPrefix.'behalten.txt';
        $oldObject = $oldPrefix.($mode === 'large' ? 'synthetic-3-gib.bin' : $phase['files'][0]['path']);
        $oldSuite['done'] = ! in_array($scenario, ['active', 'possibly-working'], true);
        $phase['done'] = $scenario !== 'active';
        $phase['began_at'] = time();
        if ($mode === 'large') {
            $phase['object_touched'] = true;
            if ($scenario === 'multipart-uncertain') {
                $phase['multipart_uncertain'] = true;
            } else {
                $phase['multipart_id'] = $uploadId;
            }
        } elseif ($scenario !== 'unknown') {
            $phase['files'][0]['touched'] = true;
        }
        $cache->put($rootKey, $oldSuite);
        $cache->put($phaseKey, $phase);
        $cache->forever('ovh-test-inventory:last-run', [
            'run' => $old['id'],
            'before' => ['snapshot' => ['folders' => 3, 'files' => 1, 'bytes' => 500, 'captured_at' => time()]],
        ]);

        if ($scenario === 'active') {
            $this->postJson($start)->assertConflict();
            expect($commands)->toBe([]);

            return;
        }

        $cache->restoreLock('ovh-test-automatic-active', $old['id'])->release();
        if ($scenario === 'multipart') {
            $cache->forever($phaseKey, $phase);
            $cache->forever('ovh-test-automatic-recovery', [$phaseId => true]);
            $this->travel(2)->days();
        }
        $run = $this->postJson($start)->assertAccepted()->json('suite.id');
        app(OvhAutomaticStorageTest::class)->execute($owner->id, $run);
        $result = $this->getJson($overview)->assertOk()->assertJsonPath('suite.status', 'failed')
            ->assertDontSee('behalten.txt')->assertDontSee($uploadId)->assertDontSee('fixture-only');
        expect(array_column($commands, 0))->not->toContain('PutObject', 'CreateMultipartUpload', 'ListMultipartUploads', 'ListParts');
        $writes = array_values(array_filter($commands, fn (array $entry) => $entry[0] !== 'ListObjectsV2'));
        $scopes = array_column(array_column($commands, 1), 'Prefix');

        if (in_array($scenario, ['standard', 'multipart', 'multipart-gone'], true)) {
            $result->assertJsonPath('suite.preflight.status', 'success')
                ->assertJsonPath('inventory.standard_before.snapshot.files', 1)->assertJsonPath('inventory.standard_before.snapshot.bytes', 7);
            $cleanupScope = $mode === 'large' ? $oldObject : $oldPrefix;
            expect(array_search($cleanupScope, $scopes, true))->toBeInt()->toBeLessThan(array_search(OvhStorageTest::PREFIX.'/', $scopes, true));
        } else {
            $result->assertJsonPath('suite.preflight.status', 'error')->assertJsonPath('inventory.standard_before.status', 'skipped')->assertJsonPath('inventory.large_before_cleanup.status', 'skipped')
                ->assertJsonPath('suite.phases.standard.status', 'skipped')->assertJsonPath('suite.phases.large.status', 'skipped');
            expect($scopes)->not->toContain(OvhStorageTest::PREFIX.'/');
        }
        if ($scenario === 'multipart-uncertain') {
            expect($writes)->toBe([]);
            $result->assertJsonPath('suite.preflight.message',
                'Ein früherer Multipart-Vorgang hat keine bestätigte Upload-ID. Sein Ende kann nicht geprüft werden.');
        } elseif ($mode === 'large') {
            expect($writes[0][0])->toBe('AbortMultipartUpload')
                ->and($writes[0][1]['Key'])->toBe($oldObject)->and($writes[0][1]['UploadId'])->toBe($uploadId);
            expect(array_column($writes, 0))->toBe($scenario === 'multipart-rejected' ? ['AbortMultipartUpload'] : ['AbortMultipartUpload', 'DeleteObject']);
        } elseif ($scenario === 'standard' || $scenario === 'delete-rejected') {
            expect(array_column($writes, 0))->toBe($scenario === 'standard' ? ['DeleteObjects'] : ['DeleteObjects', 'DeleteObject'])
                ->and($writes[0][1]['Delete']['Objects'])->toBe([['Key' => $oldObject]]);
            if ($scenario === 'delete-rejected') {
                expect($writes[1][1]['Key'])->toBe($oldObject);
            }
        } else {
            expect($writes)->toBe([]);
        }

        if ($scenario === 'possibly-working') {
            $result->assertJsonPath('suite.preflight.message', 'Ein früherer Test ist noch nicht sicher beendet. Sein Bestand bleibt erhalten.');
            expect($commands)->toBe([]);
        }
    } finally {
        app()->instance('env', 'testing');
    }
})->with(['standard', 'active', 'possibly-working', 'unknown', 'delete-rejected', 'multipart', 'multipart-rejected', 'multipart-gone', 'multipart-uncertain']);

test('production requires the private vault and queues the run on the isolated OVH worker', function () {
    $owner = ovhStorageTestUser();
    $normalAdmin = ovhStorageTestUser('admin');
    $originalStorage = storage_path();
    $testStorage = $originalStorage.'/framework/testing/ovh-'.Str::ulid();
    app()->useStoragePath($testStorage);
    $vault = storage_path(OvhStorageTest::ONLINE_VAULT);
    mkdir(dirname($vault), 0700, true);
    configureOvhStorageTest();
    $originalDisk = config('filesystems.default');
    config(['cache.stores.ovh-tests' => ['driver' => 'array'], 'queue.default' => 'redis']);
    Cache::purge('ovh-tests');
    Queue::fake();

    app()->instance('env', 'production');
    try {
        $start = route('admin.ovh-storage-test.start-automatic');
        $this->actingAs($owner)->postJson($start)->assertNotFound();
        $this->getJson(route('admin.ovh-storage-test.index'))->assertOk()->assertJsonPath('configured', false);

        $payload = ['version' => 1, 'bucket' => 'someone-elses-bucket', 'key' => 'fixture', 'secret' => 'fixture'];
        file_put_contents($vault, Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR)));
        chmod($vault, 0600);
        $this->postJson($start)->assertNotFound();

        $payload['bucket'] = OvhStorageTest::BUCKET;
        file_put_contents($vault, Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR)));
        $test = app(OvhStorageTest::class);
        expect($test->configured(['bucket' => OvhStorageTest::BUCKET, 'endpoint' => OvhStorageTest::ENDPOINT]))->toBeTrue()
            ->and($test->prefix('large-test'))->toBe('schooltool-ovh-test/v1/large-test/online')
            ->and(config('filesystems.default'))->toBe($originalDisk);

        $this->actingAs($normalAdmin)->postJson($start)->assertForbidden();
        $this->actingAs($owner)->postJson($start)->assertAccepted()
            ->assertJsonPath('suite.active_mode', 'standard')
            ->assertJsonPath('suite.phases.large.status', 'waiting');
        Queue::assertPushedOn(RunOvhStorageTest::ONLINE_QUEUE, RunOvhStorageTest::class,
            fn (RunOvhStorageTest $job): bool => $job->owner === $owner->id && $job->connection === 'redis');
    } finally {
        app()->instance('env', 'testing');
        Cache::purge('ovh-tests');
        app()->useStoragePath($originalStorage);
        if (is_file($vault)) {
            unlink($vault);
        }
        rmdir(dirname($vault));
        rmdir(dirname($vault, 2));
        rmdir($testStorage);
    }
});

test('only the owner can view a queued automatic test and a second run cannot start yet', function () {
    $owner = ovhStorageTestUser();
    $other = ovhStorageTestUser();
    $nonAdmin = ovhStorageTestUser('admin');
    configureOvhStorageTest();
    config([
        'cache.stores.file' => ['driver' => 'array'],
        'queue.default' => 'database',
        'filesystems.disks.ovh_test.bucket' => 'schooltool-s3-test-20261206',
        'filesystems.disks.ovh_test.endpoint' => 'https://s3.eu-west-par.io.cloud.ovh.net',
    ]);
    Cache::purge('file');
    Queue::fake();

    $start = route('admin.ovh-storage-test.start-automatic');
    $overview = route('admin.ovh-storage-test.automatic-overview');
    $this->actingAs($owner)->postJson($start)->assertNotFound();

    app()->instance('env', 'local');
    try {
        $this->actingAs($nonAdmin)->postJson($start)->assertForbidden();
        $result = $this->actingAs($owner)->postJson($start)->assertAccepted()
            ->assertJsonPath('active.mine', true)
            ->assertJsonPath('suite.active_mode', 'standard')
            ->assertJsonPath('suite.phases.standard.bytes', 96 * 1024 ** 2)
            ->assertJsonPath('suite.phases.large.status', 'waiting')
            ->assertJsonCount(120, 'suite.phases.standard.files')
            ->assertJsonMissingPath('suite.owner');
        expect(array_sum(array_column($result->json('suite.phases.standard.files'), 'bytes')))->toBe(96 * 1024 ** 2);
        $run = $result->json('suite.id');
        Queue::assertPushedOn('maintenance', RunOvhStorageTest::class,
            fn (RunOvhStorageTest $job): bool => $job->run === $run && $job->owner === $owner->id);

        $status = route('admin.ovh-storage-test.automatic-status', ['run' => $run]);
        $this->getJson($status)->assertOk()->assertJsonPath('id', $run);
        $this->getJson($overview)->assertOk()->assertJsonPath('suite.id', $run)->assertJsonPath('active.counts.total', 120);
        $this->actingAs($other)->getJson($status)->assertNotFound();
        $this->getJson($overview)->assertOk()->assertJsonPath('active.mine', false)->assertJsonMissingPath('active.id')
            ->assertJsonMissingPath('active.files')->assertJsonPath('suite', null);
        $this->postJson($start)->assertConflict();

        app(OvhAutomaticStorageTest::class)->interrupted($owner->id, $run);
        $this->actingAs($owner)->getJson($overview)->assertOk()
            ->assertJsonPath('active', null)->assertJsonPath('suite.status', 'failed')
            ->assertJsonPath('suite.phases.standard.steps.connection.status', 'error')
            ->assertJsonPath('suite.phases.large.status', 'skipped');
        $this->actingAs($other)->getJson($overview)->assertOk()
            ->assertJsonPath('active', null)->assertJsonPath('recent.standard.status', 'failed')
            ->assertJsonMissingPath('recent.standard.files');
    } finally {
        app()->instance('env', 'testing');
        Cache::purge('file');
    }
});

test('uploads, downloads byte-identical copies and deletes 104 mixed files in nested folders', function () {
    configureOvhStorageTest();
    $disk = Storage::fake(OvhStorageTest::DISK);
    $defaultDisk = Storage::fake(config('filesystems.default'));
    $defaultDisk->put('unrelated.txt', 'preserve');
    $owner = ovhStorageTestUser();
    $this->actingAs($owner)->withHeader('Accept', 'application/json');
    $run = $this->postJson(route('admin.ovh-storage-test.start'))->assertCreated()->json('id');
    $runPrefix = OvhStorageTest::PREFIX."/{$owner->id}/{$run}";
    $samples = [];

    for ($i = 0; $i < 104; $i++) {
        $extension = ['txt', 'json', 'csv', 'bin'][$i % 4];
        $name = "Prüfung-{$i}.{$extension}";
        $path = 'Ordner-'.($i % 4).'/Teil '.($i % 3)."/{$name}";
        $contents = match ($extension) {
            'txt' => "Datensatz {$i}\n",
            'json' => json_encode(['record' => $i], JSON_THROW_ON_ERROR),
            'csv' => "id,value\n{$i},probe\n",
            default => pack('N4', $i, 0, 255, 33000),
        };
        $response = $this->post(route('admin.ovh-storage-test.store', ['run' => $run]), [
            'file' => UploadedFile::fake()->createWithContent($name, $contents),
            'relative_path' => $path,
        ])->assertCreated()->assertJsonPath('file.path', $path);
        $samples[$path] = ['id' => $response->json('file.id'), 'name' => $name, 'contents' => $contents];
    }

    $this->getJson(route('admin.ovh-storage-test.index'))->assertOk()
        ->assertJsonPath('configured', true)
        ->assertJsonPath('runs.0.id', $run);
    $stored = $this->getJson(route('admin.ovh-storage-test.files', ['run' => $run]))
        ->assertOk()->assertJsonCount(104, 'files')->json('files');
    expect(array_column($stored, 'path'))->toEqualCanonicalizing(array_keys($samples));
    expect($disk->allFiles($runPrefix))->toHaveCount(104);

    foreach ($stored as $entry) {
        $expected = $samples[$entry['path']];
        $parameters = ['run' => $run, 'file' => $entry['id']];
        $response = $this->get(route('admin.ovh-storage-test.download', $parameters))
            ->assertOk()
            ->assertDownload()
            ->assertHeader('Content-Type', 'application/octet-stream');
        expect($response->headers->get('Content-Disposition'))->toContain("filename*=utf-8''".rawurlencode($expected['name']));
        expect($response->streamedContent())->toBe($expected['contents']);
        $this->deleteJson(route('admin.ovh-storage-test.destroy', $parameters))->assertNoContent();
    }

    expect($disk->allFiles($runPrefix))->toBe([]);
    expect($defaultDisk->get('unrelated.txt'))->toBe('preserve');
});

test('rejects traversal, imports no foreign objects and scopes file handles to the uploader and run', function () {
    configureOvhStorageTest();
    $disk = Storage::fake(OvhStorageTest::DISK);
    $uploader = ovhStorageTestUser();
    $other = ovhStorageTestUser();
    $this->actingAs($uploader)->withHeader('Accept', 'application/json');
    $run = $this->postJson(route('admin.ovh-storage-test.start'))->assertCreated()->json('id');
    $upload = route('admin.ovh-storage-test.store', ['run' => $run]);
    foreach (['../sample.txt', 'Ordner\sample.txt', '/sample.txt', 'CON/sample.txt'] as $path) {
        $this->post($upload, [
            'file' => UploadedFile::fake()->createWithContent('sample.txt', 'sample'),
            'relative_path' => $path,
        ])->assertUnprocessable();
    }

    $fileId = $this->post($upload, [
        'file' => UploadedFile::fake()->createWithContent('sample.txt', 'sample'),
        'relative_path' => 'Ordner/sample.txt',
    ])->assertCreated()->json('file.id');
    $prefix = OvhStorageTest::PREFIX."/{$uploader->id}/{$run}";
    $storedKey = $disk->allFiles($prefix)[0];
    $disk->put("{$prefix}/outside.txt", 'outside');
    $foreign = rtrim(strtr(base64_encode('outside.txt'), '+/', '-_'), '=');

    $this->getJson(route('admin.ovh-storage-test.files', ['run' => $run]))->assertJsonCount(1, 'files');
    $this->deleteJson(route('admin.ovh-storage-test.destroy', ['run' => $run, 'file' => $foreign]))->assertNotFound();
    $this->getJson(route('admin.ovh-storage-test.download', ['run' => (string) Str::ulid(), 'file' => $fileId]))->assertNotFound();
    $this->actingAs($other)->deleteJson(route('admin.ovh-storage-test.destroy', ['run' => $run, 'file' => $fileId]))->assertNotFound();
    $disk->assertExists([$storedKey, "{$prefix}/outside.txt"]);
});

test('writes a private object to the configured S3 test bucket and prefix', function () {
    configureOvhStorageTest();
    $handler = new MockHandler([new Result]);
    $disk = Storage::build([...config('filesystems.disks.ovh_test'), 'handler' => $handler]);
    Storage::set(OvhStorageTest::DISK, $disk);
    $owner = ovhStorageTestUser();
    $this->actingAs($owner)->withHeader('Accept', 'application/json');
    $run = $this->postJson(route('admin.ovh-storage-test.start'))->assertCreated()->json('id');
    $this->post(route('admin.ovh-storage-test.store', ['run' => $run]), [
        'file' => UploadedFile::fake()->createWithContent('probe.txt', 'test object'),
        'relative_path' => 'Ordner/probe.txt',
    ])->assertCreated();

    $command = $handler->getLastCommand();
    expect($command->getName())->toBe('PutObject')
        ->and($command['Bucket'])->toBe('local-storage-fixture')
        ->and($command['Key'])->toStartWith(OvhStorageTest::PREFIX."/{$owner->id}/{$run}/Ordner/st-")
        ->and($command['Key'])->toEndWith('--probe.txt')
        ->and($command['ACL'])->toBe('private');
});

test('requires a superadmin for every test action', function (string $role) {
    $this->actingAs(ovhStorageTestUser($role));
    $run = (string) Str::ulid();
    $object = ['run' => $run, 'file' => 'object'];

    $this->getJson(route('admin.ovh-storage-test.index'))->assertForbidden();
    $this->postJson(route('admin.ovh-storage-test.start'))->assertForbidden();
    $this->getJson(route('admin.ovh-storage-test.files', ['run' => $run]))->assertForbidden();
    $this->postJson(route('admin.ovh-storage-test.store', ['run' => $run]))->assertForbidden();
    $this->getJson(route('admin.ovh-storage-test.download', $object))->assertForbidden();
    $this->deleteJson(route('admin.ovh-storage-test.destroy', $object))->assertForbidden();
})->with(['admin', 'tutoring_admin', 'teacher']);

test('reports configuration and remote failures without returning their internals', function () {
    $this->getJson(route('admin.ovh-storage-test.index'))->assertUnauthorized();
    $this->actingAs(ovhStorageTestUser());
    config(['filesystems.disks.ovh_test.bucket' => null]);
    $this->getJson(route('admin.ovh-storage-test.index'))->assertOk()->assertJsonPath('configured', false);
    $this->postJson(route('admin.ovh-storage-test.start'))->assertServiceUnavailable();

    configureOvhStorageTest();
    Storage::shouldReceive('disk')->with(OvhStorageTest::DISK)->andThrow(new RuntimeException('provider exception fixture'));
    $this->getJson(route('admin.ovh-storage-test.index'))->assertStatus(502)
        ->assertDontSee('provider exception fixture')
        ->assertJsonPath('message', 'Der OVH-Testzugriff ist fehlgeschlagen. Prüfe Verbindung, Bucket und Berechtigungen.');
});
