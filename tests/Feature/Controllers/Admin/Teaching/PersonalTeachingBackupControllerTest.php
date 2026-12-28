<?php

use App\Models\AdminUserChangeAudit;
use App\Models\Import116;
use App\Models\PersonalTeachingBackup;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\TeachingClassHeadEmail;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseBehaviourEntry;
use App\Models\TeachingCourseDate;
use App\Models\TeachingCourseDateMaterial;
use App\Models\TeachingCourseDateMaterialAttachment;
use App\Models\TeachingCourseStudent;
use App\Models\TeachingCourseStudentCategoryEvaluation;
use App\Models\TeachingCourseStudentEntry;
use App\Models\TeachingCourseStudentEntryNotification;
use App\Models\TeachingCourseWork;
use App\Models\TeachingCourseWorkGroupStudent;
use App\Models\TeachingCurriculum;
use App\Models\TeachingCurriculumDocument;
use App\Models\TeachingEntryArea;
use App\Models\TeachingEntryDefinition;
use App\Models\TeachingEntryGradingPart;
use App\Models\TeachingHoliday;
use App\Models\TeachingImportedCurriculum;
use App\Models\TeachingSchema;
use App\Models\User;
use App\Models\UserGroup;
use App\Models\UserGroupMember;
use App\Services\PersonalTeachingBackupEncryption;
use App\Services\PersonalTeachingBackupFileService;
use App\Services\PersonalTeachingBackupRecoveryService;
use App\Services\PersonalTeachingBackupService;
use App\Services\ProfileSecurityConfirmation;
use App\Services\TeachingBackupTemporaryFile;
use App\Services\TeachingSokratesPdf;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'personal_teaching_backups.active_key' => 'personal-fixture-one',
        'personal_teaching_backups.keys' => json_encode(['personal-fixture-one' => base64_encode(random_bytes(32))], JSON_THROW_ON_ERROR),
    ]);
    Storage::fake('local');
    Mail::fake();
    Role::findOrCreate('teacher', 'web');
    $this->school = School::factory()->create();
    $this->schoolyear = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    $this->oldSchoolyear = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    enableSchoolToolModuleForTests($this->school, 'teaching');
    grantSchoolToolLicenceForTests($this->school, 'Lehrertool');
    $this->owner = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'teaching_behaviour_by_schoolyear' => [
            $this->schoolyear->id => [['label' => 'Aktuell']],
            $this->oldSchoolyear->id => [['label' => 'Früher']],
        ],
    ]);
    $this->owner->assignRole('teacher');
    $this->peer = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $this->peer->assignRole('teacher');
    $this->actingAs($this->owner, 'sanctum');
});

/** @return array<string, Model> */
function personalTeachingBackupGraph(User $owner, Schoolyear $schoolyear): array
{
    $scope = ['school_id' => $owner->school_id, 'schoolyear_id' => $schoolyear->id, 'user_id' => $owner->id];
    $student = User::factory()->create(['school_id' => $owner->school_id, 'schoolyear_id' => $schoolyear->id]);
    $area = TeachingEntryArea::factory()->create($scope);
    $part = TeachingEntryGradingPart::factory()->create([...$scope, 'teaching_entry_area_id' => $area->id]);
    $definition = TeachingEntryDefinition::factory()->create([
        ...$scope, 'teaching_entry_area_id' => $area->id, 'teaching_entry_grading_part_id' => $part->id,
        'short_name' => 'M', 'category' => 'Benotung',
    ]);
    $schema = TeachingSchema::query()->create([...$scope, 'schema_id' => 'personal-schema', 'name' => 'Schema', 'works' => [], 'grading' => []]);
    $curriculum = TeachingCurriculum::query()->create([
        ...$scope, 'title' => 'Persönlicher Lehrplan', 'topics' => [['id' => 'topic', 'title' => 'Thema', 'units' => [['id' => 'unit', 'title' => 'Einheit']]]],
    ]);
    $unitPath = "teaching/curriculum_unit_files/{$curriculum->id}/personal-unit.txt";
    Storage::disk('local')->put($unitPath, 'Einheitsdatei');
    $document = TeachingCurriculumDocument::query()->create([
        'teaching_curriculum_id' => $curriculum->id, 'topic_id' => 'topic', 'unit_id' => 'unit',
        'source_type' => 'unit_file', 'name' => 'Einheit.txt', 'storage_disk' => 'local',
        'file_path' => $unitPath, 'mime_type' => 'text/plain', 'size_bytes' => 13,
    ]);
    $uploadPath = "{$owner->school_id}/curricula/{$curriculum->id}/upload.txt";
    Storage::disk('local')->put($uploadPath, 'Hochgeladenes Dokument');
    $upload = TeachingCurriculumDocument::query()->create([
        'teaching_curriculum_id' => $curriculum->id, 'source_type' => 'upload', 'name' => 'Upload.txt',
        'file_path' => "app/private/{$uploadPath}", 'mime_type' => 'text/plain', 'size_bytes' => 22,
    ]);
    Storage::disk('local')->put('teaching/imported_curricula/11111111-1111-4111-8111-111111111111.zip', 'Importarchiv');
    $imported = TeachingImportedCurriculum::factory()->create([
        'school_id' => $owner->school_id, 'user_id' => $owner->id, 'adopted_curriculum_id' => $curriculum->id,
        'materials' => ['archive_path' => 'teaching/imported_curricula/11111111-1111-4111-8111-111111111111.zip'],
    ]);
    $course = TeachingCourse::factory()->create([
        ...$scope, 'title' => 'Persönlicher Kurs', 'teaching_curriculum_id' => $curriculum->id,
        'teaching_entry_area_id' => $area->id, 'teaching_schema_id' => $schema->schema_id,
    ]);
    $courseStudent = TeachingCourseStudent::query()->create([
        'teaching_course_id' => $course->id, 'user_id' => $student->id,
        'comment' => 'Bemerkung', 'sem_1_grade' => '2', 'stars' => ['2026-09-01'],
    ]);
    $courseStudent->forceFill(['special_information' => 'Vertrauliche persönliche Notiz'])->save();
    $courseStudent->delete();
    $date = TeachingCourseDate::query()->create([
        'teaching_course_id' => $course->id, 'date' => '2026-09-10', 'hours' => [1, 2],
        'content' => 'Lerninhalt', 'attendance' => [(string) $student->id => ['present' => true]], 'status' => [],
    ]);
    $material = TeachingCourseDateMaterial::query()->create(['teaching_course_date_id' => $date->id, 'title' => 'Arbeitsblatt']);
    $attachmentPath = "teaching/course_date_materials/{$material->id}/personal.txt";
    Storage::disk('local')->put($attachmentPath, 'Arbeitsblattinhalt');
    $attachment = TeachingCourseDateMaterialAttachment::query()->create([
        'teaching_course_date_material_id' => $material->id, 'name' => 'Blatt.txt',
        'file_path' => $attachmentPath, 'mime_type' => 'text/plain', 'size_bytes' => 18,
    ]);
    $work = TeachingCourseWork::query()->create([
        'teaching_course_id' => $course->id, 'type' => 'M', 'title' => 'Gruppenarbeit',
        'groups' => [['students' => [$student->id]]], 'status' => [],
    ]);
    $workStudent = TeachingCourseWorkGroupStudent::query()->create([
        'teaching_course_work_id' => $work->id, 'teaching_course_id' => $course->id,
        'user_id' => $student->id, 'group_index' => 1, 'group_name' => 'Gruppe 1',
    ]);
    $entry = TeachingCourseStudentEntry::query()->create([
        'teaching_course_id' => $course->id, 'user_id' => $student->id, 'teaching_course_work_id' => $work->id,
        'date' => '2026-09-10', 'description' => 'Ergebnis', 'type' => 'M', 'grade' => '2', 'status' => [],
    ]);
    $notification = TeachingCourseStudentEntryNotification::query()->create([
        'teaching_course_student_entry_id' => $entry->id, 'recipient_type' => 'student',
        'recipient_label' => 'Schüler', 'email' => $student->email, 'informed_at' => now(),
        'confirmed_at' => now(), 'confirmed_by_user_id' => $student->id,
    ]);
    $behaviour = TeachingCourseBehaviourEntry::query()->create([
        'teaching_course_id' => $course->id, 'user_id' => $student->id, 'date' => '2026-09-10',
        'description' => 'Erinnerung', 'type' => 'note', 'kind' => 'negative', 'reminder_email_sent_at' => now(),
    ]);
    $evaluation = TeachingCourseStudentCategoryEvaluation::query()->create([
        'teaching_course_id' => $course->id, 'user_id' => $student->id, 'semester' => 1, 'category_name' => 'Mitarbeit', 'value' => '2',
    ]);
    $holiday = TeachingHoliday::query()->create([...$scope, 'scope' => 'teacher', 'date' => '2026-10-01', 'reason' => 'Persönlich frei']);
    $classHead = TeachingClassHeadEmail::query()->create([...$scope, 'class_name' => '1A', 'email_1' => 'head@example.test']);
    $group = UserGroup::query()->create([
        'school_id' => $owner->school_id, 'type' => UserGroup::TYPE_OWN, 'name' => 'Kursgruppe',
        'created_by_user_id' => $owner->id, 'teaching_course_id' => $course->id,
        'teaching_course_group_type' => UserGroup::TEACHING_COURSE_GROUP_TYPE_STUDENTS,
    ]);
    $member = UserGroupMember::query()->create([
        'user_group_id' => $group->id, 'school_id' => $owner->school_id,
        'linked_user_id' => $student->id, 'member_provider' => UserGroupMember::PROVIDER_USER,
        'member_ref' => (string) $student->id, 'source_schoolyear_id' => $schoolyear->id,
        'display_name' => 'Schüler', 'added_by_user_id' => $owner->id,
    ]);

    return compact('student', 'area', 'part', 'definition', 'schema', 'curriculum', 'document', 'upload', 'imported', 'course', 'courseStudent', 'date', 'material', 'attachment', 'work', 'workStudent', 'entry', 'notification', 'behaviour', 'evaluation', 'holiday', 'classHead', 'group', 'member');
}

