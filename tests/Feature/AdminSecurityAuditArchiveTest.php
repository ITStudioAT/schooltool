<?php

use App\Models\AdminUserChangeAudit;
use App\Services\AdminSecurityAuditArchive;
use Aws\Result;
use Aws\S3\S3Client;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'admin-security-audit.active_key' => 'primary',
        'admin-security-audit.keys' => json_encode(['primary' => base64_encode(random_bytes(32))], JSON_THROW_ON_ERROR),
    ]);
});

function createSecurityAuditRecord(bool $old = false): AdminUserChangeAudit
{
    $record = new AdminUserChangeAudit([
        'school_id' => 1,
        'actor_id' => 2,
        'target_id' => 3,
        'event' => 'account_changed',
        'before' => ['email' => 'synthetic@example.test'],
        'after' => ['active' => false],
    ]);
    $record->forceFill(['created_at' => $old ? now()->subDays(100) : now()])->save();

    return $record;
}

function auditArchiveFixtureStream(string $ciphertext)
{
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, $ciphertext);
    rewind($stream);

    return $stream;
}

it('retains a separate encrypted write-once archive before pruning old SQL evidence', function () {
    $disk = Storage::fake('admin_security_audit');
    $recent = createSecurityAuditRecord();
    $old = createSecurityAuditRecord(old: true);
    $archive = app(AdminSecurityAuditArchive::class);

    expect($archive->maintain())->toBe(['exported' => 2, 'pruned' => 1, 'available' => true]);
    $this->assertModelMissing($old);
    expect($recent->refresh()->archived_at)->not->toBeNull();
    $files = $disk->allFiles('events');
    expect($files)->toHaveCount(2);
    $ciphertexts = collect($files)->mapWithKeys(fn (string $file): array => [$file => $disk->get($file)]);
    foreach ($ciphertexts as $name => $ciphertext) {
        expect($ciphertext)->not->toContain('synthetic@example.test');
        expect(fn () => Crypt::decryptString($ciphertext))->toThrow(DecryptException::class);
        expect($archive->recover($name)['event'])->toBe('account_changed');
    }

    $recent->forceFill(['archived_at' => null])->save();
    expect($archive->maintain())->toBe(['exported' => 1, 'pruned' => 0, 'available' => true]);
    foreach ($ciphertexts as $file => $ciphertext) {
        expect($disk->get($file))->toBe($ciphertext);
    }
});

it('uploads encrypted evidence with Object Lock and create-only S3 writes', function () {
    $record = createSecurityAuditRecord(old: true);
    $s3 = Mockery::mock(S3Client::class);
    $objects = [];
    $s3->shouldReceive('putObject')->once()->withArgs(function (array $request) use (&$objects): bool {
        expect($request['IfNoneMatch'])->toBe('*')
            ->and($request['ObjectLockMode'])->toBe('COMPLIANCE')
            ->and($request['ChecksumAlgorithm'])->toBe('SHA256')
            ->and($request['ObjectLockRetainUntilDate'])->toBeInstanceOf(DateTimeImmutable::class)
            ->and($request['Body'])->not->toContain('synthetic@example.test');
        $objects[$request['Key']] = $request['Body'];

        return true;
    })->andReturn(new Result);
    $disk = Mockery::mock(AwsS3V3Adapter::class);
    $disk->shouldReceive('getClient')->andReturn($s3);
    $disk->shouldReceive('readStream')->once()->andReturnUsing(function (string $name) use (&$objects) {
        return auditArchiveFixtureStream($objects[$name]);
    });
    Storage::set('admin_security_audit_s3', $disk);
    config(['filesystems.disks.admin_security_audit_s3.bucket' => 'isolated-audit-fixture']);
    $this->app['env'] = 'staging';

    try {
        expect(app(AdminSecurityAuditArchive::class)->maintain())->toBe(['exported' => 1, 'pruned' => 1, 'available' => true]);
        $this->assertModelMissing($record);
    } finally {
        $this->app['env'] = 'testing';
    }
});

it('recovers retained events across audit key rotation independently of the application key', function () {
    $disk = Storage::fake('admin_security_audit');
    $archive = app(AdminSecurityAuditArchive::class);
    createSecurityAuditRecord();
    expect($archive->maintain()['exported'])->toBe(1);
    $first = $disk->allFiles('events')[0];

    $keys = json_decode(config('admin-security-audit.keys'), true, flags: JSON_THROW_ON_ERROR);
    $keys['rotated'] = base64_encode(random_bytes(32));
    config([
        'admin-security-audit.active_key' => 'rotated',
        'admin-security-audit.keys' => json_encode($keys, JSON_THROW_ON_ERROR),
    ]);
    createSecurityAuditRecord();
    expect($archive->maintain()['exported'])->toBe(1);
    $second = collect($disk->allFiles('events'))->sole(fn (string $name): bool => $name !== $first);

    // Simulate recovering only the dedicated key ring on another application installation.
    Crypt::swap(new Encrypter(random_bytes(32), 'AES-256-CBC'));
    foreach ([$first, $second] as $name) {
        expect($archive->recover($name)['before'])->toBe(['email' => 'synthetic@example.test']);
        $this->artisan('security:audit-archive-verify', ['object' => $name])
            ->expectsOutput('Audit archive recovery verified.')
            ->assertSuccessful();
    }

    unset($keys['primary']);
    config(['admin-security-audit.keys' => json_encode($keys, JSON_THROW_ON_ERROR)]);
    $this->artisan('security:audit-archive-verify', ['object' => $first])->assertFailed();
    expect($archive->recover($second)['after'])->toBe(['active' => false]);
});

