<?php

use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseDate;
use App\Models\TeachingExplanationGuestLink;
use App\Models\User;
use App\Services\Teaching\TeachingExplanationCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

require_once dirname(__DIR__).'/Support/MultipleChoiceTestDatabase.php';
requireMultipleChoiceTestDatabase();
uses(RefreshDatabase::class);

function explanationAccessAs(TestCase $test, ?User $user): TestCase
{
    app('auth')->forgetGuards();
    auth()->shouldUse('web');

    return $user ? $test->actingAs($user, 'web') : $test;
}

beforeEach(function (): void {
    foreach (['teacher', 'student'] as $role) {
        Role::findOrCreate($role, 'web');
    }

    $account = function (string $role, School $school, Schoolyear $year): User {
        $user = User::factory()->create(['school_id' => $school->id, 'schoolyear_id' => $year->id, 'is_active' => true]);
        $user->assignRole($role);

        return $user;
    };
    foreach (['school', 'otherSchool'] as $name) {
        $this->{$name} = School::factory()->create();
        $year = Schoolyear::factory()->create(['school_id' => $this->{$name}->id]);
        SchoolTool::factory()->create(['school_id' => $this->{$name}->id, 'active_schoolyear_id' => $year->id, 'teaching_visible_admin' => true, 'teaching_visible_user' => true]);
        grantSchoolToolLicenceForTests($this->{$name}, 'Lehrertool');
        if ($name === 'school') {
            $this->teacher = $account('teacher', $this->school, $year);
            $this->student = $account('student', $this->school, $year);
            $this->outsideCourse = $account('student', $this->school, $year);
        } else {
            $this->otherTeacher = $account('teacher', $this->otherSchool, $year);
        }
    }
    $this->course = TeachingCourse::factory()->create([
        'school_id' => $this->teacher->school_id, 'schoolyear_id' => $this->teacher->schoolyear_id,
        'user_id' => $this->teacher->id, 'students' => [$this->student->id],
    ]);
    $this->otherCourse = TeachingCourse::factory()->create([
        'school_id' => $this->otherTeacher->school_id, 'schoolyear_id' => $this->otherTeacher->schoolyear_id,
        'user_id' => $this->otherTeacher->id,
    ]);
    $this->date = TeachingCourseDate::create(['teaching_course_id' => $this->course->id, 'date' => now(), 'hours' => [1]]);
    $this->otherDate = TeachingCourseDate::create(['teaching_course_id' => $this->otherCourse->id, 'date' => now(), 'hours' => [2]]);
    $this->base = '/api/admin/teaching-explanation-access';
    $this->links = $this->base.'/guest-links';
});

test('a guest link grants exactly a single, multiple or whole category selection', function (string $selection): void {
    $this->freezeTime();
    $catalog = TeachingExplanationCatalog::all();
    $keys = match ($selection) {
        'single' => ['decimal-to-binary'],
        'raspberry-pi' => ['raspberry-pi'],
        'multiple' => ['database-workshop', 'decimal-to-binary', 'book-queries'],
        'category' => array_keys(array_filter($catalog, fn (array $item): bool => $item['category'] === 'Zahlensysteme')),
        'all' => array_keys($catalog),
    };
    Mail::fake();
    explanationAccessAs($this, $this->teacher);
    $created = $this->postJson($this->links, ['keys' => $keys, 'valid_hours' => 24])->assertCreated();
    $url = $created->json('url');
    $token = parse_url($url, PHP_URL_FRAGMENT);
    expect(parse_url($url, PHP_URL_PATH))->toBe('/explanations/guest')
        ->and(TeachingExplanationGuestLink::query()->sole()->token_digest)->toBe(hash('sha256', $token));
    $this->getJson($this->links)->assertOk()->assertJsonPath('links.0.keys', $keys)->assertJsonMissingPath('links.0.url')
        ->assertDontSee($token);
    explanationAccessAs($this, null);
    $this->get('/explanations/guest')->assertOk()->assertViewIs('teaching-explanation-guest')
        ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')->assertDontSee($token);
    $this->getJson('/api/explanation-guest', ['Authorization' => 'Bearer '.$token])->assertOk()
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertExactJson(['explanations' => array_map(TeachingExplanationCatalog::find(...), $keys), 'expires_in' => 86400]);
    $this->getJson($this->links)->assertUnauthorized();
    Mail::assertNothingSent();
})->with(['single', 'raspberry-pi', 'multiple', 'category', 'all']);

