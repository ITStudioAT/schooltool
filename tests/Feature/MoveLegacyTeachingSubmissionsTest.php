<?php

use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseStudentEntry;
use App\Models\TeachingCourseWork;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

require_once dirname(__DIR__).'/Support/MultipleChoiceTestDatabase.php';
requireMultipleChoiceTestDatabase();

uses(RefreshDatabase::class);

test('switches originals after byte verification, keeps sources until download checks and resumes safely', function (): void {
    $local = Storage::fake('local');
    $ovh = Storage::fake('ovh_submissions');
    config(['filesystems.teaching_work_submissions' => 'local']);
    $school = School::factory()->create();
    $year = Schoolyear::factory()->create(['school_id' => $school->id]);
    SchoolTool::factory()->create(['school_id' => $school->id, 'active_schoolyear_id' => $year->id,
        'teaching_visible_user' => true, 'teaching_visible_admin' => true]);
    grantSchoolToolLicenceForTests($school, 'Lehrertool');
    Role::firstOrCreate(['name' => 'teacher', 'guard_name' => 'web']);
    $scope = ['school_id' => $school->id, 'schoolyear_id' => $year->id];
    $teacher = User::factory()->create($scope)->assignRole('teacher');
    $student = User::factory()->create($scope);
    $course = TeachingCourse::factory()->create($scope + ['user_id' => $teacher->id]);
    $member = $course->teachingCourseStudents()->create(['user_id' => $student->id]);
    $work = TeachingCourseWork::factory()->create(['teaching_course_id' => $course->id]);
    $entry = TeachingCourseStudentEntry::query()->create(['teaching_course_id' => $course->id, 'user_id' => $student->id, 'type' => 'FW', 'date' => now()]);
    $receipt = (string) Str::uuid();
    $source = "teaching/work_submissions/{$school->id}/{$work->id}/{$receipt}";
    $pdfSource = "teaching/sokrates/{$course->id}/{$entry->id}/".Str::uuid().'.pdf';
    $pdf = "%PDF-1.4\n% synthetic \x00\xff\n%%EOF\n";
    $original = 'Originalabgabe';
    $ovh->put($source, $original);
    $ovh->put(dirname($source).'/unrelated', 'etc');
    $local->put($pdfSource, $pdf);
    $entry->forceFill(['sokrates_pdf_path' => $pdfSource])->save();
    $record = ['id' => $receipt, 'student_id' => $student->id, 'file_path' => $source, 'storage_disk' => 'ovh_submissions',
        'name' => 'Abgabe.txt', 'sha256' => hash('sha256', $original), 'size' => strlen($original)];
    $work->update(['status' => ['portal_submissions' => [$record], 'unrelated' => true]]);
    $command = 'teaching:move-student-files';
    $options = ['school' => $school->id];

    $this->artisan($command, $options)->expectsOutput('Ready in dry run: 2. Blocked: 0.')->assertSuccessful();
    expect($work->fresh()->status['portal_submissions'][0])->toEqual($record);
    $this->assertDatabaseCount('teaching_student_file_moves', 0);
    $ovh->put($source, str_repeat('x', strlen($original)));
    $this->artisan($command, $options + ['--apply' => true])->expectsOutput('Switched: 1. Blocked: 1.')->assertFailed();
    expect($work->fresh()->status['portal_submissions'][0])->toEqual($record);
    $ovh->put($source, $original);
    $this->artisan($command, $options + ['--apply' => true])->expectsOutput('Switched: 1. Blocked: 0.')->assertSuccessful();
    $this->artisan($command, $options + ['--apply' => true])->expectsOutput('Switched: 0. Blocked: 0.')->assertSuccessful();
    expect($work->fresh()->status['unrelated'])->toBeTrue();

    $this->actingAs($teacher, 'sanctum');
    $files = $this->getJson(route('teaching.course-student-files.index', ['course' => $course, 'courseStudent' => $member]))
        ->assertOk()->assertJsonCount(1, 'submissions')->assertJsonCount(1, 'notices')->json();
    expect($this->get($files['submissions'][0]['url'])->assertDownload('Abgabe.txt')->streamedContent())->toBe($original)
        ->and($this->get($files['notices'][0]['url'])->assertDownload('Sokrates-Fruehwarnung.pdf')->streamedContent())->toBe($pdf);
    $ovh->assertExists($source);
    $local->assertExists($pdfSource);

    $moves = DB::table('teaching_student_file_moves')->get()->keyBy('kind');
    $local->put($moves['submission']->target_path, str_repeat('x', strlen($original)));
    $this->artisan($command, $options + ['--remove-source' => [$moves['submission']->id]])->assertFailed();
    $ovh->assertExists($source);
    $local->put($moves['submission']->target_path, $original);
    $ids = $moves->pluck('id')->all();
    $this->artisan($command, $options + ['--remove-source' => $ids])->assertSuccessful();
    $this->artisan($command, $options + ['--remove-source' => $ids])->assertSuccessful();
    $ovh->assertMissing($source);
    $ovh->assertExists(dirname($source).'/unrelated');
    $local->assertMissing($pdfSource);
    expect($this->get($files['submissions'][0]['url'])->streamedContent())->toBe($original)
        ->and($this->get($files['notices'][0]['url'])->streamedContent())->toBe($pdf);
});
