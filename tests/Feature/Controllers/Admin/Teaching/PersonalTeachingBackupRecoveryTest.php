<?php

use App\Models\AdminUserChangeAudit;
use App\Models\Import116;
use App\Models\PersonalTeachingBackup;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseDate;
use App\Models\TeachingCourseStudent;
use App\Models\TeachingCourseStudentEntry;
use App\Models\TeachingCourseStudentEntryNotification;
use App\Models\TeachingCourseWork;
use App\Models\User;
use App\Models\UserGroup;
use App\Models\UserGroupMember;
use App\Services\PersonalTeachingBackupService;
use App\Services\ProfileSecurityConfirmation;
use App\Services\TeachingWorkSubmissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['app.key' => 'base64:'.base64_encode(str_repeat('r', 32))]);
    config([
        'personal_teaching_backups.active_key' => 'personal-fixture',
        'personal_teaching_backups.keys' => json_encode(['personal-fixture' => base64_encode(random_bytes(32))], JSON_THROW_ON_ERROR),
    ]);
    Storage::fake('local');
    Mail::fake();
    foreach (['admin', 'teacher', 'student', 'teaching_admin', 'studentstimetables_user'] as $role) {
        Role::findOrCreate($role, 'web');
    }
    $this->school = School::factory()->create();
    $this->year = Schoolyear::factory()->create(['school_id' => $this->school->id]);
    enableSchoolToolModuleForTests($this->school, 'teaching');
    grantSchoolToolLicenceForTests($this->school, 'Lehrertool');
    $scope = ['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'is_active' => true];
    $this->owner = User::factory()->create($scope);
    $this->owner->assignRole('teacher');
    $this->admin = User::factory()->create($scope);
    $this->admin->assignRole('admin');
    $this->student = User::factory()->create([...$scope, 'first_name' => 'Anna', 'last_name' => 'Gesichert']);
    $this->student->assignRole('student');
    $this->target = User::factory()->create([...$scope, 'first_name' => 'Anna', 'last_name' => 'Wiederhergestellt']);
    $this->target->assignRole('student');
    $this->course = TeachingCourse::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'user_id' => $this->owner->id]);
    $this->membership = TeachingCourseStudent::query()->create(['teaching_course_id' => $this->course->id, 'user_id' => $this->student->id, 'sem_1_grade' => '2']);
    $this->actingAs($this->owner, 'sanctum');
});

function recoveryRequestUrl(PersonalTeachingBackup $backup): string
{
    return '/api/admin/teaching/personal-backups/'.$backup->id.'/request-recovery';
}

function recoveryResolveUrl(PersonalTeachingBackup $backup): string
{
    return '/api/admin/teaching/personal-backup-recovery/'.$backup->id.'/resolve';
}

test('personal recovery repairs stale group import IDs only with a unique matching account and year', function (string $scenario, bool $canRestore) {
    $current = Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->year->id,
        'user_id' => $scenario === 'different account' ? $this->target->id : $this->student->id,
    ]);
    $obsoleteId = $current->id + 100000;
    if ($scenario === 'two existing imports') {
        Import116::factory()->create([
            'id' => $obsoleteId,
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->year->id,
            'user_id' => $this->target->id,
        ]);
    }
    $group = UserGroup::query()->create([
        'school_id' => $this->school->id, 'type' => 'own', 'name' => 'Kurs', 'created_by_user_id' => $this->owner->id,
        'teaching_course_id' => $this->course->id, 'teaching_course_group_type' => 'students',
    ]);
    $referenceId = $scenario === 'stale metadata' ? $current->id : $obsoleteId;
    $metaId = $scenario === 'stale metadata' ? $obsoleteId : $current->id;
    $member = UserGroupMember::query()->create([
        'user_group_id' => $group->id, 'school_id' => $this->school->id,
        'member_provider' => UserGroupMember::PROVIDER_IMPORT116_STUDENT, 'member_ref' => 'import116.student:'.$referenceId,
        'linked_user_id' => $this->student->id, 'source_schoolyear_id' => $this->year->id,
        'meta' => ['import116_id' => $metaId, 'source' => 'fixture'],
    ]);
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    $url = '/api/admin/teaching/personal-backups/'.$backup->id;
    $review = $this->getJson($url.'/restore-review')->assertOk();
    expect($member->fresh()->member_ref)->toBe('import116.student:'.$referenceId)
        ->and($member->fresh()->meta['import116_id'])->toBe($metaId)
        ->and($member->fresh()->meta['source'])->toBe('fixture');

    confirmPersonalTeachingBackupRestore($this, $this->owner, $backup->id);
    $restore = $this->postJson($url.'/restore', ['confirm_restore' => true]);
    if ($canRestore) {
        $review->assertJsonPath('data.reference_error', null);
        $restore->assertOk();
        expect($member->fresh()->member_ref)->toBe('import116.student:'.$current->id)
            ->and($member->fresh()->meta['import116_id'])->toBe($current->id)
            ->and($member->fresh()->meta['source'])->toBe('fixture')
            ->and($member->fresh()->linked_user_id)->toBe($this->student->id);
    } else {
        expect($review->json('data.reference_error'))->toContain('widersprüchliche Zuordnung');
        $restore->assertUnprocessable();
        expect($member->fresh()->member_ref)->toBe('import116.student:'.$referenceId);
    }
})->with([
    'stale reference' => ['stale reference', true],
    'stale metadata' => ['stale metadata', true],
    'different linked account' => ['different account', false],
    'two existing imports' => ['two existing imports', false],
]);

