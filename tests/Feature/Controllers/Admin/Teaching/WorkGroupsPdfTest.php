<?php

use App\Models\Import116;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseWork;
use App\Models\User;
use App\Services\TeachingCourseWorkEntrySyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Smalot\PdfParser\Parser;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $school = School::factory()->create();
    $year = Schoolyear::factory()->create(['school_id' => $school->id]);
    $this->userAttributes = ['school_id' => $school->id, 'schoolyear_id' => $year->id];
    enableSchoolToolModuleForTests($school, 'teaching');
    grantSchoolToolLicenceForTests($school, 'Lehrertool');
    Role::findOrCreate('teacher', 'web');
    $this->teacher = User::factory()->create($this->userAttributes)->assignRole('teacher');
    $this->course = TeachingCourse::factory()->forSchool($school)->forSchoolyear($year)->forTeacher($this->teacher)
        ->create(['title' => 'Informatik 3B']);
});

test('a group work PDF lists work details and saved groups with their members and unassigned students', function (): void {
    $assigned = User::factory()->create([...$this->userAttributes, 'first_name' => 'Ada', 'last_name' => 'Öster']);
    $unassigned = User::factory()->create([...$this->userAttributes, 'first_name' => 'Ben', 'last_name' => 'Zeder']);
    $linkedUser = User::factory()->create([...$this->userAttributes, 'first_name' => 'Len', 'last_name' => 'Link']);
    $import = Import116::factory()->create([...$this->userAttributes, 'id' => 10000, 'first_name' => 'Mia', 'last_name' => 'Muster']);
    $linkedImport = Import116::factory()->create([...$this->userAttributes, 'user_id' => $linkedUser->id]);
    $this->course->teachingCourseStudents()->create(['user_id' => $assigned->id]);
    $this->course->teachingCourseStudents()->create(['user_id' => $unassigned->id]);
    $this->course->teachingCourseStudents()->create(['import116_id' => $import->id]);
    $this->course->teachingCourseStudents()->create(['user_id' => $linkedUser->id, 'import116_id' => $linkedImport->id]);

    $work = TeachingCourseWork::factory()->create([
        'teaching_course_id' => $this->course->id,
        'title' => 'Tabellenkalkulation',
        'type' => 'TK',
        'description' => '<p>Wertet die Umfrage aus.</p>',
        'is_group_work' => true,
        'date_for_all_groups' => '2026-12-10',
        'finish_until_date' => '2026-12-15',
        'finish_until_time' => '17:00',
        'groups' => [
            ['name' => 'Auswertung', 'date' => '2026-12-11', 'student_ids' => [$assigned->id]],
            ['name' => '', 'student_ids' => [$import->id, $linkedImport->id]],
        ],
    ]);
    app(TeachingCourseWorkEntrySyncService::class)->syncGroupStudentIndex($work);

    $response = $this->actingAs($this->teacher, 'sanctum')->get(route('teaching.course-works.groups-pdf', $work))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertDownload('tabellenkalkulation-gruppen.pdf');
    expect($response->headers->get('Cache-Control'))->toContain('no-store', 'private');
    $pdf = $response->getContent();
    expect($pdf)->toStartWith('%PDF-');
    $text = (new Parser)->parseContent($pdf)->getText();
    expect($text)->toContain(
        'Tabellenkalkulation', 'Informatik 3B', 'TK', '10.12.2026', '15.12.2026', '17:00',
        'Auswertung', '11.12.2026', 'Öster, Ada', 'Gruppe 2', 'Link, Len', 'Muster, Mia', 'Nicht zugeordnet', 'Zeder, Ben', 'Wertet die Umfrage aus.',
    )->not->toContain($assigned->email);
    expect(substr_count($text, 'Link, Len'))->toBe(1);
});

test('only an authorized teacher can export a saved group work and empty groups are handled', function (): void {
    $work = TeachingCourseWork::factory()->create(['teaching_course_id' => $this->course->id, 'is_group_work' => true]);
    $url = route('teaching.course-works.groups-pdf', $work);
    $this->getJson($url)->assertUnauthorized();

    $otherTeacher = User::factory()->create($this->userAttributes)->assignRole('teacher');
    $this->actingAs($otherTeacher, 'sanctum')->get($url)->assertForbidden();

    $this->actingAs($this->teacher, 'sanctum');
    $pdf = $this->get($url)->assertOk()->getContent();
    expect((new Parser)->parseContent($pdf)->getText())->toContain('noch keine Gruppen definiert');

    $work->update(['is_group_work' => false]);
    $this->get($url)->assertNotFound();
});
