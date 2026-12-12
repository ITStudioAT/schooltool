<?php

/**
 * FileUploadController Tests (Teaching Module)
 *
 * Tests the file upload functionality for teaching imports including:
 * - Authorization for admin and teaching_admin roles
 * - Slug validation (only 116 and 166 allowed)
 * - XLSX file type validation
 * - Upload initiation (POST) and continuation (PATCH)
 * - Job dispatch for Import 116
 * - SchoolTool update for Import 166
 */

use App\Http\Controllers\Admin\Teaching\FileUploadController;
use App\Jobs\Teaching\Import116Job;
use App\Models\Licence;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\FileUploadService;
use App\Services\Import116SourceArchive;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

function validTeachingXlsxContents(string $marker = ''): string
{
    static $fixtures = [];

    if (isset($fixtures[$marker])) {
        return $fixtures[$marker];
    }

    $path = tempnam(sys_get_temp_dir(), 'schooltool-xlsx-');
    if (! is_string($path)) {
        throw new RuntimeException('Could not create the temporary XLSX fixture.');
    }

    $archive = new ZipArchive;
    if ($archive->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Could not create the XLSX fixture archive.');
    }

    $archive->addFromString(
        '[Content_Types].xml',
        '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>',
    );
    $archive->addFromString(
        'xl/workbook.xml',
        '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"/>',
    );
    $archive->setArchiveComment($marker);
    $archive->close();

    $contents = file_get_contents($path);
    @unlink($path);

    if (! is_string($contents)) {
        throw new RuntimeException('Could not read the XLSX fixture archive.');
    }

    return $fixtures[$marker] = $contents;
}

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();

    // Create required roles
    collect([
        'super_admin',
        'admin',
        'teaching_admin',
        'teacher',
        'user',
    ])->each(fn (string $role) => Role::firstOrCreate([
        'name' => $role,
        'guard_name' => 'web',
    ]));

    // Create test school
    $this->school = School::factory()->create([
        'short_name' => 'UPLOAD',
        'long_name' => 'Upload Test School',
    ]);
    enableSchoolToolModuleForTests($this->school, 'teaching');

    $teachingLicence = Licence::firstOrCreate(
        ['name' => 'Lehrertool'],
        ['long_name' => 'Lehrertool', 'is_selectable' => true]
    );
    $this->school->licences()->attach($teachingLicence->id, [
        'valid_until' => now()->addYear()->toDateString(),
    ]);

    $this->schoolyear = Schoolyear::factory()->create([
        'school_id' => $this->school->id,
    ]);

    // Create test users with different roles
    $this->admin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'admin@upload.test',
    ]);
    $this->admin->assignRole('admin');

    $this->teachingAdmin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'teachingadmin@upload.test',
    ]);
    $this->teachingAdmin->assignRole('teaching_admin');

    $this->teacher = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'teacher@upload.test',
    ]);
    $this->teacher->assignRole('teacher');

    $this->regularUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'user@upload.test',
    ]);
    $this->regularUser->assignRole('user');

    // Clean up temp directory
    $tempDir = storage_path('app/private/temp');
    if (is_dir($tempDir)) {
        $files = glob($tempDir.'/*');
        foreach ($files as $file) {
            if (is_dir($file)) {
                foreach (glob("$file/*.*") as $subFile) {
                    @unlink($subFile);
                }
                @rmdir($file);
            }
        }
    }
});

afterEach(function () {
    // Clean up any created directories - suppress errors as files may be locked
    $schoolDir = storage_path("app/private/{$this->school->id}");
    if (is_dir($schoolDir)) {
        File::deleteDirectory($schoolDir.'/import116-sources');
        $excelDir = $schoolDir.'/excel';
        if (is_dir($excelDir)) {
            foreach (glob("$excelDir/*.*") as $file) {
                @unlink($file);
            }
            @rmdir($excelDir);
        }
        @rmdir($schoolDir);
    }

    // Clean temp directory
    $tempDir = storage_path('app/private/temp');
    if (is_dir($tempDir)) {
        $files = glob($tempDir.'/*');
        foreach ($files as $file) {
            if (is_dir($file)) {
                foreach (glob("$file/*.*") as $subFile) {
                    @unlink($subFile);
                }
                @rmdir($file);
            }
        }
    }
});