test('personal backups contain the complete owned graph across schoolyears without account secrets or peer data', function () {
    $graph = personalTeachingBackupGraph($this->owner, $this->schoolyear);
    $oldCourse = TeachingCourse::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->oldSchoolyear->id, 'user_id' => $this->owner->id]);
    $peerCourse = TeachingCourse::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->peer->id]);
    $otherSchool = School::factory()->create();
    $otherCourse = TeachingCourse::factory()->create(['school_id' => $otherSchool->id, 'user_id' => $this->owner->id]);

    Mail::fake();
    $response = $this->postJson('/api/admin/teaching/personal-backups', ['user_id' => $this->peer->id])->assertCreated();
    Mail::assertNothingOutgoing();
    $backup = PersonalTeachingBackup::query()->findOrFail($response->json('data.id'));
    $payload = $backup->payload;
    foreach ($graph as $key => $model) {
        if ($key !== 'student') {
            expect(collect($payload['tables'][$model->getTable()])->pluck('id'))->toContain($model->id);
        }
    }
    expect(collect($payload['tables']['teaching_courses'])->pluck('id'))->toContain($oldCourse->id)
        ->not->toContain($peerCourse->id, $otherCourse->id);
    expect($payload['tables'])->not->toHaveKey('users')
        ->and($payload['settings'])->not->toHaveKeys(['password', 'remember_token', 'email', 'roles'])
        ->and(json_decode($payload['settings']['teaching_behaviour_by_schoolyear'], true))->toHaveKeys([$this->schoolyear->id, $this->oldSchoolyear->id])
        ->and($payload['files'])->toHaveCount(4)
        ->and($backup->user_id)->toBe($this->owner->id)
        ->and($backup->getRawOriginal('payload'))->not->toContain('Persönlicher Kurs', 'Vertrauliche persönliche Notiz');
    $response->assertJsonMissingPath('data.payload');
    $this->getJson('/api/admin/teaching/personal-backups')->assertOk()->assertJsonMissingPath('data.0.payload');
});

test('personal backups include synchronised attachments and school-restored curriculum files', function () {
    $graph = personalTeachingBackupGraph($this->owner, $this->schoolyear);
    $synchronisationDirectory = "teaching/synchronisation/{$this->school->id}";
    $restoredDirectory = "teaching/curriculum_documents/{$graph['curriculum']->id}";
    $files = [
        [$graph['document'], $synchronisationDirectory.'/'.hash('sha256', 'Lehrplandokument').'.txt', 'Lehrplandokument'],
        [$graph['attachment'], $synchronisationDirectory.'/'.hash('sha256', 'Kursmaterial').'-sync-1.txt', 'Kursmaterial'],
        [$graph['upload'], $restoredDirectory.'/11111111-1111-4111-8111-111111111111-upload.txt', 'Wiederhergestelltes Dokument'],
    ];
    foreach ($files as [$model, $path, $contents]) {
        Storage::disk('local')->put($path, $contents);
        $attributes = ['file_path' => $path];
        if ($model instanceof TeachingCurriculumDocument) {
            $attributes['storage_disk'] = 'local';
        }
        $model->forceFill($attributes)->save();
    }

    $response = $this->postJson('/api/admin/teaching/personal-backups')->assertCreated();
    $backup = PersonalTeachingBackup::query()->findOrFail($response->json('data.id'));

    foreach ($files as [$model, $path, $contents]) {
        $file = collect($backup->payload['files'])->firstWhere(
            fn (array $file): bool => $file['table'] === $model->getTable() && $file['id'] === $model->id,
        );
        expect($file)->toMatchArray(['disk' => 'local', 'content' => base64_encode($contents)])
            ->and($model->fresh()->file_path)->toBe($path);
    }
});

