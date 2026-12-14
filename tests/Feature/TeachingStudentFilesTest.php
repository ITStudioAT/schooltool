<?php

use App\Models\Import116;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\TeachingCourse;
use App\Models\User;
use App\Services\TeachingStudentFiles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;

require_once dirname(__DIR__).'/Support/MultipleChoiceTestDatabase.php';
requireMultipleChoiceTestDatabase();

uses(RefreshDatabase::class);

beforeEach(function (): void {
    foreach (['teacher', 'student'] as $role) {
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
    }
    $this->school = School::factory()->create();
    $this->year = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    SchoolTool::factory()->create(['school_id' => $this->school->id, 'active_schoolyear_id' => $this->year->id,
        'teaching_visible_user' => true, 'teaching_visible_admin' => true]);
    grantSchoolToolLicenceForTests($this->school, 'Lehrertool');
    $this->scope = ['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id];
    $this->teacher = User::factory()->create($this->scope)->assignRole('teacher');
    $this->student = User::factory()->create($this->scope)->assignRole('student');
    $this->course = TeachingCourse::factory()->create($this->scope + ['user_id' => $this->teacher->id]);
    $this->membership = $this->course->teachingCourseStudents()->create(['user_id' => $this->student->id]);
    $this->params = ['course' => $this->course, 'courseStudent' => $this->membership];
});

test('student documents and both old warning PDF links work with the teacher session cookie and no referrer', function (): void {
    Storage::fake('local');
    $warningDisk = Storage::fake('ovh_submissions');
    $sessionDirectory = storage_path('framework/testing/student-file-session-'.Str::uuid());
    File::ensureDirectoryExists($sessionDirectory);
    config([
        'filesystems.teaching_work_submissions' => 'local',
        'spa.local_persistent_session' => false,
        'session.driver' => 'file',
        'session.files' => $sessionDirectory,
    ]);
    $newRequest = function (): void {
        Auth::forgetGuards();
        Session::forgetDrivers();
        $this->app->forgetInstance('session.store');
    };

    try {
        $newRequest();
        $secret = enrollTestAuthenticator($this->teacher);
        $this->withHeader('Origin', config('app.url'));
        $challenge = $this->postJson('/api/admin/login_step_2', ['data' => [
            'step' => 'LOGIN_ENTER_PASSWORD',
            'email' => $this->teacher->email,
            'password' => 'password',
            'school' => ['id' => $this->school->id],
        ]])->assertOk()->assertJsonPath('step', 'LOGIN_ENTER_TWO_FACTOR');
        carryAdminSessionCookie($this, $challenge);
        $login = $this->postJson('/api/admin/two-factor-challenge', ['code' => (new Google2FA)->getCurrentOtp($secret)])
            ->assertOk()->assertJsonPath('step', 'LOGIN_SUCCESS');
        carryAdminSessionCookie($this, $login);
        $newRequest();

        $bytes = 'Synthetische Datei aus der Schülerkarte';
        $this->postJson(route('teaching.course-student-files.store', $this->params), [
            'file' => UploadedFile::fake()->createWithContent('Beispiel.txt', $bytes),
        ])->assertCreated();

        $attached = $this->course->teachingCourseStudentEntries()->create([
            'user_id' => $this->student->id, 'type' => 'FW', 'date' => '2026-12-01',
        ]);
        $attachedBytes = "%PDF-1.4\n% Synthetic attached warning\n%%EOF\n";
        $attachedPath = "teaching/sokrates/{$this->course->id}/{$attached->id}/".Str::uuid().'.pdf';
        Storage::disk('local')->put($attachedPath, $attachedBytes);
        $attached->forceFill(['sokrates_pdf_path' => $attachedPath])->save();

        $direct = $this->course->teachingCourseStudentEntries()->create([
            'user_id' => $this->student->id, 'type' => 'FW', 'date' => '2026-12-02',
        ]);
        $directBytes = "%PDF-1.4\n% Synthetic warning in OVH\n%%EOF\n";
        $filename = '2026-12-02-'.hash('sha256', $directBytes).'.pdf';
        $directory = TeachingStudentFiles::directWarningDirectory($this->school->id, $this->student->id, $this->course->id, 'mahnungen');
        $warningDisk->put("$directory/$filename", $directBytes);
        $receiptBytes = "%PDF-1.4\n% Synthetic edu.FLOW receipt\n%%EOF\n";
        $receiptFilename = '2026-12-02-'.hash('sha256', $receiptBytes).'-eduflow-versandbestaetigung.pdf';
        $receiptName = 'edu.FLOW-Versandbestätigung-2026-12-02.pdf';
        $warningDisk->put("$directory/$receiptFilename", $receiptBytes);

        $list = $this->getJson(route('teaching.course-student-files.index', $this->params))->assertOk()
            ->assertJsonPath('notices.0.folder', 'mahnungen');
        $warningParams = $this->params + ['folder' => 'mahnungen'];
        $directList = $this->getJson(route('teaching.course-student-files.direct-warnings', $warningParams))
            ->assertOk()->assertJsonCount(2);
        carryAdminSessionCookie($this, $directList);
        $entryUrl = '/api/admin/teaching/course_student_entries/'.$attached->id.'/sokrates-pdf';
        $legacyUrl = route('teaching.course-student-files.direct-warning', $warningParams + ['filename' => $filename], false);
        $listedUrls = collect($directList->json())->pluck('url', 'name');
        $directUrl = $listedUrls['Sokrates-Original-2026-12-02.pdf'];
        $receiptUrl = $listedUrls[$receiptName];
        $browserReceiptUrl = route('browser.teaching.course-student-files.direct-warning', $warningParams + ['filename' => $receiptFilename], false);
        expect($directUrl)->toStartWith('/api/admin/teaching/')->not->toContain('.pdf');
        $newRequest();
        $preview = $this->get($directUrl, [
            'Accept' => 'application/json, application/pdf',
            'Sec-Fetch-Mode' => 'same-origin',
            'X-Requested-With' => 'XMLHttpRequest',
        ])
            ->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Cache-Control', 'no-store, private');
        expect($preview->streamedContent())->toBe($directBytes);
        carryAdminSessionCookie($this, $preview);
        $newRequest();
        $this->getJson(route('teaching.course-student-files.direct-warnings', $warningParams))
            ->assertOk()->assertJsonFragment(['url' => $directUrl])->assertJsonFragment(['url' => $receiptUrl]);
        $links = [
            [$list->json('documents.0.url'), 'Beispiel.txt', $bytes],
            [$entryUrl, 'Sokrates-Fruehwarnung.pdf', $attachedBytes],
            ['/api/admin/teaching/course_student_entries/'.$direct->id.'/sokrates-pdf', 'Sokrates-Fruehwarnung.pdf', $directBytes],
            [$list->json('notices.0.url'), 'Sokrates-Fruehwarnung.pdf', $attachedBytes],
            [$directUrl, 'Sokrates-Original-2026-12-02.pdf', $directBytes],
            [$legacyUrl, 'Sokrates-Original-2026-12-02.pdf', $directBytes],
            [route('browser.teaching.course-student-files.direct-warning', $warningParams + ['filename' => $filename]), 'Sokrates-Original-2026-12-02.pdf', $directBytes],
        ];
        $this->withoutHeaders(['Origin', 'Referer']);
        foreach ($links as [$url, $name, $content]) {
            $newRequest();
            $download = $this->get($url, ['Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Site' => 'same-origin'])
                ->assertOk()->assertDownload($name)->assertHeader('Cache-Control', 'no-store, private');
            expect($download->streamedContent())->toBe($content);
        }
        foreach ([$receiptUrl, $browserReceiptUrl] as $url) {
            $newRequest();
            $download = $this->get($url, ['Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Site' => 'same-origin'])
                ->assertOk()->assertDownload()->assertHeader('Cache-Control', 'no-store, private');
            expect($download->headers->get('Content-Disposition'))->toContain(rawurlencode($receiptName));
            expect($download->streamedContent())->toBe($receiptBytes);
        }

        $this->travel(31)->minutes();
        $newRequest();
        $this->getJson($entryUrl)->assertUnauthorized();
        $newRequest();
        $this->getJson($directUrl)->assertUnauthorized();

        $this->unencryptedCookies = [];
        $newRequest();
        $this->getJson($entryUrl)->assertUnauthorized();
        $newRequest();
        $this->getJson($directUrl)->assertUnauthorized();
        $foreignSchool = School::factory()->create();
        grantSchoolToolLicenceForTests($foreignSchool, 'Lehrertool');
        $foreignTeacher = User::factory()->create(['school_id' => $foreignSchool->id])->assignRole('teacher');
        $otherTeacher = User::factory()->create($this->scope)->assignRole('teacher');
        foreach ([$this->student, $otherTeacher, $foreignTeacher] as $unauthorized) {
            $newRequest();
            $this->actingAs($unauthorized, 'web')->getJson($entryUrl)->assertForbidden();
            $newRequest();
            $this->actingAs($unauthorized, 'web')->getJson($directUrl)->assertForbidden();
            $newRequest();
            $this->actingAs($unauthorized, 'web')->getJson($receiptUrl)->assertForbidden();
            $newRequest();
            $this->actingAs($unauthorized, 'web')->getJson($browserReceiptUrl)->assertForbidden();
        }
    } finally {
        foreach (File::files($sessionDirectory) as $sessionFile) {
            File::delete($sessionFile->getPathname());
        }
        rmdir($sessionDirectory);
    }
});

test('a direct edu.FLOW receipt must match its checksum and does not satisfy the Sokrates original status', function (): void {
    $disk = Storage::fake('ovh_submissions');
    $this->actingAs($this->teacher, 'sanctum');
    $entry = $this->course->teachingCourseStudentEntries()->create([
        'user_id' => $this->student->id, 'type' => 'FW', 'date' => '2026-12-09',
    ]);
    $bytes = "%PDF-1.7\nSynthetic receipt\n%%EOF\n";
    $filename = '2026-12-09-'.hash('sha256', $bytes).'-eduflow-versandbestaetigung.pdf';
    $directory = TeachingStudentFiles::directWarningDirectory($this->school->id, $this->student->id, $this->course->id, 'mahnungen');
    $disk->put("$directory/$filename", $bytes);
    $disk->put("$directory/2026-12-09-".hash('sha256', $bytes).'-unbekannt.pdf', $bytes);
    $disk->put("$directory/2026-12-09-".str_repeat('0', 64).'.pdf', '');

    $entryParams = ['course_student_entry' => $entry];
    $this->getJson(route('teaching.course-student-entries.sokrates-pdf-status', $entryParams))
        ->assertOk()->assertJsonPath('ready', false);
    $this->getJson(route('teaching.course-student-entries.sokrates-pdf', $entryParams))->assertNotFound();

    $scope = $this->params + ['folder' => 'mahnungen'];
    $url = $this->getJson(route('teaching.course-student-files.direct-warnings', $scope))
        ->assertOk()->assertJsonCount(1)->assertJsonPath('0.name', 'edu.FLOW-Versandbestätigung-2026-12-09.pdf')->json('0.url');
    expect($this->get($url)->assertOk()->streamedContent())->toBe($bytes);

    $disk->put("$directory/$filename", 'Beschädigt');
    $this->getJson($url)->assertConflict();
});

test('staff files are private, byte exact and idempotent through the student card routes', function (): void {
    $disk = Storage::fake('ovh_submissions');
    config(['filesystems.teaching_work_submissions' => 'ovh_submissions']);
    $index = route('teaching.course-student-files.index', $this->params);
    $store = route('teaching.course-student-files.store', $this->params);
    $this->actingAs($this->teacher, 'sanctum')->getJson($index)
        ->assertExactJson(['documents' => [], 'submissions' => [], 'notices' => []]);
    $disk->assertDirectoryEmpty('/');

    $bytes = "%PDF-1.4\n% synthetic \x00\xff\n%%EOF\n";
    $upload = fn (string $contents) => ['file' => UploadedFile::fake()->createWithContent('Original.pdf', $contents)];
    $first = $this->postJson($store, $upload($bytes))->assertCreated()->json();
    $this->postJson($store, $upload($bytes))->assertCreated()->assertJsonPath('id', $first['id']);
    $second = $this->postJson($store, $upload('Andere Fassung'))->assertCreated()->json('id');
    expect($second)->not->toBe($first['id']);
    $this->getJson($index)->assertJsonCount(2, 'documents')->assertJsonMissingPath('documents.0.storage_disk');
    $response = $this->get($first['url'])->assertOk()->assertDownload('Original.pdf')
        ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($response->streamedContent())->toBe($bytes);
    $path = "teaching/students/{$this->school->id}/user-{$this->student->id}/documents/{$first['id']}";
    $disk->assertExists($path);
    $disk->put($path, 'beschädigt');
    $this->getJson($first['url'])->assertConflict();
    $this->postJson($store, $upload($bytes))->assertCreated()->assertJsonPath('id', $first['id']);
    expect($this->get($first['url'])->streamedContent())->toBe($bytes);

    $this->actingAs($this->student, 'sanctum')->getJson($index)->assertForbidden();
    $this->postJson($store, $upload('verboten'))->assertForbidden();
    $this->getJson($first['url'])->assertForbidden();
    $this->actingAs(User::factory()->create()->assignRole('teacher'), 'sanctum')->getJson($first['url'])->assertForbidden();
    $this->actingAs(User::factory()->create($this->scope)->assignRole('teacher'), 'sanctum')->getJson($first['url'])->assertForbidden();

    $peer = $this->course->teachingCourseStudents()->create(['user_id' => User::factory()->create($this->scope)->id]);
    $foreignDocument = route('teaching.course-student-files.download', [
        'course' => $this->course, 'courseStudent' => $peer, 'documentId' => $first['id'],
    ]);
    $this->actingAs($this->teacher, 'sanctum')->getJson($foreignDocument)->assertNotFound();
});

test('an original document uploaded before account linkage stays available after linkage', function (): void {
    Storage::fake('local');
    config(['filesystems.teaching_work_submissions' => 'local']);
    $import = Import116::factory()->create($this->scope);
    $membership = $this->course->teachingCourseStudents()->create(['import116_id' => $import->id]);
    $scope = ['course' => $this->course, 'courseStudent' => $membership];
    $this->actingAs($this->teacher, 'sanctum');
    $created = $this->postJson(route('teaching.course-student-files.store', $scope), [
        'file' => UploadedFile::fake()->createWithContent('Hinweis.txt', 'Original'),
    ])->assertCreated()->json();
    $account = User::factory()->create($this->scope)->assignRole('student');
    $import->update(['user_id' => $account->id]);
    $membership->update(['user_id' => $account->id]);
    $this->getJson(route('teaching.course-student-files.index', $scope))->assertJsonPath('documents.0.id', $created['id']);
    expect($this->get($created['url'])->assertOk()->streamedContent())->toBe('Original');
});

test('warning folders store originals unchanged and remain scoped to the current course', function (): void {
    $disk = Storage::fake('ovh_submissions');
    config(['filesystems.teaching_work_submissions' => 'ovh_submissions']);
    $this->actingAs($this->teacher, 'sanctum');
    $store = route('teaching.course-student-files.store', $this->params);
    $index = route('teaching.course-student-files.index', $this->params);
    $bytes = "%PDF-1.4\n% synthetic original\n%%EOF\n";
    $upload = fn (string $folder): array => [
        'file' => UploadedFile::fake()->createWithContent('Original.pdf', $bytes),
        'folder' => $folder,
    ];

    $this->postJson($store, $upload('../other'))->assertUnprocessable()->assertJsonValidationErrors('folder');
    $this->postJson($store, $upload('submissions'))->assertUnprocessable()->assertJsonValidationErrors('folder');
    $document = $this->postJson($store, $upload('mahnungen'))->assertCreated()->assertJsonPath('folder', 'mahnungen')->json();
    $this->postJson($store, $upload('mahnungen'))->assertCreated()->assertJsonPath('id', $document['id']);
    $otherFolder = $this->postJson($store, $upload('leistungsabfall'))->assertCreated()->assertJsonPath('folder', 'leistungsabfall')->json();
    expect($document['id'])->not->toBe($otherFolder['id']);
    $disk->assertExists("teaching/students/{$this->school->id}/user-{$this->student->id}/documents/mahnungen/{$document['id']}");
    expect($this->get($document['url'])->assertDownload('Original.pdf')->streamedContent())->toBe($bytes);

    $otherCourse = TeachingCourse::factory()->create($this->scope + ['user_id' => $this->teacher->id]);
    $otherMembership = $otherCourse->teachingCourseStudents()->create(['user_id' => $this->student->id]);
    $otherParams = ['course' => $otherCourse, 'courseStudent' => $otherMembership];
    $this->getJson(route('teaching.course-student-files.index', $otherParams))->assertOk()->assertJsonCount(0, 'documents');
    $this->getJson(route('teaching.course-student-files.download', $otherParams + ['documentId' => $document['id']]))->assertNotFound();

    $entry = $this->course->teachingCourseStudentEntries()->create([
        'user_id' => $this->student->id, 'type' => 'NB', 'date' => '2026-01-02',
    ]);
    $entry->forceFill(['sokrates_pdf_path' => "teaching/sokrates/{$this->course->id}/{$entry->id}/663dca05-3b01-419e-9ef7-567db60999b5.pdf"])->save();
    $this->getJson($index)->assertJsonCount(2, 'documents')->assertJsonPath('notices.0.folder', 'nichtbeurteilung')
        ->assertJsonMissingPath('notices.0.sokrates_pdf_path');
});

test('direct OVH originals can only be listed and downloaded within their course and student scope', function (): void {
    $disk = Storage::fake('ovh_submissions');
    $this->actingAs($this->teacher, 'sanctum');
    $scope = $this->params + ['folder' => 'mahnungen'];
    $base = "teaching/students/{$this->school->id}/user-{$this->student->id}/documents/mahnungen";
    $bytes = "%PDF-1.7\nSynthetic\n%%EOF\n";
    $filename = '2026-12-09-'.hash('sha256', $bytes).'.pdf';
    $path = "{$base}/kurs-{$this->course->id}/{$filename}";
    $disk->put($path, $bytes);
    $disk->put("{$base}/kurs-{$this->course->id}/unrelated.pdf", $bytes);

    $other = TeachingCourse::factory()->create($this->scope + ['user_id' => $this->teacher->id]);
    $membership = $other->teachingCourseStudents()->create(['user_id' => $this->student->id]);
    $disk->put("{$base}/kurs-{$other->id}/2026-12-10-".hash('sha256', $bytes).'.pdf', $bytes);
    $otherScope = ['course' => $other, 'courseStudent' => $membership, 'folder' => 'mahnungen'];

    $url = $this->getJson(route('teaching.course-student-files.direct-warnings', $scope))->assertOk()->assertJsonCount(1)
        ->assertJsonPath('0.date', '2026-12-09')->json('0.url');
    expect($this->get($url)->assertDownload('Sokrates-Original-2026-12-09.pdf')->streamedContent())->toBe($bytes);
    $this->getJson($url.'.txt')->assertNotFound();
    $this->getJson(route('teaching.course-student-files.direct-warning', $otherScope + ['filename' => basename($url)]))->assertNotFound();
    $this->getJson(route('teaching.course-student-files.direct-warning', $otherScope + ['filename' => $filename]))->assertNotFound();
    $this->getJson(route('teaching.course-student-files.direct-warnings', [...$scope, 'courseStudent' => $membership]))->assertNotFound();

    $disk->put($path, 'Beschädigt');
    $this->getJson($url)->assertConflict();
    $this->actingAs($this->student, 'sanctum')->getJson($url)->assertForbidden();
});