// ============================================================================
// Upload (POST) Authorization Tests
// ============================================================================

describe('upload authorization', function () {
    test('returns 401 when user is not authenticated', function () {
        $response = $this->postJson('/api/admin/teaching_upload/116');

        $response->assertStatus(401);
    });

    test('returns 403 when user has no allowed role', function () {
        $this->actingAs($this->regularUser, 'sanctum');

        $response = $this->postJson('/api/admin/teaching_upload/116');

        $response->assertStatus(403);
    });

    test('returns 403 when teacher tries to upload', function () {
        $this->actingAs($this->teacher, 'sanctum');

        $response = $this->postJson('/api/admin/teaching_upload/116');

        $response->assertStatus(403);
    });

    test('admin can initiate upload', function () {
        $this->actingAs($this->admin, 'sanctum');

        $response = $this->postJson('/api/admin/teaching_upload/116');

        $response->assertStatus(200);

        // Should return a UUID
        $content = $response->getContent();
        expect($content)->toMatch('/^[a-f0-9-]{36}$/');
    });

    test('teaching_admin can initiate upload', function () {
        $this->actingAs($this->teachingAdmin, 'sanctum');

        $response = $this->postJson('/api/admin/teaching_upload/116');

        $response->assertStatus(200);

        $content = $response->getContent();
        expect($content)->toMatch('/^[a-f0-9-]{36}$/');
    });
});

// ============================================================================
// Slug Validation Tests
// ============================================================================

describe('slug validation', function () {
    test('rejects invalid slug', function () {
        $this->actingAs($this->admin, 'sanctum');

        $response = $this->postJson('/api/admin/teaching_upload/999');

        $response->assertStatus(422);
    });

    test('accepts slug 116', function () {
        $this->actingAs($this->admin, 'sanctum');

        $response = $this->postJson('/api/admin/teaching_upload/116');

        $response->assertStatus(200);
    });

    test('accepts slug 166', function () {
        $this->actingAs($this->admin, 'sanctum');

        $response = $this->postJson('/api/admin/teaching_upload/166');

        $response->assertStatus(200);
    });

    test('rejects slug with letters', function () {
        $this->actingAs($this->admin, 'sanctum');

        $response = $this->postJson('/api/admin/teaching_upload/abc');

        $response->assertStatus(422);
    });
});

// ============================================================================
// File Type Validation Tests
// ============================================================================

describe('file type validation', function () {
    test('rejects non-xlsx file on upload', function () {
        $this->actingAs($this->admin, 'sanctum');

        $response = $this->postJson('/api/admin/teaching_upload/116', [], [
            'Upload-Name' => 'test.pdf',
        ]);

        $response->assertStatus(422);
    });

    test('rejects non-xlsx file on uploadNext', function () {
        $this->actingAs($this->admin, 'sanctum');

        // First, initiate upload
        $initResponse = $this->post('/api/admin/teaching_upload/116');
        $uploadId = $initResponse->getContent();

        // Try to continue with non-xlsx file
        $response = $this->patchJson('/api/admin/teaching_upload/116?patch='.$uploadId, [], [
            'Upload-Name' => 'test.pdf',
            'Upload-Length' => '100',
        ]);

        $response->assertStatus(422);
    });

    test('accepts xlsx file', function () {
        $this->actingAs($this->admin, 'sanctum');

        $response = $this->postJson('/api/admin/teaching_upload/116', [], [
            'Upload-Name' => 'import.xlsx',
        ]);

        $response->assertStatus(200);
    });

    test('rejects legacy xls files for import 116', function () {
        $this->actingAs($this->admin, 'sanctum');

        $response = $this->postJson('/api/admin/teaching_upload/116', [], [
            'Upload-Name' => 'import.xls',
        ]);

        $response
            ->assertUnprocessable()
            ->assertJsonPath(
                'message',
                'Import 116 unterstützt nur XLSX-Dateien. Alte XLS-Dateien müssen zuerst als XLSX gespeichert werden.',
            );
    });

    test('keeps legacy xls support for import 166', function () {
        $this->actingAs($this->admin, 'sanctum');

        $response = $this->postJson('/api/admin/teaching_upload/166', [], [
            'Upload-Name' => 'import.xls',
        ]);

        $response->assertOk();
    });

    test('file extension check is case insensitive', function () {
        $this->actingAs($this->admin, 'sanctum');

        $response = $this->postJson('/api/admin/teaching_upload/116', [], [
            'Upload-Name' => 'import.XLSX',
        ]);

        $response->assertStatus(200);
    });
});

