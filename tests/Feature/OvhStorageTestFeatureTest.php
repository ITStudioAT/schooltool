<?php

use App\Jobs\RunOvhStorageTest;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\OvhAutomaticStorageTest;
use App\Services\OvhStorageTest;
use Aws\MockHandler;
use Aws\Result;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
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
