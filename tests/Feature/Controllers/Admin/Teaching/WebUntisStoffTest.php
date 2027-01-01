<?php

use App\Http\Middleware\EnforceImpersonationSession;
use App\Jobs\TransferWebUntisStoff;
use App\Models\School;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseDate;
use App\Models\TeachingSchoolHour;
use App\Models\User;
use App\Services\WebUntisStoffDispatch;
use App\Services\WebUntisStoffService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Lab404\Impersonate\Services\ImpersonateManager;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

function arrangeWebUntisStoffRequest(TestCase $test, int $courseOwner = 4, bool $impersonating = false): string
{
    app()->instance('env', 'local');
    $account = Mockery::mock(User::class)->makePartial();
    $account->forceFill(['id' => 4, 'school_id' => 8, 'schoolyear_id' => 9, 'email' => 'example@example.test']);
    $account->shouldReceive('hasAdminShellAccess')->andReturnTrue();
    $account->shouldReceive('hasAnyRole')->andReturnTrue();
    $account->shouldReceive('hasRole')->with('teacher')->andReturnTrue();
    $test->actingAs($account, 'web')
        ->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->withSession(['_token' => 'synthetic-request-token'])
        ->withHeader('X-CSRF-TOKEN', 'synthetic-request-token');
    $impersonation = Mockery::mock(ImpersonateManager::class);
    $impersonation->shouldReceive('isImpersonating')->andReturn($impersonating);
    app()->instance(ImpersonateManager::class, $impersonation);

    $course = (new TeachingCourse)->forceFill([
        'id' => 605, 'user_id' => $courseOwner, 'school_id' => 8, 'schoolyear_id' => 9,
        'title' => 'FACH - 1X', 'classes' => ['1X'],
    ]);
    $course->setRelation('school', new School(['short_name' => 'CDGym']));
    $date = (new TeachingCourseDate)->forceFill([
        'id' => 321, 'date' => '2027-01-12', 'hours' => [3, 5, 6], 'status' => ['cancelled_hour:3'],
        'content' => '<p>Beispiel &amp; Text<br>Fortsetzung</p><p>Absatz</p>',
    ]);
    $date->setRelation('teachingCourse', $course);
    Route::bind('courseDate', static fn () => $date);

    return 'http://localhost:8000/admin/teaching/course-dates/321/webuntis-stoff';
}

it('sends two active periods from the saved date of any owned course', function () {
    $url = arrangeWebUntisStoffRequest($this);
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    Schema::create('teaching_school_hours', function (Blueprint $table): void {
        $table->id();
        $table->unsignedInteger('school_id');
        $table->unsignedInteger('schoolyear_id');
        $table->unsignedInteger('hour');
        $table->string('from');
        $table->string('until');
    });
    TeachingSchoolHour::insert([
        ['school_id' => 8, 'schoolyear_id' => 9, 'hour' => 5, 'from' => '11:35:00', 'until' => '12:25:00'],
        ['school_id' => 8, 'schoolyear_id' => 9, 'hour' => 6, 'from' => '12:30:00', 'until' => '13:20:00'],
        ['school_id' => 18, 'schoolyear_id' => 9, 'hour' => 5, 'from' => '11:40:00', 'until' => '12:30:00'],
    ]);
    $this->mock(WebUntisStoffService::class)->shouldReceive('run')->once()
        ->with(Mockery::on(fn (User $user) => (int) $user->getKey() === 4), 'https://cdgym.webuntis.com/WebUntis/?school=cdgym', [
            'title' => 'FACH - 1X', 'classes' => ['1X'], 'date' => '2027-01-12',
            'periods' => [
                ['hour' => 5, 'start' => '11:35', 'end' => '12:25'],
                ['hour' => 6, 'start' => '12:30', 'end' => '13:20'],
            ],
            'text' => "Beispiel & Text\nFortsetzung\nAbsatz",
        ])->andReturn(['ok' => true]);

    $this->postJson($url, ['savedContent' => '<p>Beispiel &amp; Text<br>Fortsetzung</p><p>Absatz</p>'])
        ->assertOk()->assertExactJson(['ok' => true]);
});

it('refuses HTTP 403 for another teacher’s course or impersonation', function (int $owner, bool $impersonating) {
    $url = arrangeWebUntisStoffRequest($this, $owner, $impersonating);
    $this->withoutMiddleware(EnforceImpersonationSession::class);
    $this->mock(WebUntisStoffService::class)->shouldNotReceive('run');

    $this->postJson($url)->assertForbidden();
})->with([[19, false], [4, true]]);

it('refuses HTTP 409 when the saved content has changed', function () {
    $url = arrangeWebUntisStoffRequest($this);
    $this->mock(WebUntisStoffService::class)->shouldNotReceive('run');

    $this->postJson($url, ['savedContent' => 'Alter Stoff'])->assertConflict();
});

it('refuses HTTP 404 when the request is forwarded', function () {
    $url = arrangeWebUntisStoffRequest($this);
    $this->mock(WebUntisStoffService::class)->shouldNotReceive('run');

    $this->withHeader('X-Forwarded-For', '127.0.0.1')->postJson($url)->assertNotFound();
});

it('queues the login check once and keeps status and inputs bound to the owning teacher', function () {
    $url = arrangeWebUntisStoffRequest($this);
    Cache::extend('array-test', fn ($app) => Cache::store('array'));
    config(['cache.stores.file' => ['driver' => 'array-test']]);
    Bus::fake();
    $dispatch = app(WebUntisStoffDispatch::class);
    $teacher = (new User)->forceFill(['id' => 4]);
    $date = (new TeachingCourseDate)->forceFill(['id' => 321]);
    $revision = hash('sha256', 'synthetic snapshot');

    $started = $dispatch->start($teacher, $date, $revision);
    expect($started['state'])->toBe('checking');
    expect($dispatch->start($teacher, $date, $revision))->toBe($started);
    Bus::assertDispatchedTimes(TransferWebUntisStoff::class, 1);
    Bus::assertDispatched(TransferWebUntisStoff::class, fn ($job) => $job->prepare && $job->userId === 4
        && $job->dateId === 321 && $job->operation === $started['id'] && $job->revision === $revision
        && $job->connection === 'redis' && $job->queue === 'webuntis-stoff');
    expect($dispatch->status(19, $date->id))->toBe(['state' => 'idle']);
    expect(fn () => $dispatch->input(19, $date->id, $started['id'], ['type' => 'key', 'key' => 'Enter']))
        ->toThrow(HttpException::class, 'Diese Anmeldung ist nicht mehr aktiv.');
    $this->getJson($url)->assertOk()->assertExactJson($started + ['loginReady' => false]);
    $this->getJson($url.'?frame=1')->assertOk()->assertExactJson($started + ['loginReady' => false, 'login' => null]);
    $this->get($url.'/login?operation='.$started['id'])->assertOk()
        ->assertSee('WebUntis-Anmeldung')->assertViewHas('operation', $started['id']);
    $this->get($url.'/login?operation=37f54376-1973-4767-bc9f-bcdc54871b20')->assertNotFound();
});