test('admin can approve a deleted student and restore grades attendance work groups without changing accounts', function (string $submissionDisk, string $targetDisk) {
    config(['filesystems.teaching_work_submissions' => $submissionDisk]);
    Storage::fake(TeachingWorkSubmissions::OVH_DISK);
    $id = $this->student->id;
    $date = TeachingCourseDate::query()->create(['teaching_course_id' => $this->course->id, 'date' => '2026-09-10', 'hours' => [1], 'attendance' => ['s_'.$id => true], 'status' => ['att:'.$id.':1']]);
    $work = TeachingCourseWork::query()->create(['teaching_course_id' => $this->course->id, 'title' => 'Test', 'type' => 'M', 'groups' => [['student_ids' => [$id], 'grades' => [['student_id' => $id, 'grade' => '2']], 'comments' => [['student_id' => $id, 'comment' => 'Gut']], 'points' => [['student_id' => $id, 'points' => 7]]]]]);
    $logs = [];
    $notices = [];
    foreach (['tasks', 'results'] as $purpose) {
        $path = "teaching/work_dispatches/{$this->school->id}/{$work->id}/{$purpose}.txt";
        Storage::disk('local')->put($path, $purpose.' original');
        $logs[] = ['file_path' => $path, 'storage_disk' => 'local', 'sha256' => hash('sha256', $purpose.' original'), 'purpose' => $purpose, 'origin' => 'dispatch_import'];
        $notices[] = ['student_id' => $id, 'purpose' => $purpose, 'sent_at' => '2026-09-10T10:00:00Z', 'origin' => 'dispatch_import', 'log_sha256' => hash('sha256', $purpose.' original')];
    }
    $pdfs = [];
    foreach ([null, $id] as $index => $studentId) {
        $path = "teaching/work_evaluations/{$this->school->id}/{$work->id}/{$index}.pdf";
        Storage::disk('local')->put($path, "%PDF-1.4\nOriginal {$index}");
        $pdfs[] = ['student_id' => $studentId, 'file_path' => $path, 'storage_disk' => 'local', 'name' => "{$index}.pdf", 'origin' => 'evaluation_import'];
    }
    $provisionPath = "teaching/work_dispatches/{$this->school->id}/{$work->id}/provision.json";
    Storage::disk('local')->put($provisionPath, 'provision original');
    $logs[] = ['file_path' => $provisionPath, 'storage_disk' => 'local', 'sha256' => hash('sha256', 'provision original'), 'purpose' => 'provision', 'origin' => 'provision_import'];
    $provision = ['student_id' => $id, 'participant_id' => 'stable-1', 'exercise_id' => 'exercise-1', 'log_sha256' => hash('sha256', 'provision original'), 'origin' => 'provision_import'];
    $taskPath = "teaching/work_tasks/{$this->school->id}/{$work->id}/original.pdf";
    $submissionPath = "teaching/work_submissions/{$this->school->id}/{$work->id}/abgabe";
    Storage::disk($submissionDisk)->put($submissionPath, 'Eingereichte Lösung');
    Storage::disk('local')->put($taskPath, '%PDF-1.4 task original');
    $work->update(['status' => ['evaluation_pdfs' => $pdfs,
        'submission_method' => ['channel' => 'portal', 'email' => null],
        'portal_submissions' => [['id' => 'receipt', 'student_id' => $id, 'file_path' => $submissionPath, 'storage_disk' => $submissionDisk, 'name' => 'Lösung.txt', 'size' => strlen('Eingereichte Lösung'), 'sha256' => hash('sha256', 'Eingereichte Lösung')]],
        'student_task_files' => [['id' => 'task-1', 'file_path' => $taskPath, 'storage_disk' => 'local', 'name' => 'Aufgabe.pdf']],
        'student_distribution' => ['student_ids' => [$id], 'file_ids' => ['task-1'], 'published_at' => '2026-09-10T10:00:00Z', 'instructions' => 'Aufgabe'],
        'provision_events' => [$provision + ['method' => 'download_release', 'available_at' => '2026-09-10T10:00:00Z']], 'provision_imports' => [$provision],
        'dispatch_logs' => $logs, 'dispatch_notifications' => $notices,
        'dispatch_attempts' => [['student_id' => $id, 'purpose' => 'tasks', 'mode' => 'test', 'log_sha256' => $logs[0]['sha256'], 'origin' => 'dispatch_import']]]]);
    $entry = TeachingCourseStudentEntry::query()->create(['teaching_course_id' => $this->course->id, 'user_id' => $id, 'teaching_course_work_id' => $work->id, 'date' => '2026-09-10', 'type' => 'M', 'grade' => '2']);
    $group = UserGroup::query()->create(['school_id' => $this->school->id, 'type' => 'own', 'name' => 'Kurs', 'created_by_user_id' => $this->owner->id, 'teaching_course_id' => $this->course->id, 'teaching_course_group_type' => 'students']);
    $member = UserGroupMember::query()->create(['user_group_id' => $group->id, 'school_id' => $this->school->id, 'member_provider' => 'user', 'member_ref' => 'user:'.$id, 'linked_user_id' => $id, 'added_by_user_id' => $this->owner->id, 'meta' => ['user_id' => $id]]);
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    Storage::disk('local')->delete([...array_column($pdfs, 'file_path'), ...array_column($logs, 'file_path')]);
    Storage::disk($submissionDisk)->delete($submissionPath);
    config(['filesystems.teaching_work_submissions' => $targetDisk]);
    DB::table('users')->where('id', $id)->delete();

    confirmPersonalTeachingBackupRestore($this, $this->owner, $backup->id);
    $this->postJson('/api/admin/teaching/personal-backups/'.$backup->id.'/restore', ['confirm_restore' => true])->assertUnprocessable();
    $this->postJson(recoveryRequestUrl($backup))->assertSuccessful();
    $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/teaching/personal-backup-recovery')
        ->assertSuccessful()->assertJsonPath('data.0.missing.users.0.first_name', 'Anna')->assertJsonMissingPath('data.0.payload');
    $selection = ['student_mappings' => [$id => $this->target->id], 'confirm_identity' => true];
    $this->withHeader('Origin', config('app.url'))->actingAs($this->admin, 'web');
    $this->postJson(recoveryResolveUrl($backup), $selection)->assertStatus(428);
    confirmSensitiveAdminAction($this, $this->admin, ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_MAPPING, $backup->id, $selection);
    $before = DB::table('users')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    $this->postJson(recoveryResolveUrl($backup), $selection)->assertSuccessful();
    $this->postJson(recoveryResolveUrl($backup), $selection)->assertStatus(428);
    expect(DB::table('users')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all())->toBe($before);
    $audit = AdminUserChangeAudit::query()->where('event', 'personal_backup_mappings_changed')->sole();
    expect($audit->actor_id)->toBe($this->admin->id)->and($audit->target_id)->toBe($this->owner->id)
        ->and($audit->before['student_mappings'])->toBe([])->and($audit->after['student_mappings'])->toBe([$id => $this->target->id]);
    confirmPersonalTeachingBackupRestore($this, $this->owner, $backup->id);
    $before = DB::table('users')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    $this->postJson('/api/admin/teaching/personal-backups/'.$backup->id.'/restore', ['confirm_restore' => true])->assertSuccessful();

    expect($this->membership->fresh()->user_id)->toBe($this->target->id)
        ->and($this->membership->fresh()->sem_1_grade)->toBe('2')
        ->and($entry->fresh()->user_id)->toBe($this->target->id)
        ->and($date->fresh()->attendance)->toHaveKey('s_'.$this->target->id)
        ->and($date->fresh()->status)->toContain('att:'.$this->target->id.':1')
        ->and($work->fresh()->groups[0]['student_ids'])->toBe([$this->target->id])
        ->and($work->fresh()->groups[0]['grades'][0]['student_id'])->toBe($this->target->id)
        ->and($work->fresh()->status['evaluation_pdfs'][0]['student_id'])->toBeNull()
        ->and($work->fresh()->status['evaluation_pdfs'][1]['student_id'])->toBe($this->target->id)
        ->and($work->fresh()->status['evaluation_pdfs'][0]['file_path'])->toStartWith('teaching/personal_restores/')
        ->and($work->fresh()->status['evaluation_pdfs'][1]['file_path'])->toStartWith('teaching/personal_restores/')
        ->and(Storage::disk('local')->get($work->fresh()->status['evaluation_pdfs'][0]['file_path']))->toBe("%PDF-1.4\nOriginal 0")
        ->and(Storage::disk('local')->get($work->fresh()->status['evaluation_pdfs'][1]['file_path']))->toBe("%PDF-1.4\nOriginal 1")
        ->and($work->fresh()->status['student_distribution']['student_ids'])->toBe([$this->target->id])
        ->and($work->fresh()->status['submission_method']['channel'])->toBe('portal')
        ->and($work->fresh()->status['portal_submissions'][0]['student_id'])->toBe($this->target->id)
        ->and($work->fresh()->status['portal_submissions'][0]['storage_disk'])->toBe($targetDisk)
        ->and(Storage::disk($targetDisk)->get($work->fresh()->status['portal_submissions'][0]['file_path']))->toBe('Eingereichte Lösung')
        ->and(Storage::disk('local')->get($work->fresh()->status['student_task_files'][0]['file_path']))->toBe('%PDF-1.4 task original')
        ->and(array_column($work->fresh()->status['dispatch_notifications'], 'student_id'))->toBe([$this->target->id, $this->target->id])
        ->and(array_column($work->fresh()->status['dispatch_notifications'], 'purpose'))->toBe(['tasks', 'results'])
        ->and($work->fresh()->status['dispatch_attempts'][0]['student_id'])->toBe($this->target->id)
        ->and($work->fresh()->status['provision_events'][0]['student_id'])->toBe($this->target->id)
        ->and($work->fresh()->status['provision_imports'][0]['student_id'])->toBe($this->target->id)
        ->and($work->fresh()->status['provision_events'][0]['participant_id'])->toBe('stable-1')
        ->and(Storage::disk('local')->get($work->fresh()->status['dispatch_logs'][2]['file_path']))->toBe('provision original')
        ->and(Storage::disk('local')->get($work->fresh()->status['dispatch_logs'][0]['file_path']))->toBe('tasks original')
        ->and(Storage::disk('local')->get($work->fresh()->status['dispatch_logs'][1]['file_path']))->toBe('results original')
        ->and($member->fresh()->member_ref)->toBe('user:'.$this->target->id)
        ->and($member->fresh()->meta['user_id'])->toBe($this->target->id)
        ->and($backup->fresh()->recovery_requested_at)->toBeNull()
        ->and(DB::table('users')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all())->toBe($before);
    Mail::assertNothingSent();
})->with([
    ['local', 'local'],
    ['local', TeachingWorkSubmissions::OVH_DISK],
    [TeachingWorkSubmissions::OVH_DISK, 'local'],
    [TeachingWorkSubmissions::OVH_DISK, TeachingWorkSubmissions::OVH_DISK],
]);