test('personal backups reject synchronised or school-restored references outside their owner scope', function (string $kind) {
    $graph = personalTeachingBackupGraph($this->owner, $this->schoolyear);
    $otherSchool = School::factory()->create();
    $graph[$kind === 'other-school' ? 'attachment' : 'document']->forceFill([
        'file_path' => match ($kind) {
            'other-school' => "teaching/synchronisation/{$otherSchool->id}/".hash('sha256', 'Fremde Datei').'.txt',
            'other-curriculum' => 'teaching/curriculum_documents/'.($graph['curriculum']->id + 1).'/11111111-1111-4111-8111-111111111111-upload.txt',
            'unexpected-name' => "teaching/synchronisation/{$this->school->id}/arbitrary.txt",
        },
    ])->save();

    $this->postJson('/api/admin/teaching/personal-backups')
        ->assertUnprocessable()
        ->assertJsonPath('errors.backup.0', 'Eine Unterrichtsdatei liegt außerhalb des zulässigen Speicherbereichs.');
    expect(PersonalTeachingBackup::query()->count())->toBe(0);
})->with(['other-school', 'other-curriculum', 'unexpected-name']);

test('personal backups fail as a whole when a synchronised file is missing from private storage', function () {
    $graph = personalTeachingBackupGraph($this->owner, $this->schoolyear);
    $graph['document']->forceFill([
        'file_path' => "teaching/synchronisation/{$this->school->id}/".hash('sha256', 'Fehlende Datei').'.txt',
        'storage_disk' => null,
    ])->save();

    $this->postJson('/api/admin/teaching/personal-backups')
        ->assertUnprocessable()
        ->assertJsonPath('errors.backup.0', 'Eine Unterrichtsdatei fehlt oder kann nicht gelesen werden. Es wurde keine unvollständige Sicherung angelegt.');
    expect(PersonalTeachingBackup::query()->count())->toBe(0);
});

test('personal backup student identities contain only the fields needed for administrator recovery', function () {
    $graph = personalTeachingBackupGraph($this->owner, $this->schoolyear);
    $graph['student']->forceFill([
        'first_name' => 'Anna', 'last_name' => 'Mustermann', 'schoolclass' => '1A',
        'remember_token' => 'private-authentication-token',
    ])->save();
    $importStudent = Import116::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'student_code' => 'RECOVERY-42', 'first_name' => 'Ben', 'last_name' => 'Beispiel', 'class' => '1B',
        'mother_phone_1' => 'private-family-phone',
    ]);
    TeachingCourseStudent::query()->create(['teaching_course_id' => $graph['course']->id, 'import116_id' => $importStudent->id]);

    $payload = app(PersonalTeachingBackupService::class)->create($this->owner)->payload;
    $userIdentity = collect($payload['identities']['users'])->firstWhere('id', $graph['student']->id);
    $importIdentity = collect($payload['identities']['imports'])->firstWhere('id', $importStudent->id);

    expect($userIdentity)->toEqual([
        'id' => $graph['student']->id, 'school_id' => $this->school->id,
        'last_name' => 'Mustermann', 'first_name' => 'Anna', 'email' => $graph['student']->email, 'schoolclass' => '1A',
    ])->and($importIdentity)->toEqual([
        'id' => $importStudent->id, 'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'student_code' => 'RECOVERY-42', 'last_name' => 'Beispiel', 'first_name' => 'Ben', 'class' => '1B', 'email' => $importStudent->email, 'user_id' => null,
    ])->and(json_encode($payload))->not->toContain('private-authentication-token', 'private-family-phone', $graph['student']->getRawOriginal('password'));
    expect(collect($payload['identities']['users'])->pluck('id'))->not->toContain($this->peer->id);
});

test('personal backups with large files can be created downloaded imported and restored', function (array $fileSizes) {
    $curriculum = TeachingCurriculum::query()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->owner->id, 'title' => 'Große Unterrichtsdateien', 'topics' => [],
    ]);
    $disk = Storage::disk('local');
    $documents = [];
    foreach ($fileSizes as $index => $size) {
        $path = "teaching/curriculum_unit_files/{$curriculum->id}/{$index}.txt";
        $content = str_repeat(chr(65 + $index), $size);
        $disk->put($path, $content);
        $document = TeachingCurriculumDocument::query()->create([
            'teaching_curriculum_id' => $curriculum->id, 'source_type' => 'unit_file', 'name' => "{$index}.txt",
            'file_path' => $path, 'storage_disk' => 'local', 'mime_type' => 'text/plain', 'size_bytes' => $size,
        ]);
        $documents[] = [$document, hash('sha256', $content)];
        unset($content);
    }

    $backup = $this->postJson('/api/admin/teaching/personal-backups')->assertCreated()
        ->assertJsonPath('data.summary.files', count($fileSizes));
    $backupId = $backup->json('data.id');
    $archiveBytes = $backup->json('data.summary.archive_bytes');
    confirmSensitiveAdminAction($this, $this->owner, ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_EXPORT, $backupId);
    $download = $this->get("/api/admin/teaching/personal-backups/{$backupId}/download")->assertOk()
        ->assertDownload("unterricht-sicherung-{$backupId}.schooltool");
    $upload = UploadedFile::fake()->createWithContent('unterricht.schooltool', $download->streamedContent());
    unset($download);
    if ($archiveBytes !== null) {
        expect($upload->getSize())->toBe($archiveBytes)->toBeGreaterThan(array_sum($fileSizes));
    } elseif (array_sum($fileSizes) === 60 * 1024 * 1024) {
        expect($upload->getSize())->toBeGreaterThan(100 * 1024 * 1024);
    }
    foreach ($documents as [$document]) {
        $disk->delete($document->file_path);
    }

    $importId = $this->postJson('/api/admin/teaching/personal-backups/import', ['backup' => $upload])
        ->assertCreated()->json('data.id');
    $imported = PersonalTeachingBackup::query()->findOrFail($importId);
    $context = app(PersonalTeachingBackupRecoveryService::class)->restoreContext($imported);
    unset($imported);
    confirmSensitiveAdminAction($this, $this->owner, ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_RESTORE, $importId, $context);
    $this->postJson("/api/admin/teaching/personal-backups/{$importId}/restore", ['confirm_restore' => true])->assertOk();

    foreach ($documents as [$document, $sha256]) {
        expect(hash_file('sha256', $disk->path($document->fresh()->file_path)))->toBe($sha256);
    }
    Mail::assertNothingOutgoing();
})->with([
    'one file beyond the old file limit' => [[26 * 1024 * 1024]],
    'multiple files that exceed the default MySQL packet after inline encoding' => [[30 * 1024 * 1024, 30 * 1024 * 1024]],
]);

