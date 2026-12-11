<?php

use App\Http\Controllers\Admin\Teaching\TeachingBackupController;
use App\Models\TeachingBackup;
use App\Models\User;
use App\Services\ProfileSecurityConfirmation;
use App\Services\TeachingBackupEnvelope;
use App\Services\TeachingBackupTemporaryFile;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    Storage::fake('local');
    $this->request = Request::create('/download');
    $this->actor = new User(['school_id' => 10, 'schoolyear_id' => 20]);
    $this->actor->setRelation('roles', collect([new Role(['name' => 'admin', 'guard_name' => 'web'])]));
    $this->envelope = app(TeachingBackupEnvelope::class);
    $this->profileSecurity = Mockery::mock(ProfileSecurityConfirmation::class);
    $this->controller = Mockery::mock(TeachingBackupController::class)->makePartial();
    $this->controller->shouldReceive('userHasRole')
        ->once()
        ->with(['admin', 'teaching_admin'])
        ->andReturn($this->actor);
    $this->backup = new TeachingBackup([
        'school_id' => 10,
        'schoolyear_id' => 20,
        'disk' => 'local',
        'path' => 'teaching-backups/test.zip',
        'filename' => 'Sicherung.zip',
        'summary' => ['container_format' => 'zip'],
    ]);
    $this->backup->id = 15;
});

test('backup downloads preserve binary bytes across multiple chunks and private headers', function (string $format, string $contentType) {
    $content = match ($format) {
        'zip' => "PK\x03\x04".str_repeat("\x00\xff\x80\r\n", 5000),
        'encrypted' => str_repeat("\x00\xff\x80\r\n", 5000),
        default => json_encode(['data' => str_repeat('Unterricht', 3000)], JSON_THROW_ON_ERROR),
    };
    $extension = $format === 'encrypted' ? 'schooltool-backup' : $format;
    $this->backup->filename = "Sicherung.{$extension}";
    $this->backup->summary = ['container_format' => $format];
    if ($format === 'encrypted') {
        $original = new TeachingBackupTemporaryFile;
        file_put_contents($original->path, $content);
        $sealed = $this->envelope->seal($original->path, legacy: true);
        $content = file_get_contents($sealed['file']->path);
        $this->backup->summary += ['archive_integrity' => $sealed['integrity']];
    }
    Storage::disk('local')->put($this->backup->path, $content);
    $this->profileSecurity->shouldReceive('assertConfirmed')->once()
        ->with($this->request, $this->actor, ProfileSecurityConfirmation::TEACHING_BACKUP_EXPORT, $this->backup->id, true);

    $response = TestResponse::fromBaseResponse($this->controller->download($this->request, $this->backup, $this->profileSecurity, $this->envelope));

    $response->assertOk()
        ->assertDownload("Sicherung.{$extension}")
        ->assertHeader('Content-Type', $contentType)
        ->assertHeader('Content-Length', (string) strlen($content))
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store')
        ->and($response->streamedContent())->toBe($content);
})->with([
    'ZIP' => ['zip', 'application/zip'],
    'legacy JSON' => ['json', 'application/json'],
    'encrypted envelope' => ['encrypted', 'application/octet-stream'],
]);

test('a backup marked as encrypted cannot download substituted plaintext', function () {
    $this->backup->summary = ['container_format' => 'encrypted'];
    Storage::disk('local')->put($this->backup->path, '{"data":"Plain text"}');
    $this->profileSecurity->shouldReceive('assertConfirmed')->once()
        ->with($this->request, $this->actor, ProfileSecurityConfirmation::TEACHING_BACKUP_EXPORT, $this->backup->id, true);

    try {
        $this->controller->download($this->request, $this->backup, $this->profileSecurity, $this->envelope);
        $this->fail('A backup marked as encrypted served plaintext.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(422);
    }
});

test('backup downloads reject another school or schoolyear', function (string $scope) {
    $this->backup->{$scope} = 99;
    $this->profileSecurity->shouldNotReceive('assertConfirmed');

    expect(fn () => $this->controller->download($this->request, $this->backup, $this->profileSecurity, $this->envelope))
        ->toThrow(AuthorizationException::class);
})->with(['school_id', 'schoolyear_id']);

test('backup downloads return not found for a missing file', function () {
    $this->profileSecurity->shouldReceive('assertConfirmed')->once()
        ->with($this->request, $this->actor, ProfileSecurityConfirmation::TEACHING_BACKUP_EXPORT, $this->backup->id, true);
    try {
        $this->controller->download($this->request, $this->backup, $this->profileSecurity, $this->envelope);
        $this->fail('A missing backup did not return 404.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(404);
    }
});