test('teachers and teaching admins cannot inspect or approve recovery mappings', function (string $role) {
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    DB::table('users')->where('id', $this->student->id)->delete();
    $this->postJson(recoveryRequestUrl($backup))->assertSuccessful();
    $this->owner->syncRoles([$role]);
    $this->getJson('/api/admin/teaching/personal-backup-recovery')->assertForbidden();
    $this->postJson(recoveryResolveUrl($backup), ['student_mappings' => [$this->student->id => $this->target->id], 'confirm_identity' => true])->assertForbidden();
    expect($backup->fresh()->student_mappings)->toBeNull();
})->with(['teacher', 'teaching_admin']);

test('recovery approvals reject existing sources unknown identities unsafe targets and student merges', function (string $scenario) {
    if ($scenario === 'merge') {
        TeachingCourseStudent::query()->create(['teaching_course_id' => $this->course->id, 'user_id' => $this->target->id]);
    }
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    if ($scenario !== 'existing') {
        DB::table('users')->where('id', $this->student->id)->delete();
    }
    $backup->forceFill(['recovery_requested_at' => now()])->save();
    if ($scenario === 'teacher') {
        $this->target->assignRole('teacher');
    }
    if ($scenario === 'inactive') {
        $this->target->forceFill(['is_active' => false])->save();
    }
    if ($scenario === 'foreign') {
        $this->target->update(['school_id' => School::factory()->create()->id]);
    }
    $oldId = $scenario === 'unknown' ? 999999 : $this->student->id;
    $this->actingAs($this->admin, 'sanctum')->postJson(recoveryResolveUrl($backup), ['student_mappings' => [$oldId => $this->target->id], 'confirm_identity' => true])->assertUnprocessable();
    expect($backup->fresh()->student_mappings)->toBeNull();
})->with(['existing', 'unknown', 'teacher', 'inactive', 'foreign', 'merge']);