test('personal archives stream hundreds of megabytes through creation download import and restore', function () {
    $previousMemoryLimit = ini_set('memory_limit', '256M');
    try {
        $curriculum = TeachingCurriculum::query()->create([
            'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $this->owner->id, 'title' => 'Großer Lehrplan', 'topics' => [],
        ]);
        $disk = Storage::disk('local');
        $folder = "teaching/curriculum_unit_files/{$curriculum->id}";
        $disk->makeDirectory($folder);
        $path = "$folder/gross.bin";
        $size = 600 * 1024 * 1024;
        $source = fopen($disk->path($path), 'wb');
        expect(ftruncate($source, $size))->toBeTrue();
        fclose($source);
        $expectedHash = hash_file('sha256', $disk->path($path));
        $document = TeachingCurriculumDocument::query()->create([
            'teaching_curriculum_id' => $curriculum->id, 'source_type' => 'unit_file', 'name' => 'gross.bin',
            'file_path' => $path, 'storage_disk' => 'local', 'mime_type' => 'application/octet-stream', 'size_bytes' => $size,
        ]);

        $created = $this->postJson('/api/admin/teaching/personal-backups')->assertCreated()->assertJsonPath('data.summary.files', 1);
        $id = $created->json('data.id');
        $archiveBytes = $created->json('data.summary.archive_bytes');
        expect($archiveBytes)->toBeGreaterThan($size);
        confirmSensitiveAdminAction($this, $this->owner, ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_EXPORT, $id);
        $download = $this->get("/api/admin/teaching/personal-backups/{$id}/download")
            ->assertDownload("unterricht-sicherung-{$id}.schooltool")
            ->assertHeader('Content-Length', (string) $archiveBytes);
        $temporary = new TeachingBackupTemporaryFile;
        $destination = fopen($temporary->path, 'wb');
        ob_start(static function (string $bytes) use ($destination): string {
            if (fwrite($destination, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('Unable to stage the test download.');
            }

            return '';
        }, 1024 * 1024);
        try {
            $download->baseResponse->sendContent();
        } finally {
            ob_end_flush();
            fclose($destination);
        }
        expect(filesize($temporary->path))->toBe($archiveBytes);

        $upload = fopen($temporary->path, 'rb');
        try {
            $importedId = $this->call('PUT', '/api/admin/teaching/personal-backups/import', [], [], [], [
                'CONTENT_TYPE' => 'application/octet-stream',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_SCHOOLTOOL_BACKUP_LENGTH' => $archiveBytes,
            ], $upload)->assertCreated()->assertJsonPath('data.summary.archive_bytes', $archiveBytes)->json('data.id');
        } finally {
            fclose($upload);
        }
        $disk->delete($path);
        $context = app(PersonalTeachingBackupRecoveryService::class)->restoreContext(PersonalTeachingBackup::query()->findOrFail($importedId));
        confirmSensitiveAdminAction($this, $this->owner, ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_RESTORE, $importedId, $context);
        $this->postJson("/api/admin/teaching/personal-backups/{$importedId}/restore", ['confirm_restore' => true])->assertOk();
        $restored = $disk->path($document->fresh()->file_path);
        expect(filesize($restored))->toBe($size)->and(hash_file('sha256', $restored))->toBe($expectedHash);
    } finally {
        ini_set('memory_limit', $previousMemoryLimit);
    }
});

test('personal backup import accepts a binary request and rejects an incomplete request', function () {
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    $contents = app(PersonalTeachingBackupFileService::class)->contents($backup);
    $url = '/api/admin/teaching/personal-backups/import';
    $headers = ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'];

    $this->call('PUT', $url, [], [], [], $headers + ['HTTP_X_SCHOOLTOOL_BACKUP_LENGTH' => strlen($contents) + 1], $contents)
        ->assertUnprocessable();
    $this->call('PUT', $url, [], [], [], $headers + ['HTTP_X_SCHOOLTOOL_BACKUP_LENGTH' => strlen($contents)], $contents)
        ->assertCreated()->assertJsonPath('data.mail_status', 'imported');
    expect(PersonalTeachingBackup::query()->count())->toBe(2);
});

test('personal restore reinstates all rows references files and settings while preserving peers and unrelated user data', function () {
    $graph = personalTeachingBackupGraph($this->owner, $this->schoolyear);
    $notice = TeachingCourseStudentEntry::query()->create([
        'teaching_course_id' => $graph['course']->id, 'user_id' => $graph['entry']->user_id, 'type' => 'FW', 'date' => now(),
    ]);
    $directory = TeachingSokratesPdf::directory($this->school->id, $notice->user_id, $notice->id);
    $original = $directory.'/'.Str::uuid().'.pdf';
    Storage::disk('local')->put($original, '%PDF-1.4 Synthetic original');
    $notice->forceFill(['sokrates_pdf_disk' => 'local', 'sokrates_pdf_path' => $original])->save();
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    Storage::disk('local')->delete($original);
    $expected = [];
    foreach ($graph as $key => $model) {
        $expected[$key] = (array) DB::table($model->getTable())->find($model->id);
    }
    $peerCourse = TeachingCourse::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->peer->id, 'title' => 'Fremder Kurs']);
    $unrelatedGroup = UserGroup::query()->create(['school_id' => $this->school->id, 'created_by_user_id' => $this->owner->id, 'type' => UserGroup::TYPE_OWN, 'name' => 'Andere Anwendung']);
    $schoolHoliday = TeachingHoliday::query()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'scope' => 'school', 'date' => '2026-10-02', 'reason' => 'Schulfrei']);
    $addedCourse = TeachingCourse::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->owner->id]);
    $this->owner->forceFill(['first_name' => 'Profil bleibt', 'password' => Hash::make('new-account-password'), 'teaching_behaviour_by_schoolyear' => []])->save();
    $password = $this->owner->getRawOriginal('password');
    $graph['course']->update(['title' => 'Geändert']);
    DB::table('teaching_course_student_entries')->where('id', $graph['entry']->id)->delete();
    DB::table('teaching_course_students')->where('id', $graph['courseStudent']->id)->delete();
    Storage::disk('local')->put($graph['document']->file_path, 'Verändert');
    Storage::disk('local')->delete($graph['attachment']->file_path);

    confirmPersonalTeachingBackupRestore($this, $this->owner, $backup->id, 'new-account-password');
    $this->postJson("/api/admin/teaching/personal-backups/{$backup->id}/restore", ['confirm_restore' => true])->assertOk();

    foreach ($graph as $key => $model) {
        $actual = (array) DB::table($model->getTable())->find($model->id);
        $expectedRow = $expected[$key];
        foreach (['created_at', 'updated_at', 'file_path', 'storage_disk', 'materials', 'export_key'] as $column) {
            unset($actual[$column], $expectedRow[$column]);
        }
        expect($actual)->toEqual($expectedRow);
    }
    expect((int) $graph['work']->fresh()->teaching_entry_definition_id)->toBe($graph['definition']->id)
        ->and((int) $graph['entry']->fresh()->teaching_entry_definition_id)->toBe($graph['definition']->id);
    expect($graph['courseStudent']->fresh()->special_information)->toBe('Vertrauliche persönliche Notiz');
    expect(Storage::disk('local')->get($graph['document']->fresh()->file_path))->toBe('Einheitsdatei');
    expect(Storage::disk('local')->get($graph['upload']->fresh()->file_path))->toBe('Hochgeladenes Dokument');
    expect(Storage::disk('local')->get($graph['attachment']->fresh()->file_path))->toBe('Arbeitsblattinhalt');
    expect(Storage::disk('local')->get($graph['imported']->fresh()->materials['archive_path']))->toBe('Importarchiv');
    $restoredNotice = $notice->fresh();
    expect($restoredNotice->sokrates_pdf_path)
        ->toStartWith(TeachingSokratesPdf::directory($this->school->id, $notice->user_id, $notice->id, 'FW').'/')->not->toBe($original)
        ->and(Storage::disk('local')->get($restoredNotice->sokrates_pdf_path))->toBe('%PDF-1.4 Synthetic original');
    expect($this->owner->fresh()->first_name)->toBe('Profil bleibt')
        ->and($this->owner->fresh()->getRawOriginal('password'))->toBe($password)
        ->and($this->owner->fresh()->teaching_behaviour_by_schoolyear)->toHaveKeys([$this->schoolyear->id, $this->oldSchoolyear->id])
        ->and($peerCourse->fresh()->title)->toBe('Fremder Kurs')
        ->and($unrelatedGroup->fresh()->name)->toBe('Andere Anwendung')
        ->and($schoolHoliday->fresh()->reason)->toBe('Schulfrei');
    $this->assertDatabaseMissing('teaching_courses', ['id' => $addedCourse->id]);
    Mail::assertNothingSent();
});