it('verifies earlier application-key archives without overwriting their immutable objects', function () {
    $disk = Storage::fake('admin_security_audit');
    $record = createSecurityAuditRecord();
    $original = json_encode([
        'id' => $record->id, 'event' => $record->event, 'school_id' => $record->school_id,
        'actor_id' => $record->actor_id, 'target_id' => $record->target_id,
        'created_at' => $record->created_at->toISOString(),
        'before' => $record->getRawOriginal('before'), 'after' => $record->getRawOriginal('after'),
    ], JSON_THROW_ON_ERROR);
    $name = 'events/'.hash('sha256', $original).'.enc';
    $ciphertext = Crypt::encryptString($original);
    $disk->put($name, $ciphertext);

    $archive = app(AdminSecurityAuditArchive::class);
    expect($archive->maintain()['exported'])->toBe(1)
        ->and($disk->get($name))->toBe($ciphertext)
        ->and($archive->recover($name)['after'])->toBe(['active' => false]);
});

it('retains SQL evidence when the independent encryption key is unavailable or reused', function () {
    Storage::fake('admin_security_audit');
    $archive = app(AdminSecurityAuditArchive::class);
    $record = createSecurityAuditRecord(old: true);
    $appKey = (string) config('app.key');
    $appKey = str_starts_with($appKey, 'base64:') ? substr($appKey, 7) : base64_encode($appKey);

    foreach (['{}', json_encode(['primary' => $appKey], JSON_THROW_ON_ERROR)] as $invalidKeys) {
        config(['admin-security-audit.keys' => $invalidKeys]);
        expect($archive->maintain())->toBe(['exported' => 0, 'pruned' => 0, 'available' => false])
            ->and($record->refresh()->archived_at)->toBeNull();
    }
});

it('retains SQL evidence rather than accepting an unreadable object after delivery', function () {
    $record = createSecurityAuditRecord(old: true);
    $s3 = Mockery::mock(S3Client::class);
    $s3->shouldReceive('putObject')->once()->andReturn(new Result);
    $disk = Mockery::mock(AwsS3V3Adapter::class);
    $disk->shouldReceive('getClient')->once()->andReturn($s3);
    $disk->shouldReceive('readStream')->once()->andReturn(auditArchiveFixtureStream('unreadable archive fixture'));
    Storage::set('admin_security_audit_s3', $disk);
    config(['filesystems.disks.admin_security_audit_s3.bucket' => 'isolated-audit-fixture']);
    $this->app['env'] = 'staging';

    try {
        expect(app(AdminSecurityAuditArchive::class)->maintain())->toBe(['exported' => 0, 'pruned' => 0, 'available' => false])
            ->and($record->refresh()->archived_at)->toBeNull();
    } finally {
        $this->app['env'] = 'testing';
    }
});

it('keeps already archived SQL evidence when historical key loss prevents recovery at retention time', function () {
    Storage::fake('admin_security_audit');
    $archive = app(AdminSecurityAuditArchive::class);
    $record = createSecurityAuditRecord();
    expect($archive->maintain()['exported'])->toBe(1);
    expect($record->refresh()->archived_at)->not->toBeNull();
    config([
        'admin-security-audit.active_key' => 'secondary',
        'admin-security-audit.keys' => json_encode(['secondary' => base64_encode(random_bytes(32))], JSON_THROW_ON_ERROR),
    ]);

    $this->travel(100)->days();
    expect($archive->maintain())->toBe(['exported' => 0, 'pruned' => 0, 'available' => false]);
    $this->assertModelExists($record);
});

it('leaves old audit evidence available when the archive cannot be used', function () {
    $record = createSecurityAuditRecord(old: true);
    $disk = Mockery::mock(AwsS3V3Adapter::class);
    $disk->shouldReceive('getClient')->once()->andThrow(new RuntimeException('fixture unavailable'));
    Storage::set('admin_security_audit_s3', $disk);
    config(['filesystems.disks.admin_security_audit_s3.bucket' => 'isolated-audit-fixture']);
    $this->app['env'] = 'staging';

    try {
        expect(app(AdminSecurityAuditArchive::class)->maintain())->toBe(['exported' => 0, 'pruned' => 0, 'available' => false]);
        expect($record->refresh()->archived_at)->toBeNull();
    } finally {
        $this->app['env'] = 'testing';
    }
});