test('other school admins and other teachers cannot access a recovery request', function () {
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    DB::table('users')->where('id', $this->student->id)->delete();
    $peer = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id]);
    $peer->assignRole('teacher');
    $this->actingAs($peer, 'sanctum')->postJson(recoveryRequestUrl($backup))->assertNotFound();
    $foreignSchool = School::factory()->create();
    enableSchoolToolModuleForTests($foreignSchool, 'teaching');
    grantSchoolToolLicenceForTests($foreignSchool, 'Lehrertool');
    $this->admin->update(['school_id' => $foreignSchool->id]);
    $this->actingAs($this->admin, 'sanctum')->getJson('/api/admin/teaching/personal-backup-recovery')->assertSuccessful()->assertJsonCount(0, 'data');
    $this->postJson(recoveryResolveUrl($backup), ['student_mappings' => [$this->student->id => $this->target->id], 'confirm_identity' => true])->assertForbidden();
});

test('deleted import identity can be mapped only to same schoolyear and restored', function () {
    $source = Import116::factory()->create([
        'school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'id' => 13000, 'user_id' => $this->target->id,
    ]);
    $membership = TeachingCourseStudent::query()->create(['teaching_course_id' => $this->course->id, 'import116_id' => $source->id]);
    $date = TeachingCourseDate::query()->create([
        'teaching_course_id' => $this->course->id, 'date' => '2026-09-10', 'hours' => [1],
        'attendance' => ['s_'.$source->id => false], 'status' => ['att:'.$source->id.':0', 'att_checked:1'],
    ]);
    $work = TeachingCourseWork::query()->create([
        'teaching_course_id' => $this->course->id, 'title' => 'Ältere Arbeitsgruppe', 'type' => 'M',
        'groups' => [['student_ids' => [$source->id]]],
    ]);
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    DB::table('import116')->where('id', $source->id)->delete();
    $target = Import116::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => Schoolyear::factory()->create(['school_id' => $this->school->id])->id]);
    $this->postJson(recoveryRequestUrl($backup))->assertSuccessful();
    $this->actingAs($this->admin, 'sanctum')->postJson(recoveryResolveUrl($backup), ['import_mappings' => [$source->id => $target->id], 'confirm_identity' => true])->assertUnprocessable();
    $target->update(['schoolyear_id' => $this->year->id]);
    $selection = ['import_mappings' => [$source->id => $target->id], 'confirm_identity' => true];
    confirmSensitiveAdminAction($this, $this->admin, ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_MAPPING, $backup->id, $selection);
    $this->postJson(recoveryResolveUrl($backup), $selection)->assertSuccessful();
    confirmPersonalTeachingBackupRestore($this, $this->owner, $backup->id);
    $this->postJson('/api/admin/teaching/personal-backups/'.$backup->id.'/restore', ['confirm_restore' => true])->assertSuccessful();
    expect($membership->fresh()->import116_id)->toBe($target->id)
        ->and($date->fresh()->attendance)->toBe(['s_'.$target->id => false])
        ->and($date->fresh()->status)->toBe(['att:'.$target->id.':0', 'att_checked:1'])
        ->and($work->fresh()->groups[0]['student_ids'])->toBe([$this->target->id]);
});