test('personal restore derives legacy and untrusted definition IDs from restored scope and nulls orphans', function () {
    $graph = personalTeachingBackupGraph($this->owner, $this->schoolyear);
    expect((int) $graph['work']->fresh()->teaching_entry_definition_id)->toBe($graph['definition']->id)
        ->and((int) $graph['entry']->fresh()->teaching_entry_definition_id)->toBe($graph['definition']->id);

    $service = app(PersonalTeachingBackupService::class);
    $backup = $service->create($this->owner);
    $payload = $backup->payload;
    $foreignDefinitionId = TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->peer->id,
    ])->id;
    $orphanId = (int) DB::table('teaching_course_student_entries')->max('id') + 1000;
    foreach ($payload['tables']['teaching_course_student_entries'] as &$savedEntry) {
        if ((int) $savedEntry['id'] === (int) $graph['entry']->id) {
            $savedEntry['teaching_entry_definition_id'] = $foreignDefinitionId;
        }
    }
    unset($savedEntry);
    foreach ($payload['tables']['teaching_course_works'] as &$savedWork) {
        if ((int) $savedWork['id'] === (int) $graph['work']->id) {
            // Legacy archive row without the column must still bind to the restored matching definition.
            unset($savedWork['teaching_entry_definition_id']);
        }
    }
    unset($savedWork);
    $orphanRow = collect($payload['tables']['teaching_course_student_entries'])->firstWhere('id', $graph['entry']->id);
    $orphanRow['id'] = $orphanId;
    $orphanRow['type'] = 'UNBEKANNT';
    $orphanRow['teaching_entry_definition_id'] = $foreignDefinitionId;
    $payload['tables']['teaching_course_student_entries'][] = $orphanRow;
    $backup->forceFill(['payload' => $payload])->save();

    $service->restore($this->owner, $backup->fresh());

    expect($graph['definition']->fresh())->not->toBeNull()
        ->and((int) $graph['work']->fresh()->teaching_entry_definition_id)->toBe($graph['definition']->id)
        ->and((int) $graph['entry']->fresh()->teaching_entry_definition_id)->toBe($graph['definition']->id)
        ->and(DB::table('teaching_course_student_entries')->where('id', $orphanId)->value('teaching_entry_definition_id'))->toBeNull();
});

test('personal backup listing download and restore stay isolated from other administrators', function (bool $sameSchool) {
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    $administrator = $this->peer;
    if (! $sameSchool) {
        $school = School::factory()->create();
        $schoolyear = Schoolyear::factory()->create(['school_id' => $school->id]);
        enableSchoolToolModuleForTests($school, 'teaching');
        grantSchoolToolLicenceForTests($school, 'Lehrertool');
        $administrator = User::factory()->create(['school_id' => $school->id, 'schoolyear_id' => $schoolyear->id, 'is_active' => true]);
        $administrator->assignRole('teacher');
    }
    Role::findOrCreate('admin', 'web');
    $administrator->assignRole('admin');
    $this->actingAs($administrator, 'sanctum');
    $this->getJson('/api/admin/teaching/personal-backups')->assertOk()->assertJsonCount(0, 'data');
    $this->postJson("/api/admin/teaching/personal-backups/{$backup->id}/restore", ['confirm_restore' => true])->assertNotFound();
    $this->getJson("/api/admin/teaching/personal-backups/{$backup->id}/download")->assertNotFound();
})->with(['same school' => true, 'other school' => false]);

test('personal backup routes require authentication and a teaching role', function () {
    $this->app['auth']->forgetGuards();
    $this->getJson('/api/admin/teaching/personal-backups')->assertUnauthorized();
    $unprivileged = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id]);
    $this->actingAs($unprivileged, 'sanctum');
    $this->postJson('/api/admin/teaching/personal-backups')->assertForbidden();
    expect(PersonalTeachingBackup::query()->count())->toBe(0);
});

test('downloaded personal backups can be imported and restored after the server copy is removed', function () {
    $graph = personalTeachingBackupGraph($this->owner, $this->schoolyear);
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    confirmSensitiveAdminAction($this, $this->owner, ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_EXPORT, $backup->id);
    $response = $this->get("/api/admin/teaching/personal-backups/{$backup->id}/download")->assertOk();
    $response->assertDownload("unterricht-sicherung-{$backup->id}.schooltool");
    $contents = $response->streamedContent();
    expect($contents)->not->toContain('Vertrauliche persönliche Notiz', $this->owner->getRawOriginal('password'));
    $backup->delete();
    $this->deleteJson("/api/admin/teaching/courses/{$graph['course']->id}")->assertNoContent();

    $importedResponse = $this->postJson('/api/admin/teaching/personal-backups/import', [
        'backup' => UploadedFile::fake()->createWithContent('unterricht.schooltool', $contents),
    ])->assertCreated()->assertJsonMissingPath('data.payload');
    $id = $importedResponse->json('data.id');
    $this->postJson("/api/admin/teaching/personal-backups/{$id}/restore", ['confirm_restore' => true])->assertStatus(428);
    $context = app(PersonalTeachingBackupRecoveryService::class)->restoreContext(PersonalTeachingBackup::query()->findOrFail($id));
    confirmSensitiveAdminAction($this, $this->owner, ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_RESTORE, $id, $context);
    $this->postJson("/api/admin/teaching/personal-backups/{$id}/restore", ['confirm_restore' => true])->assertOk();

    expect($graph['course']->fresh()->title)->toBe('Persönlicher Kurs')
        ->and($graph['entry']->fresh()->grade)->toBe('2')
        ->and(TeachingCourseStudent::withTrashed()->findOrFail($graph['courseStudent']->id)->special_information)->toBe('Vertrauliche persönliche Notiz');
    Mail::assertNothingSent();
});

test('personal backup import rejects files owned by another user and tampered files', function () {
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    confirmSensitiveAdminAction($this, $this->owner, ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_EXPORT, $backup->id);
    $contents = $this->get("/api/admin/teaching/personal-backups/{$backup->id}/download")->assertOk()->streamedContent();
    $this->actingAs($this->peer, 'sanctum');
    $this->postJson('/api/admin/teaching/personal-backups/import', [
        'backup' => UploadedFile::fake()->createWithContent('fremd.schooltool', $contents),
    ])->assertForbidden();
    $this->actingAs($this->owner, 'sanctum');
    $this->postJson('/api/admin/teaching/personal-backups/import', [
        'backup' => UploadedFile::fake()->createWithContent('kaputt.schooltool', 'tampered-'.$contents),
    ])->assertUnprocessable();
    expect(PersonalTeachingBackup::query()->count())->toBe(1);
});

