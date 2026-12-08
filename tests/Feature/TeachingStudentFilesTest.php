<?php

use App\Models\Import116;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\TeachingCourse;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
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