test('mapping approval requires explicit identity confirmation and rechecks target before restore', function () {
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    DB::table('users')->where('id', $this->student->id)->delete();
    $this->postJson(recoveryRequestUrl($backup))->assertSuccessful();
    $this->actingAs($this->admin, 'sanctum')->postJson(recoveryResolveUrl($backup), ['student_mappings' => [$this->student->id => $this->target->id]])->assertUnprocessable();
    $selection = ['student_mappings' => [$this->student->id => $this->target->id], 'confirm_identity' => true];
    confirmSensitiveAdminAction($this, $this->admin, ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_MAPPING, $backup->id, $selection);
    $this->postJson(recoveryResolveUrl($backup), $selection)->assertSuccessful();
    $this->target->assignRole('teacher');
    confirmPersonalTeachingBackupRestore($this, $this->owner, $backup->id);
    $this->getJson("/api/admin/teaching/personal-backups/{$backup->id}/restore-review")->assertOk()
        ->assertJsonPath('data.mapping_error', 'Das Ziel muss ein aktives Schülerkonto derselben Schule oder ein Schülerimport desselben Schuljahres sein.');
    $this->postJson('/api/admin/teaching/personal-backups/'.$backup->id.'/restore', ['confirm_restore' => true])->assertUnprocessable();
    expect($this->membership->fresh()->user_id)->toBe($this->student->id);
});