test('new personal backup files remain readable after an application key change', function () {
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    $files = app(PersonalTeachingBackupFileService::class);
    $contents = $files->contents($backup);
    $expected = $backup->payload;
    $originalEncrypter = Crypt::getFacadeRoot();
    Crypt::swap(new Encrypter(random_bytes(32), 'AES-256-CBC'));

    try {
        expect($files->import($this->owner, $contents)->payload)->toBe($expected)
            ->and($backup->fresh()->payload)->toBe($expected);
    } finally {
        Crypt::swap($originalEncrypter);
    }

    expect(PersonalTeachingBackup::query()->count())->toBe(2);
});

test('personal backup key rotation reads older files and writes the new active key', function () {
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    $files = app(PersonalTeachingBackupFileService::class);
    $contents = $files->contents($backup);
    $prefix = PersonalTeachingBackupEncryption::PREFIX;
    expect($contents)->toStartWith($prefix.'1:file:personal-fixture-one:')
        ->and($backup->getRawOriginal('payload'))->toStartWith($prefix.'1:record:personal-fixture-one:');

    $ring = json_decode(config('personal_teaching_backups.keys'), true, flags: JSON_THROW_ON_ERROR);
    $ring['personal-fixture-two'] = base64_encode(random_bytes(32));
    config([
        'personal_teaching_backups.active_key' => 'personal-fixture-two',
        'personal_teaching_backups.keys' => json_encode($ring, JSON_THROW_ON_ERROR),
    ]);
    $imported = $files->import($this->owner, $contents);
    expect($imported->payload)->toBe($backup->fresh()->payload)
        ->and($imported->getRawOriginal('payload'))->toStartWith($prefix.'1:record:personal-fixture-two:')
        ->and($files->contents($backup))->toStartWith($prefix.'1:file:personal-fixture-two:');

    unset($ring['personal-fixture-one']);
    config(['personal_teaching_backups.keys' => json_encode($ring, JSON_THROW_ON_ERROR)]);
    expect(fn () => $files->import($this->owner, $contents))->toThrow(ValidationException::class);
    expect($imported->fresh()->payload)->toBe($imported->payload);
});

test('personal backup keeps legacy rows readable and imports only independently encrypted files', function () {
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    $payload = $backup->payload;
    DB::table('personal_teaching_backups')->where('id', $backup->id)
        ->update(['payload' => Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR)), 'created_at' => '2026-01-02 03:04:05']);
    $backup->refresh();
    $legacy = Crypt::encryptString(json_encode([
        'format' => 'personal-teaching-backup', 'created_at' => $backup->created_at->toISOString(),
        'payload' => $payload, 'summary' => $backup->summary,
    ], JSON_THROW_ON_ERROR));
    $files = app(PersonalTeachingBackupFileService::class);
    expect($backup->fresh()->payload)->toBe($payload);
    $this->actingAs($this->owner, 'sanctum');
    $this->postJson('/api/admin/teaching/personal-backups/import', [
        'backup' => UploadedFile::fake()->createWithContent('legacy.schooltool', $legacy),
    ])->assertUnprocessable()->assertJsonValidationErrors('backup');

    $protected = $files->rekeyLegacyPortableFile((int) $this->owner->school_id, $this->owner->id, $legacy);

    $originalEncrypter = Crypt::getFacadeRoot();
    Crypt::swap(new Encrypter(random_bytes(32), 'AES-256-CBC'));
    try {
        $imported = $files->import($this->owner, $protected);
        expect($imported->getRawOriginal('payload'))->toStartWith(PersonalTeachingBackupEncryption::PREFIX)
            ->and($imported->payload)->toBe($payload)
            ->and($imported->summary)->toBe($backup->summary)
            ->and($imported->fresh()->created_at->toISOString())->toBe($backup->created_at->toISOString());
    } finally {
        Crypt::swap($originalEncrypter);
    }
});

test('personal backup writes fail closed without an independently configured key', function () {
    $this->actingAs($this->owner, 'sanctum');
    config(['personal_teaching_backups.active_key' => null]);
    $this->postJson('/api/admin/teaching/personal-backups')->assertServiceUnavailable();
    config([
        'personal_teaching_backups.active_key' => 'conflicting-app-key',
        'personal_teaching_backups.keys' => json_encode(['conflicting-app-key' => base64_encode(Crypt::getKey())], JSON_THROW_ON_ERROR),
    ]);
    $this->postJson('/api/admin/teaching/personal-backups')->assertServiceUnavailable();
    expect(PersonalTeachingBackup::query()->exists())->toBeFalse();
    Mail::assertNothingSent();
});

test('personal backup creation and import share a count quota without modifying existing backups', function () {
    config(['personal_teaching_backups.max_count' => 1]);
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    $file = app(PersonalTeachingBackupFileService::class)->contents($backup);
    $this->actingAs($this->owner, 'sanctum');

    $this->postJson('/api/admin/teaching/personal-backups')->assertConflict();
    $this->postJson('/api/admin/teaching/personal-backups/import', [
        'backup' => UploadedFile::fake()->createWithContent('same-owner.schooltool', $file),
    ])->assertConflict();
    $this->getJson('/api/admin/teaching/personal-backups')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $backup->id)->assertJsonPath('limits.count', 1);
    expect($backup->fresh()->payload)->toBe($backup->payload);
    expect(app(PersonalTeachingBackupService::class)->create($this->peer)->user_id)->toBe($this->peer->id);
    Mail::assertNothingSent();
});

test('the byte quota measures stored encrypted bytes including legacy records and allows an exact fit', function () {
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    $files = app(PersonalTeachingBackupFileService::class);
    $file = $files->contents($backup);
    $legacy = Crypt::encryptString(json_encode($backup->payload, JSON_THROW_ON_ERROR));
    $currentBytes = strlen($backup->getRawOriginal('payload'));
    DB::table('personal_teaching_backups')->where('id', $backup->id)->update(['payload' => $legacy]);
    config(['personal_teaching_backups.max_bytes' => strlen($legacy) + $currentBytes - 1]);
    $this->actingAs($this->owner, 'sanctum');

    $this->postJson('/api/admin/teaching/personal-backups/import', [
        'backup' => UploadedFile::fake()->createWithContent('same-owner.schooltool', $file),
    ])->assertConflict();
    config(['personal_teaching_backups.max_bytes' => strlen($legacy) + $currentBytes]);
    $this->postJson('/api/admin/teaching/personal-backups/import', [
        'backup' => UploadedFile::fake()->createWithContent('same-owner.schooltool', $file),
    ])->assertCreated();
    expect($backup->fresh()->getRawOriginal('payload'))->toBe($legacy);
    expect(PersonalTeachingBackup::where('user_id', $this->owner->id)->count())->toBe(2);
});