test('guest links reject invalid, expired and revoked access and unauthorized management', function (): void {
    $this->freezeTime();
    explanationAccessAs($this, $this->teacher);
    $this->postJson($this->links, ['keys' => ['missing'], 'valid_hours' => 0])->assertUnprocessable();
    $this->postJson($this->links, ['keys' => ['book-queries'], 'valid_hours' => 721])->assertUnprocessable();
    $created = $this->postJson($this->links, ['keys' => ['book-queries'], 'valid_hours' => 1])->assertCreated();
    $headers = ['Authorization' => 'Bearer '.parse_url($created->json('url'), PHP_URL_FRAGMENT)];
    explanationAccessAs($this, $this->otherTeacher)->getJson($this->links)->assertOk()->assertExactJson(['links' => []]);
    $this->deleteJson($this->links.'/'.$created->json('id'))->assertNotFound();
    explanationAccessAs($this, $this->student)->postJson($this->links, ['keys' => ['book-queries'], 'valid_hours' => 1])->assertForbidden();
    explanationAccessAs($this, null);
    $this->getJson('/api/explanation-guest')->assertNotFound();
    $this->getJson('/api/explanation-guest', ['Authorization' => 'Bearer '.str_repeat('x', 48)])->assertNotFound();
    $this->getJson('/api/explanation-guest', $headers)->assertOk();
    $this->travel(1)->hours();
    $this->getJson('/api/explanation-guest', $headers)->assertNotFound();
    $this->travelBack();
    explanationAccessAs($this, $this->teacher)->deleteJson($this->links.'/'.$created->json('id'))->assertOk();
    explanationAccessAs($this, null);
    $this->getJson('/api/explanation-guest', $headers)->assertNotFound();
});

test('assigning explanations uses course materials and retains existing attachments and class access', function (): void {
    $existing = $this->date->materials()->create(['title' => 'Existing'])->attachments()->create([
        'name' => 'Existing.pdf', 'file_path' => 'teaching/existing.pdf', 'student_visible' => false,
    ]);
    explanationAccessAs($this, $this->teacher);
    $this->getJson($this->base)->assertOk()->assertJsonCount(1, 'courses')
        ->assertJsonCount(count(TeachingExplanationCatalog::all()), 'catalog')
        ->assertJsonFragment(['key' => 'raspberry-pi', 'title' => 'Raspberry Pi', 'category' => 'Raspberry Pi']);
    $courseUrl = $this->base.'/courses/'.$this->course->id;
    $this->getJson($courseUrl.'/dates')->assertOk()->assertJsonPath('dates.0.id', $this->date->id);
    $this->getJson($this->base.'/courses/'.$this->otherCourse->id.'/dates')->assertNotFound();
    $keys = ['decimal-to-binary', 'database-workshop', 'database-fundamentals', 'raspberry-pi'];
    $this->postJson($courseUrl.'/assignments', ['date_id' => $this->otherDate->id, 'keys' => $keys])->assertNotFound();
    $this->postJson($this->base.'/courses/'.$this->otherCourse->id.'/assignments', ['date_id' => $this->otherDate->id, 'keys' => $keys])->assertNotFound();
    foreach ([1, 2] as $attempt) {
        $this->postJson($courseUrl.'/assignments', ['date_id' => $this->date->id, 'keys' => $keys])->assertOk();
    }
    $material = $this->date->materials()->where('title', 'Interaktive Erklärungen')->sole();
    expect($material->attachments()->pluck('explanation_key')->all())->toEqualCanonicalizing($keys)
        ->and($existing->fresh()->student_visible)->toBeFalse();
    $workshop = $material->attachments()->where('explanation_key', 'database-workshop')->sole();
    $url = route('student-material-explanations.show', $workshop, false);
    explanationAccessAs($this, $this->outsideCourse)->getJson($url)->assertForbidden();
    explanationAccessAs($this, $this->student)->getJson($url)->assertOk()
        ->assertJsonPath('explanation', 'database-workshop')->assertJsonPath('workspace_account', (string) $this->student->id);
    $raspberryPi = $material->attachments()->where('explanation_key', 'raspberry-pi')->sole();
    $this->getJson(route('student-material-explanations.show', $raspberryPi, false))->assertOk()
        ->assertJsonPath('explanation', 'raspberry-pi')->assertJsonMissingPath('workspace_account');
    $this->getJson('/api/homepage/student/courses/'.$this->course->id)->assertOk()->assertJsonFragment(['preview_url' => $url]);
    explanationAccessAs($this, null);
    $this->getJson($url)->assertUnauthorized();
});