// ============================================================================
// UploadNext (PATCH) Authorization Tests
// ============================================================================

describe('uploadNext authorization', function () {
    test('returns 401 when user is not authenticated', function () {
        $response = $this->patchJson('/api/admin/teaching_upload/116?patch=test-id');

        $response->assertStatus(401);
    });

    test('returns 403 when user has no allowed role', function () {
        $this->actingAs($this->regularUser, 'sanctum');

        $response = $this->patchJson('/api/admin/teaching_upload/116?patch=test-id');

        $response->assertStatus(403);
    });

    test('returns 422 when patch id is missing', function () {
        $this->actingAs($this->admin, 'sanctum');

        $response = $this->patchJson('/api/admin/teaching_upload/116');

        $response->assertStatus(422);
    });
});

// ============================================================================
// Import 116 Job Dispatch Tests
// ============================================================================

describe('import 116 job dispatch', function () {
    test('dispatches Import116Job when 116 upload completes', function () {
        $this->actingAs($this->admin, 'sanctum');

        $schoolwideSchoolyear = Schoolyear::factory()->create([
            'school_id' => $this->school->id,
        ]);
        SchoolTool::query()
            ->where('school_id', $this->school->id)
            ->update(['active_schoolyear_id' => $schoolwideSchoolyear->id]);

        // Initiate upload
        $initResponse = $this->post('/api/admin/teaching_upload/116');
        $uploadId = $initResponse->getContent();

        // Create temp directory
        $tempDir = storage_path("app/private/temp/{$uploadId}");
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0775, true);
        }

        $content = validTeachingXlsxContents();

        // Complete the upload with proper headers
        $response = $this->call('PATCH', "/api/admin/teaching_upload/116?patch={$uploadId}", [], [], [], [
            'HTTP_Upload-Name' => '116.xlsx',
            'HTTP_Upload-Length' => strlen($content),
            'CONTENT_TYPE' => 'application/octet-stream',
        ], $content);

        $response->assertOk();
        expect($response->getContent())->toBe($uploadId.'--116.xlsx');
        expect(is_file(storage_path("app/private/{$this->school->id}/excel/116.xlsx")))->toBeFalse();

        Queue::assertPushed(Import116Job::class, function (Import116Job $job) use ($content) {
            return $job->actorId === $this->admin->id
                && $job->schoolId === $this->school->id
                && $job->schoolyearId === $this->schoolyear->id
                && $job->sourceSha256 === hash('sha256', $content)
                && ! property_exists($job, 'user')
                && str_starts_with(
                    $job->path,
                    "app/private/{$this->school->id}/import116-sources/{$this->schoolyear->id}/",
                )
                && is_file(storage_path($job->path))
                && app(Import116SourceArchive::class)->isEncrypted(storage_path($job->path));
        });
    });

    test('archives interleaved same-name uploads independently and accepts only exact scoped retries', function () {
        config(['schooltool.chunk_uploads.staging_budget.owner_uploads' => 1]);
        config(['schooltool.chunk_uploads.staging_budget.global_uploads' => 2]);
        $otherYear = Schoolyear::factory()->create(['school_id' => $this->school->id]);
        $this->teachingAdmin->update(['schoolyear_id' => $otherYear->id]);
        $a = validTeachingXlsxContents('year A');
        $b = validTeachingXlsxContents('year B');
        $aOffset = intdiv(strlen($a), 2);
        $bOffset = intdiv(strlen($b), 2);
        $patch = fn (string $id, string $contents, int $size, int $offset) => $this->call(
            'PATCH',
            "/api/admin/teaching_upload/116?patch={$id}",
            [],
            [],
            [],
            [
                'HTTP_Upload-Name' => '116.xlsx',
                'HTTP_Upload-Length' => $size,
                'HTTP_Upload-Offset' => $offset,
                'CONTENT_TYPE' => 'application/octet-stream',
            ],
            $contents,
        );
        $head = fn (string $id) => $this->call('HEAD', "/api/admin/teaching_upload/116?patch={$id}");

        $this->actingAs($this->admin, 'sanctum');
        $idA = $this->post('/api/admin/teaching_upload/116')->assertOk()->getContent();
        $head($idA)->assertOk()->assertHeader('Upload-Offset', '0');
        $patch($idA, substr($a, 0, $aOffset), strlen($a), 0)->assertOk();
        $head($idA)->assertOk()->assertHeader('Upload-Offset', (string) $aOffset);
        $patch($idA, substr($a, 0, $aOffset), strlen($a), 0)->assertOk();
        $patch($idA, substr($a, $aOffset), strlen($a), $aOffset + 1)->assertConflict();

        $this->actingAs($this->teachingAdmin, 'sanctum');
        $idB = $this->post('/api/admin/teaching_upload/116')->assertOk()->getContent();
        $patch($idB, substr($b, 0, $bOffset), strlen($b), 0)->assertOk();
        $patch($idA, substr($a, $aOffset), strlen($a), $aOffset)->assertForbidden();
        $head($idA)->assertForbidden()->assertHeaderMissing('Upload-Offset');

        $this->admin->update(['schoolyear_id' => $otherYear->id]);
        $this->actingAs($this->admin, 'sanctum');
        $patch($idA, substr($a, $aOffset), strlen($a), $aOffset)->assertConflict();
        $head($idA)->assertConflict()->assertHeaderMissing('Upload-Offset');
        $this->admin->update(['schoolyear_id' => $this->schoolyear->id]);
        $this->actingAs($this->admin, 'sanctum');

        $finishedA = $patch($idA, substr($a, $aOffset), strlen($a), $aOffset)->assertOk()->getContent();
        $head($idA)->assertOk()->assertHeader('Upload-Offset', (string) strlen($a));
        expect($patch($idA, substr($a, $aOffset), strlen($a), $aOffset)->assertOk()->getContent())->toBe($finishedA);
        $patch($idA, substr($b, $aOffset), strlen($a), $aOffset)->assertConflict();
        $this->actingAs($this->teachingAdmin, 'sanctum');
        $finishedB = $patch($idB, substr($b, $bOffset), strlen($b), $bOffset)->assertOk()->getContent();
        expect($finishedA)->toBe($idA.'--116.xlsx')
            ->and($finishedB)->toBe($idB.'--116.xlsx');

        Queue::assertPushed(Import116Job::class, 2);
        $sourceA = "app/private/{$this->school->id}/import116-sources/{$this->schoolyear->id}/{$finishedA}";
        $sourceB = "app/private/{$this->school->id}/import116-sources/{$otherYear->id}/{$finishedB}";
        Queue::assertPushed(Import116Job::class, fn (Import116Job $job): bool => $job->path === $sourceA
            && $job->actorId === $this->admin->id && $job->sourceSha256 === hash('sha256', $a));
        Queue::assertPushed(Import116Job::class, fn (Import116Job $job): bool => $job->path === $sourceB
            && $job->actorId === $this->teachingAdmin->id && $job->sourceSha256 === hash('sha256', $b));

        $this->travel(2)->hours();
        $lock = Cache::lock("chunk-upload:{$idA}", 300);
        expect($lock->get())->toBeTrue();
        try {
            $uploads = app(FileUploadService::class);
            expect($uploads->cleanupExpiredUploads(1))->toBe(1)
                ->and(is_dir(storage_path("app/private/temp/{$idA}")))->toBeTrue()
                ->and(is_dir(storage_path("app/private/temp/{$idB}")))->toBeFalse();
        } finally {
            $lock->release();
            $this->travelBack();
        }
        $archives = app(Import116SourceArchive::class);
        foreach ([$sourceA => $a, $sourceB => $b] as $source => $bytes) {
            $stored = storage_path($source);
            expect($archives->isEncrypted($stored))->toBeTrue();
            $plaintext = $archives->materialize($stored);
            try {
                expect(file_get_contents($plaintext))->toBe($bytes);
            } finally {
                unlink($plaintext);
            }
        }
        $this->actingAs($this->admin, 'sanctum');
        $this->post('/api/admin/teaching_upload/116')->assertOk();
    });

    test('marks Import116 jobs from the students timetables upload for Test V3 semantic validation', function () {
        enableSchoolToolModuleForTests($this->school, 'students_timetables');
        $licence = Licence::firstOrCreate(
            ['name' => 'StudentsTimetables'],
            ['long_name' => 'Tool zum Verwalten von Schülerstundenplänen', 'is_selectable' => true],
        );
        $this->school->licences()->syncWithoutDetaching([
            $licence->id => ['valid_until' => now()->addYear()->toDateString()],
        ]);
        $this->actingAs($this->admin, 'sanctum');

        $uploadId = $this->post('/api/admin/students-timetables/import116-upload/116')
            ->assertSuccessful()
            ->getContent();
        $this->call('HEAD', "/api/admin/students-timetables/import116-upload/116?patch={$uploadId}")
            ->assertOk()->assertHeader('Upload-Offset', '0');
        $content = validTeachingXlsxContents();
        $longName = str_repeat('a', 180).'.xlsx';

        $this->call('PATCH', "/api/admin/students-timetables/import116-upload/116?patch={$uploadId}", [], [], [], [
            'HTTP_Upload-Name' => $longName,
            'HTTP_Upload-Length' => strlen($content),
            'CONTENT_TYPE' => 'application/octet-stream',
        ], $content)->assertSuccessful();

        Queue::assertPushed(
            Import116Job::class,
            fn (Import116Job $job): bool => $job->requiresStudentTimetableData
                && $job->originalFilename === $longName
                && basename($job->path) === $uploadId.'--'.str_repeat('a', 140).'.xlsx'
                && strlen($job->path) <= 255,
        );
    });

    test('does not dispatch Import116Job for 166 upload', function () {
        $this->actingAs($this->admin, 'sanctum');

        // Initiate upload
        $initResponse = $this->post('/api/admin/teaching_upload/166');
        $uploadId = $initResponse->getContent();

        // Create temp directory
        $tempDir = storage_path("app/private/temp/{$uploadId}");
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0775, true);
        }

        $content = validTeachingXlsxContents();

        $response = $this->call('PATCH', "/api/admin/teaching_upload/166?patch={$uploadId}", [], [], [], [
            'HTTP_Upload-Name' => '166.xlsx',
            'HTTP_Upload-Length' => strlen($content),
            'CONTENT_TYPE' => 'application/octet-stream',
        ], $content);

        $response->assertOk();

        Queue::assertNotPushed(Import116Job::class);
    });
});