test('only an exact owner confirmation can delete one personal backup and free capacity', function () {
    config(['app.url' => 'http://localhost', 'personal_teaching_backups.max_count' => 2]);
    $service = app(PersonalTeachingBackupService::class);
    $first = $service->create($this->owner);
    $second = $service->create($this->owner);
    $url = '/api/admin/teaching/personal-backups';

    $this->actingAs($this->peer, 'sanctum')->deleteJson("$url/{$first->id}")->assertNotFound();
    $this->withHeader('Origin', config('app.url'))->actingAs($this->owner, 'sanctum')->actingAs($this->owner, 'web');
    $this->deleteJson("$url/{$first->id}")->assertStatus(428);
    $this->postJson($url)->assertConflict();
    confirmSensitiveAdminAction($this, $this->owner, ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_DELETE, $first->id);
    $this->deleteJson("$url/{$second->id}")->assertStatus(428);
    $this->deleteJson("$url/{$first->id}")->assertNoContent();
    $this->assertModelMissing($first);
    $this->assertModelExists($second);
    $this->postJson($url)->assertCreated();
    expect($second->fresh()->payload)->toBe($second->payload);
    $audit = AdminUserChangeAudit::where('event', 'personal_backup_deleted')->where('target_id', $this->owner->id)->sole();
    expect($audit->before['backup_id'])->toBe($first->id)->and($audit->after['deleted'])->toBeTrue();
});

test('personal backup deletion leaves a pending recovery available even with a valid proof', function () {
    $pending = app(PersonalTeachingBackupService::class)->create($this->owner);
    $pending->forceFill(['recovery_requested_at' => now()])->save();
    confirmSensitiveAdminAction($this, $this->owner, ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_DELETE, $pending->id);
    $this->deleteJson('/api/admin/teaching/personal-backups/'.$pending->id)->assertConflict();
    $this->assertModelExists($pending);
    expect(AdminUserChangeAudit::where('event', 'personal_backup_deleted')->exists())->toBeFalse();
});

test('a teacher confirms personal backup download and email delivery with an authenticator', function () {
    Notification::fake();
    $this->owner->forceFill(['is_2fa' => true, 'email_2fa' => 'factor@example.test'])->save();
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    $this->withHeader('Origin', config('app.url'))->actingAs($this->owner, 'web');
    $download = "/api/admin/teaching/personal-backups/{$backup->id}/download";
    $this->getJson($download)->assertStatus(428);
    $confirmation = [
        'purpose' => ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_EXPORT,
        'target_id' => $backup->id,
    ];
    $this->postJson('/api/admin/users/confirm-security', [...$confirmation, 'password' => 'wrong-password'])->assertUnprocessable();
    $this->postJson('/api/admin/users/confirm-security', [...$confirmation, 'password' => 'password'])->assertStatus(428);
    Notification::assertNothingSent();
    $secret = enrollTestAuthenticator($this->owner);
    $authenticator = new Google2FA;
    $start = $this->postJson('/api/admin/users/confirm-security', [...$confirmation, 'password' => 'password'])
        ->assertOk()->assertJson(['confirmed' => false, 'factor' => 'authenticator']);
    carryAdminSessionCookie($this, $start);
    $this->getJson($download)->assertStatus(428);
    $exportCodeTime = $authenticator->getTimestamp();
    $response = $this->postJson('/api/admin/users/confirm-security', [
        ...$confirmation, 'password' => 'password', 'code' => $authenticator->oathTotp($secret, $exportCodeTime),
    ])->assertOk()->assertJsonPath('confirmed', true);
    carryAdminSessionCookie($this, $response);
    $this->get($download)->assertDownload("unterricht-sicherung-{$backup->id}.schooltool");
    $send = "/api/admin/teaching/personal-backups/{$backup->id}/send-to-mailbox";
    $this->postJson($send)->assertStatus(428);

    $confirmation['context'] = ['delivery' => 'email'];
    $deliveryCodeTime = max($authenticator->getTimestamp(), $exportCodeTime + 1);
    $confirmed = $this->postJson('/api/admin/users/confirm-security', [
        ...$confirmation, 'password' => 'password', 'code' => $authenticator->oathTotp($secret, $deliveryCodeTime),
    ])->assertOk()->assertJsonPath('confirmed', true);
    carryAdminSessionCookie($this, $confirmed);
    $this->getJson($download)->assertStatus(428);
    $this->postJson($send)->assertOk();
    $this->postJson($send)->assertStatus(428);
});

test('personal restore requires explicit confirmation before changing records', function () {
    $course = TeachingCourse::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->owner->id]);
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    $course->update(['title' => 'Aktueller Stand']);
    $this->postJson("/api/admin/teaching/personal-backups/{$backup->id}/restore")->assertUnprocessable()->assertJsonValidationErrors('confirm_restore');
    expect($course->fresh()->title)->toBe('Aktueller Stand');
});

test('a teacher restores only the backup confirmed with the current password and a fresh authenticator code', function () {
    Notification::fake();
    $this->owner->forceFill(['is_2fa' => true, 'email_2fa' => 'factor@example.test'])->save();
    $course = TeachingCourse::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->owner->id]);
    $originalTitle = $course->title;
    $service = app(PersonalTeachingBackupService::class);
    $backup = $service->create($this->owner);
    $otherBackup = $service->create($this->owner);
    $course->update(['title' => 'Aktueller Stand']);
    $this->withHeader('Origin', config('app.url'))->actingAs($this->owner, 'web');
    $url = "/api/admin/teaching/personal-backups/{$backup->id}/restore";
    $selection = ['confirm_restore' => true];
    $confirmation = ['target_id' => $backup->id, 'password' => 'password'];
    $confirmUrl = '/api/admin/users/confirm-security';

    $export = [...$confirmation, 'purpose' => ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_EXPORT];
    $review = $this->getJson("/api/admin/teaching/personal-backups/{$backup->id}/restore-review")->assertOk()->json('data');
    $restore = [...$confirmation, 'purpose' => ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_RESTORE, 'context' => ['mapping_digest' => $review['mapping_digest']]];
    $this->postJson($confirmUrl, $restore)->assertStatus(428);
    Notification::assertNothingSent();
    $secret = enrollTestAuthenticator($this->owner);
    $authenticator = new Google2FA;
    $exportCodeTime = $authenticator->getTimestamp();
    $exportCode = $authenticator->oathTotp($secret, $exportCodeTime);
    $response = $this->postJson($confirmUrl, [...$export, 'code' => $exportCode])->assertOk()->assertJsonPath('confirmed', true);
    carryAdminSessionCookie($this, $response);
    $this->postJson($url, $selection)->assertStatus(428);

    $this->postJson($confirmUrl, [...$restore, 'password' => 'wrong-password'])->assertUnprocessable()->assertJsonValidationErrors('password');
    $this->postJson($url, $selection)->assertStatus(428);
    $this->postJson($confirmUrl, [...$restore, 'code' => $exportCode])->assertUnprocessable()->assertJsonValidationErrors('code');
    $restoreCodeTime = max($authenticator->getTimestamp(), $exportCodeTime + 1);
    $response = $this->postJson($confirmUrl, [...$restore, 'code' => $authenticator->oathTotp($secret, $restoreCodeTime)])->assertOk()->assertJsonPath('confirmed', true);
    carryAdminSessionCookie($this, $response);
    $this->postJson("/api/admin/teaching/personal-backups/{$otherBackup->id}/restore", $selection)->assertStatus(428);
    expect($course->fresh()->title)->toBe('Aktueller Stand');
    $this->postJson($url, $selection)->assertOk();
    $this->postJson($url, $selection)->assertStatus(428);
    expect($course->fresh()->title)->toBe($originalTitle);
});