test('owner restore and administrator approval are bound to the reviewed mappings', function () {
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    $replacement = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id, 'is_active' => true]);
    $replacement->assignRole('student');
    DB::table('users')->where('id', $this->student->id)->delete();
    $this->postJson(recoveryRequestUrl($backup))->assertSuccessful();
    $reviewUrl = "/api/admin/teaching/personal-backups/{$backup->id}/restore-review";
    $restoreUrl = "/api/admin/teaching/personal-backups/{$backup->id}/restore";
    $oldDigest = $this->getJson($reviewUrl)->assertOk()->assertJsonCount(0, 'data.mappings')
        ->assertJsonPath('data.unresolved.users', 1)->assertJsonPath('data.unresolved.imports', 0)
        ->assertJsonPath('data.mapping_error', null)->json('data.mapping_digest');
    confirmPersonalTeachingBackupRestore($this, $this->owner, $backup->id);

    $approved = ['student_mappings' => [$this->student->id => $this->target->id], 'confirm_identity' => true];
    $changed = ['student_mappings' => [$this->student->id => $replacement->id], 'confirm_identity' => true];
    confirmSensitiveAdminAction($this, $this->admin, ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_MAPPING, $backup->id, $approved);
    $this->postJson(recoveryResolveUrl($backup), $changed)->assertStatus(428);
    expect($backup->fresh()->student_mappings)->toBeNull();
    $this->postJson(recoveryResolveUrl($backup), $approved)->assertOk();
    $this->getJson($reviewUrl)->assertNotFound();

    $this->actingAs($this->owner, 'sanctum')->actingAs($this->owner, 'web');
    $this->postJson($restoreUrl, ['confirm_restore' => true])->assertStatus(428);
    $this->postJson('/api/admin/users/confirm-security', [
        'purpose' => ProfileSecurityConfirmation::PERSONAL_TEACHING_BACKUP_RESTORE,
        'target_id' => $backup->id,
        'password' => 'password',
        'context' => ['mapping_digest' => $oldDigest],
    ])->assertConflict();
    $this->getJson($reviewUrl)->assertOk()->assertJsonPath('data.mappings.0.target_id', $this->target->id)
        ->assertJsonPath('data.unresolved.users', 0)->assertJsonPath('data.mapping_error', null);
    confirmPersonalTeachingBackupRestore($this, $this->owner, $backup->id);
    $this->postJson($restoreUrl, ['confirm_restore' => true])->assertOk();
    expect($this->membership->fresh()->user_id)->toBe($this->target->id);
});