// ============================================================================
// Import 166 SchoolTool Update Tests
// ============================================================================

describe('import 166 school tool update', function () {
    test('updates SchoolTool import_166_at when 166 upload completes', function () {
        $this->actingAs($this->admin, 'sanctum');

        // Create SchoolTool record
        $schoolTool = SchoolTool::query()->updateOrCreate(
            ['school_id' => $this->school->id],
            ['import_166_at' => null],
        );

        // Initiate upload
        $initResponse = $this->post('/api/admin/teaching_upload/166');
        $uploadId = $initResponse->getContent();

        // Create temp directory
        $tempDir = storage_path("app/private/temp/{$uploadId}");
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0775, true);
        }

        $content = validTeachingXlsxContents();

        $response = $this->call('PATCH', "/api/admin/teaching_upload/166?patch={$uploadId}", [], [], [], [
            'HTTP_Upload-Name' => '166.xlsx',
            'HTTP_Upload-Length' => strlen($content),
            'CONTENT_TYPE' => 'application/octet-stream',
        ], $content);

        $response->assertOk();

        $schoolTool->refresh();
        expect($schoolTool->import_166_at)->not->toBeNull();
    });

    test('creates a missing SchoolTool record when the controller completes an authorized 166 upload', function () {
        $this->actingAs($this->admin, 'sanctum');

        // Initiate upload
        $initResponse = $this->post('/api/admin/teaching_upload/166')->assertOk();
        $uploadId = $initResponse->getContent();

        // Exercise the controller fallback directly; the route rejects a missing module row.
        SchoolTool::where('school_id', $this->school->id)->delete();

        $content = validTeachingXlsxContents();
        $request = Request::create("/api/admin/teaching_upload/166?patch={$uploadId}", 'PATCH', [], [], [], [
            'HTTP_Upload-Name' => '166.xlsx',
            'HTTP_Upload-Length' => strlen($content),
            'CONTENT_TYPE' => 'application/octet-stream',
        ], $content);
        $request->setUserResolver(fn (): User => $this->admin);

        $response = app(FileUploadController::class)->uploadNext($request, app(FileUploadService::class), '166');

        expect($response->getStatusCode())->toBe(200);

        $schoolTool = SchoolTool::where('school_id', $this->school->id)->first();
        expect($schoolTool)->not->toBeNull()
            ->and($schoolTool->import_166_at)->not->toBeNull();
    });

    test('returns 403 without recreating SchoolTool when the module row disappears before upload completion', function () {
        $this->actingAs($this->admin, 'sanctum');
        $uploadId = $this->post('/api/admin/teaching_upload/166')->assertOk()->getContent();
        SchoolTool::where('school_id', $this->school->id)->delete();
        $content = validTeachingXlsxContents();

        $this->call('PATCH', "/api/admin/teaching_upload/166?patch={$uploadId}", [], [], [], [
            'HTTP_Upload-Name' => '166.xlsx',
            'HTTP_Upload-Length' => strlen($content),
            'CONTENT_TYPE' => 'application/octet-stream',
        ], $content)->assertForbidden();

        $this->assertDatabaseMissing('school_tools', ['school_id' => $this->school->id]);
        Queue::assertNothingPushed();
    });
});