test('personal restore rejects an id now owned by another teacher without modifying either owner', function () {
    $course = TeachingCourse::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->owner->id]);
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    $course->update(['user_id' => $this->peer->id, 'title' => 'Jetzt fremd']);
    confirmPersonalTeachingBackupRestore($this, $this->owner, $backup->id);
    $this->postJson("/api/admin/teaching/personal-backups/{$backup->id}/restore", ['confirm_restore' => true])->assertUnprocessable();
    expect($course->fresh()->user_id)->toBe($this->peer->id)->and($course->fresh()->title)->toBe('Jetzt fremd');
});

test('personal restore never reclaims a saved child id that now belongs to a foreign course', function () {
    $graph = personalTeachingBackupGraph($this->owner, $this->schoolyear);
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    $peerCourse = TeachingCourse::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->peer->id]);
    $graph['date']->update(['teaching_course_id' => $peerCourse->id, 'content' => 'Fremder Inhalt']);
    $this->deleteJson("/api/admin/teaching/courses/{$graph['course']->id}")->assertNoContent();

    confirmPersonalTeachingBackupRestore($this, $this->owner, $backup->id);
    $this->postJson("/api/admin/teaching/personal-backups/{$backup->id}/restore", ['confirm_restore' => true])->assertUnprocessable();

    expect($graph['date']->fresh()->teaching_course_id)->toBe($peerCourse->id)
        ->and($graph['date']->fresh()->content)->toBe('Fremder Inhalt');
    $this->assertDatabaseMissing('teaching_courses', ['id' => $graph['course']->id]);
});

test('personal restore refuses missing student references without creating user accounts', function () {
    $graph = personalTeachingBackupGraph($this->owner, $this->schoolyear);
    $service = app(PersonalTeachingBackupService::class);
    $backup = $service->create($this->owner);
    DB::table('users')->where('id', $graph['student']->id)->delete();
    $graph['course']->update(['title' => 'Aktueller Stand']);
    $count = User::query()->count();
    confirmPersonalTeachingBackupRestore($this, $this->owner, $backup->id);
    $this->postJson("/api/admin/teaching/personal-backups/{$backup->id}/restore", ['confirm_restore' => true])->assertUnprocessable();
    expect(fn () => $service->restore($this->owner, $backup))->toThrow(ValidationException::class);
    expect(User::query()->count())->toBe($count)->and($graph['course']->fresh()->title)->toBe('Aktueller Stand');
});

test('personal restore refuses a missing central import student without changing current teaching data', function () {
    $course = TeachingCourse::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->owner->id, 'title' => 'Original']);
    $importStudent = Import116::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id]);
    TeachingCourseStudent::query()->create(['teaching_course_id' => $course->id, 'import116_id' => $importStudent->id, 'sem_grade' => '1']);
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    DB::table('import116')->where('id', $importStudent->id)->delete();
    $course->update(['title' => 'Aktueller Stand']);

    confirmPersonalTeachingBackupRestore($this, $this->owner, $backup->id);
    $this->postJson("/api/admin/teaching/personal-backups/{$backup->id}/restore", ['confirm_restore' => true])->assertUnprocessable();

    expect($course->fresh()->title)->toBe('Aktueller Stand');
    $this->assertDatabaseMissing('import116', ['id' => $importStudent->id]);
});

test('personal restore handles swapped unique entry area names consistently', function () {
    $scope = ['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->owner->id];
    $first = TeachingEntryArea::factory()->create([...$scope, 'name' => 'Bereich A']);
    $second = TeachingEntryArea::factory()->create([...$scope, 'name' => 'Bereich B']);
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    $first->update(['name' => 'Vorübergehend']);
    $second->update(['name' => 'Bereich A']);
    $first->update(['name' => 'Bereich B']);

    confirmPersonalTeachingBackupRestore($this, $this->owner, $backup->id);
    $this->postJson("/api/admin/teaching/personal-backups/{$backup->id}/restore", ['confirm_restore' => true])->assertOk();

    expect($first->fresh()->name)->toBe('Bereich A')->and($second->fresh()->name)->toBe('Bereich B');
});

test('personal restore rejects corrupted file content before changing current data', function () {
    $graph = personalTeachingBackupGraph($this->owner, $this->schoolyear);
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    $payload = $backup->payload;
    $payload['files'][0]['content'] = base64_encode('Beschädigt');
    $backup->forceFill(['payload' => $payload])->save();
    $graph['course']->update(['title' => 'Aktueller Stand']);
    confirmPersonalTeachingBackupRestore($this, $this->owner, $backup->id);
    $this->postJson("/api/admin/teaching/personal-backups/{$backup->id}/restore", ['confirm_restore' => true])->assertUnprocessable();
    expect($graph['course']->fresh()->title)->toBe('Aktueller Stand');
});

test('personal restore protects foreign courses referencing a newly created personal curriculum', function () {
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    $curriculum = TeachingCurriculum::query()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->owner->id, 'title' => 'Geteilter Lehrplan', 'topics' => []]);
    $peerCourse = TeachingCourse::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->schoolyear->id, 'user_id' => $this->peer->id, 'teaching_curriculum_id' => $curriculum->id]);
    confirmPersonalTeachingBackupRestore($this, $this->owner, $backup->id);
    $this->postJson("/api/admin/teaching/personal-backups/{$backup->id}/restore", ['confirm_restore' => true])->assertUnprocessable();
    expect($curriculum->fresh())->not->toBeNull()->and($peerCourse->fresh()->teaching_curriculum_id)->toBe($curriculum->id);
});

test('personal restore rolls back completed writes when a later database write fails', function () {
    $graph = personalTeachingBackupGraph($this->owner, $this->schoolyear);
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    $graph['curriculum']->update(['title' => 'Aktueller Lehrplan']);
    $graph['course']->update(['title' => 'Aktueller Kurs']);
    $filesBefore = Storage::disk('local')->allFiles();
    $failureTriggered = false;
    DB::listen(function (QueryExecuted $query) use (&$failureTriggered): void {
        if (! $failureTriggered && preg_match('/^(insert|update)\b/i', $query->sql) && str_contains($query->sql, 'teaching_course_students')) {
            $failureTriggered = true;
            throw new RuntimeException('Injected isolated restore failure');
        }
    });

    try {
        app(PersonalTeachingBackupService::class)->restore($this->owner, $backup);
    } catch (Throwable) {
    }

    expect($failureTriggered)->toBeTrue()
        ->and($graph['curriculum']->fresh()->title)->toBe('Aktueller Lehrplan')
        ->and($graph['course']->fresh()->title)->toBe('Aktueller Kurs')
        ->and(Storage::disk('local')->allFiles())->toEqual($filesBefore);
});