test('two deleted students cannot be merged into one replacement account', function () {
    $second = User::factory()->create(['school_id' => $this->school->id, 'schoolyear_id' => $this->year->id]);
    $second->assignRole('student');
    TeachingCourseStudent::query()->create(['teaching_course_id' => $this->course->id, 'user_id' => $second->id]);
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    DB::table('users')->whereIn('id', [$this->student->id, $second->id])->delete();
    $this->postJson(recoveryRequestUrl($backup))->assertSuccessful();
    $this->actingAs($this->admin, 'sanctum')->postJson(recoveryResolveUrl($backup), [
        'student_mappings' => [$this->student->id => $this->target->id, $second->id => $this->target->id],
        'confirm_identity' => true,
    ])->assertUnprocessable();
    expect($backup->fresh()->student_mappings)->toBeNull();
});

test('personal preview and restore stop on an ambiguous attendance reference', function () {
    $id = $this->student->id;
    Import116::factory()->create(['id' => $id, 'school_id' => $this->school->id, 'schoolyear_id' => $this->year->id]);
    TeachingCourseStudent::query()->create(['teaching_course_id' => $this->course->id, 'import116_id' => $id]);
    $date = TeachingCourseDate::query()->create([
        'teaching_course_id' => $this->course->id, 'date' => '2026-09-10', 'hours' => [1], 'status' => ['att:'.$id.':1'],
    ]);
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    $url = "/api/admin/teaching/personal-backups/{$backup->id}";
    $this->getJson($url.'/restore-review')->assertOk()->assertJsonPath('data.unresolved.users', 0)
        ->assertJsonPath('data.unresolved.imports', 0)
        ->assertJsonPath('data.reference_error', "Anwesenheit im Kurs {$this->course->id}: Eine gespeicherte Schülerzuordnung fehlt oder ist mehrdeutig.");
    confirmPersonalTeachingBackupRestore($this, $this->owner, $backup->id);
    $this->postJson($url.'/restore', ['confirm_restore' => true])->assertUnprocessable()->assertJsonValidationErrors('backup');
    expect($date->fresh()->status)->toBe(['att:'.$id.':1']);
});

test('missing historical notification actor does not block student restoration or recreate an administrator', function () {
    $entry = TeachingCourseStudentEntry::query()->create(['teaching_course_id' => $this->course->id, 'user_id' => $this->student->id, 'date' => '2026-09-10', 'type' => 'M', 'grade' => '2']);
    $notification = TeachingCourseStudentEntryNotification::query()->create([
        'teaching_course_student_entry_id' => $entry->id, 'recipient_type' => 'student',
        'recipient_label' => 'Schüler', 'email' => $this->student->email,
        'confirmed_at' => now(), 'confirmed_by_user_id' => $this->admin->id, 'confirmed_by_label' => 'Historische Administration',
    ]);
    $backup = app(PersonalTeachingBackupService::class)->create($this->owner);
    DB::table('users')->where('id', $this->admin->id)->delete();
    confirmPersonalTeachingBackupRestore($this, $this->owner, $backup->id);
    $this->postJson('/api/admin/teaching/personal-backups/'.$backup->id.'/restore', ['confirm_restore' => true])->assertSuccessful();
    expect($notification->fresh()->confirmed_by_user_id)->toBeNull()
        ->and($notification->fresh()->confirmed_by_label)->toBe('Historische Administration')
        ->and(User::query()->whereKey($this->admin->id)->exists())->toBeFalse();
});