// ============================================================================
// Upload Flow Tests
// ============================================================================

describe('upload flow', function () {
    test('complete upload flow for 116', function () {
        $this->actingAs($this->admin, 'sanctum');

        // Step 1: Initiate upload
        $initResponse = $this->post('/api/admin/teaching_upload/116');
        $initResponse->assertStatus(200);
        $uploadId = $initResponse->getContent();

        expect($uploadId)->toMatch('/^[a-f0-9-]{36}$/');

        // Step 2: Create temp directory (simulating what happens in real upload)
        $tempDir = storage_path("app/private/temp/{$uploadId}");
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0775, true);
        }

        // Step 3: Complete the upload
        $content = validTeachingXlsxContents();

        $response = $this->call('PATCH', "/api/admin/teaching_upload/116?patch={$uploadId}", [], [], [], [
            'HTTP_Upload-Name' => '116.xlsx',
            'HTTP_Upload-Length' => strlen($content),
            'CONTENT_TYPE' => 'application/octet-stream',
        ], $content);

        $response->assertOk();

        // Verify job was dispatched
        Queue::assertPushed(Import116Job::class);
    });

    test('handles empty content gracefully', function () {
        $this->actingAs($this->admin, 'sanctum');

        // Initiate upload
        $initResponse = $this->post('/api/admin/teaching_upload/116');
        $uploadId = $initResponse->getContent();

        // Create temp directory
        $tempDir = storage_path("app/private/temp/{$uploadId}");
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0775, true);
        }

        // Send PATCH with empty content
        $response = $this->call('PATCH', "/api/admin/teaching_upload/116?patch={$uploadId}", [], [], [], [
            'HTTP_Upload-Name' => '116.xlsx',
            'HTTP_Upload-Length' => '0',
            'CONTENT_TYPE' => 'application/octet-stream',
        ], '');

        $response->assertStatus(204);
    });
});
