<?php

use App\Http\Middleware\EnforceImpersonationSession;
use App\Jobs\RunLocalAbsenceWorkflow;
use App\Models\AbsenceCorrespondence;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use App\Services\LocalAbsenceWorkflow;
use App\Services\LocalOutlookPilot;
use App\Services\WebUntisClassAdministration;
use App\Services\WebUntisOpenAbsenceImport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Lab404\Impersonate\Services\ImpersonateManager;
use Tests\TestCase;

uses(RefreshDatabase::class);

function signInForOutlookPilot(TestCase $test, bool $isAdmin = true, bool $impersonating = false): User
{
    $account = Mockery::mock(User::class)->makePartial();
    $account->forceFill(['id' => 130, 'school_id' => 40, 'email' => 'sample@example.test']);
    $account->shouldReceive('hasAdminShellAccess')->andReturnTrue();
    $account->shouldReceive('hasAnyRole')->andReturn($isAdmin);
    $test->actingAs($account, 'web')->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);

    app()->instance('env', 'local');
    $impersonation = Mockery::mock(ImpersonateManager::class);
    $impersonation->shouldReceive('isImpersonating')->andReturn($impersonating);
    app()->instance(ImpersonateManager::class, $impersonation);
    $test->withSession(['_token' => 'synthetic-request-token']);
    $test->withHeader('X-CSRF-TOKEN', 'synthetic-request-token');

    return $account;
}

it('saves up to three school mailboxes against the authenticated user', function () {
    $account = signInForOutlookPilot($this);
    $addresses = ['example@cdgym.at', 'second@cdgym.at', 'example@bildung.gv.at'];
    $outlook = $this->mock(LocalOutlookPilot::class);
    $outlook->shouldReceive('save')->once()->with($account, $addresses)->andReturn($addresses);
    $outlook->shouldReceive('accounts')->once()->with($account)->andReturn($addresses);
    $outlook->shouldReceive('archivedMail')->twice()->with($account, $addresses)->andReturn([]);

    $this->putJson('http://localhost:8000/admin/verwaltung/outlook', [
        'accounts' => ['EXAMPLE@CDGYM.AT', 'second@cdgym.at', 'example@bildung.gv.at'],
    ])->assertOk()->assertJsonPath('accounts', $addresses);
    $this->getJson('http://localhost:8000/admin/verwaltung/outlook')->assertOk()->assertJsonPath('accounts', $addresses);
});

it('rejects excess slots, duplicate mailboxes and other domains', function (array $accounts, string $field) {
    signInForOutlookPilot($this);
    $this->mock(LocalOutlookPilot::class)->shouldNotReceive('save');

    $this->putJson('http://localhost:8000/admin/verwaltung/outlook', ['accounts' => $accounts])
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    [['a@cdgym.at', 'b@cdgym.at', 'c@cdgym.at', 'd@cdgym.at'], 'accounts'],
    [['sample@cdgym.at', 'SAMPLE@cdgym.at'], 'accounts.1'],
    [['sample@cdgym.at.example.test'], 'accounts.0'],
]);

it('starts the requested mailbox operation for the authenticated user and returns an uncached response', function () {
    $account = signInForOutlookPilot($this);
    $outlook = $this->mock(LocalOutlookPilot::class);
    $outlook->shouldReceive('run')->once()->with($account, 1, 'connect')->andReturn(['status' => 'opened']);
    $outlook->shouldReceive('run')->once()->with($account, 2, 'subjects')->andReturn([
        'status' => 'ready', 'subjects' => ['Synthetic subject'],
    ]);

    $this->postJson('http://localhost:8000/admin/verwaltung/outlook/1/connect')
        ->assertOk()->assertJsonPath('status', 'opened');
    $response = $this->postJson('http://localhost:8000/admin/verwaltung/outlook/2/subjects')
        ->assertOk()->assertExactJson(['status' => 'ready', 'subjects' => ['Synthetic subject']]);

    expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
});

it('returns each saved mailbox result from a single authorized request', function () {
    $account = signInForOutlookPilot($this);
    $results = [
        ['slot' => 1, 'status' => 'ready', 'subjects' => ['Synthetic subject']],
        ['slot' => 3, 'status' => 'login_required'],
    ];
    $this->mock(LocalOutlookPilot::class)->shouldReceive('subjectsForAll')->once()->with($account)->andReturn($results);

    $response = $this->postJson('http://localhost:8000/admin/verwaltung/outlook/subjects');
    $response->assertOk()->assertExactJson(['results' => $results]);
    expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
});

it('archives complete Outlook content and advances the date only for complete postboxes', function () {
    $account = signInForOutlookPilot($this);
    $school = School::factory()->create();
    $year = Schoolyear::factory()->create(['school_id' => $school->id]);
    $user = User::factory()->create(['school_id' => $school->id, 'schoolyear_id' => $year->id]);
    $account->forceFill(['id' => $user->id, 'school_id' => $school->id, 'schoolyear_id' => $year->id]);
    $this->travelTo(now('UTC')->setDate(2027, 1, 1)->setTime(16, 0));
    $roster = Mockery::mock(Builder::class);
    $roster->shouldReceive('get')->with(['mother_email', 'father_email'])->twice()->andReturn(collect([
        (object) ['mother_email' => 'parent@example.test', 'father_email' => null],
        (object) ['mother_email' => 'future@example.test', 'father_email' => null],
    ]));
    $roster->shouldReceive('whereExists')->twice()->andReturnSelf();
    $roster->shouldReceive('get')->with(['first_name', 'last_name', 'mother_email', 'father_email'])->twice()->andReturn(collect([
        (object) ['first_name' => 'Ava', 'last_name' => 'Beispiel', 'mother_email' => ' PARENT@EXAMPLE.TEST ', 'father_email' => null],
    ]));
    $administration = $this->mock(WebUntisClassAdministration::class);
    $administration->shouldReceive('schoolyear')->with($account)->twice()->andReturn(new Schoolyear);
    $administration->shouldReceive('roster')->with($account)->twice()->andReturn($roster);

    $priorAppData = getenv('LOCALAPPDATA');
    $temp = realpath(sys_get_temp_dir()).DIRECTORY_SEPARATOR.'schooltool-outlook-test-'.bin2hex(random_bytes(8));
    mkdir($temp, 0700);
    putenv('LOCALAPPDATA='.$temp);
    $payloads = [];
    Process::preventStrayProcesses()->fake(function ($process) use (&$payloads) {
        expect($process->command[2])->toBe('parent-mail-all');
        $payloads[] = json_decode($process->input, true, flags: JSON_THROW_ON_ERROR);

        return Process::result(json_encode(['results' => [
            ['slot' => 1, 'status' => 'ready', 'messages' => [
                ['id' => '1', 'sender' => 'parent@example.test', 'subject' => 'Synthetic', 'content' => 'Vertraulicher Elterntext', 'received' => '2026-12-20T08:30:00.000Z'],
                ['id' => '2', 'sender' => 'unrelated@example.test', 'subject' => 'Excluded', 'content' => 'Nicht zugehörig', 'received' => '2026-12-20T08:30:00.000Z'],
                ['id' => '3', 'sender' => 'unrelated@example.test', 'subject' => 'Fehlzeit Ava', 'content' => '', 'received' => '2026-12-20T08:30:00.000Z'],
                ['id' => '4', 'sender' => 'another@example.test', 'subject' => 'Fehlzeit', 'content' => 'Ava fehlt heute.', 'received' => '2026-12-20T08:30:00.000Z'],
                ['id' => '5', 'sender' => 'future@example.test', 'subject' => 'Entschuldigung', 'content' => 'Morgen kann Anna nicht in die Schule kommen.', 'received' => '2026-12-20T08:30:00.000Z', 'sent_at' => '2026-12-20T08:29:00.000Z'],
            ]],
            ['slot' => 3, 'status' => 'timeout'],
        ]], JSON_THROW_ON_ERROR));
    });

    try {
        app(LocalOutlookPilot::class)->save($account, ['first@cdgym.at', null, 'third@bildung.gv.at']);
        $url = 'http://localhost:8000/admin/verwaltung/outlook/eltern-mails';
        $this->postJson($url)->assertOk()
            ->assertJsonPath('results.0.since', '2026-12-19T23:00:00.000Z')
            ->assertJsonPath('results.0.messages.0.sender', 'parent@example.test')
            ->assertJsonCount(4, 'results.0.messages')
            ->assertJsonPath('results.1.last_checked', null)
            ->assertDontSee('Vertraulicher Elterntext');
        $archived = AbsenceCorrespondence::query()->where('message_key', hash('sha256', '1'))->sole();
        expect($archived->content)->toBe('Vertraulicher Elterntext')
            ->and($archived->getRawOriginal('content'))->not->toContain('Vertraulicher Elterntext');

        $this->travel(1)->hours();
        $this->postJson($url)->assertOk()
            ->assertJsonPath('results.0.since', '2027-01-01T16:00:00.000Z')
            ->assertJsonCount(0, 'results.0.messages')
            ->assertJsonPath('results.1.since', '2026-12-19T23:00:00.000Z');
        expect($payloads[0]['parents'])->toBe(['parent@example.test'])
            ->and($payloads[0]['names'])->toBe(['Ava', 'Beispiel'])
            ->and($payloads[0]['announcementParents'])->toBe(['future@example.test'])
            ->and($payloads[0]['includeContent'])->toBeTrue()
            ->and(array_column($payloads[1]['accounts'], 'since'))->toBe(['2027-01-01T16:00:00.000Z', '2026-12-19T23:00:00.000Z'])
            ->and(AbsenceCorrespondence::query()->count())->toBe(4);

        AbsenceCorrespondence::storeMessages($account, AbsenceCorrespondence::OUTLOOK, 'removed@cdgym.at', hash('sha256', 'removed@cdgym.at'), [[
            'id' => 'removed-mailbox-message', 'sender' => 'removed@example.test', 'subject' => 'Removed mailbox',
            'message_at' => '2026-12-20T08:30:00Z', 'content' => 'Archived for a mailbox that is no longer configured.',
        ]]);
        $this->getJson('http://localhost:8000/admin/verwaltung/outlook')->assertOk()
            ->assertJsonPath('archive.0.slot', 1)
            ->assertJsonPath('archive.0.messages.0.received', '2026-12-20T08:30:00.000000Z')
            ->assertJsonCount(4, 'archive.0.messages')
            ->assertJsonCount(1, 'archive')
            ->assertDontSee('Removed mailbox')
            ->assertDontSee('Vertraulicher Elterntext')
            ->assertDontSee('mailbox_key');
    } finally {
        putenv($priorAppData === false ? 'LOCALAPPDATA' : 'LOCALAPPDATA='.$priorAppData);
        if (dirname(realpath($temp)) === realpath(sys_get_temp_dir())) {
            File::deleteDirectory($temp);
        }
    }
})->skip(PHP_OS_FAMILY !== 'Windows', 'The Outlook pilot uses local Windows profiles.');

it('queues the coordinated run only after successful WebUntis and Outlook checks', function () {
    Queue::fake();
    $owner = new User;
    $owner->forceFill(['id' => random_int(100000, 900000), 'school_id' => 40, 'schoolyear_id' => 17]);
    $webUntis = Mockery::mock(WebUntisOpenAbsenceImport::class);
    $classes = ['3A', '3B'];
    $webUntis->shouldReceive('run')->twice()->with($owner, '3A', null, null, true, $classes)->andReturn(['ok' => true]);
    $outlook = Mockery::mock(LocalOutlookPilot::class);
    $outlook->shouldReceive('accounts')->andReturn(['example@cdgym.at', 'example@bildung.gv.at']);
    $outlook->shouldReceive('checkAccounts')->once()->with($owner)->andReturn([
        ['slot' => 1, 'status' => 'ready'], ['slot' => 2, 'status' => 'login_required'],
    ]);
    $outlook->shouldReceive('checkAccounts')->once()->with($owner)->andReturn([
        ['slot' => 1, 'status' => 'ready'], ['slot' => 2, 'status' => 'ready'],
    ]);
    $workflow = new LocalAbsenceWorkflow($webUntis, $outlook);
    try {
        expect($workflow->start($owner, '3A', null, null, $classes)['access_failed'][1]['status'])->toBe('login_required');
        Queue::assertNothingPushed();
        $state = $workflow->start($owner, '3A', null, null, $classes)['workflow'];
        expect($state['stage'])->toBe('queued')->and($state['completed'])->toHaveCount(3);
        Queue::assertPushedOn('default', RunLocalAbsenceWorkflow::class,
            fn ($job) => $job->runId === $state['id'] && $job->classes === $classes);
    } finally {
        Cache::store('file')->forget('local-absence-workflow:'.$owner->id.':40:17');
    }
});

it('rejects users without administration permission and impersonated sessions', function (bool $isAdmin, bool $impersonating) {
    $this->withoutMiddleware(EnforceImpersonationSession::class);
    signInForOutlookPilot($this, $isAdmin, $impersonating);
    $outlook = $this->mock(LocalOutlookPilot::class);
    $outlook->shouldNotReceive('run');
    $outlook->shouldNotReceive('subjectsForAll');

    $this->postJson('http://localhost:8000/admin/verwaltung/outlook/1/subjects')->assertForbidden();
    $this->postJson('http://localhost:8000/admin/verwaltung/outlook/subjects')->assertForbidden();
})->with([[false, false], [true, true]]);

it('rejects forwarded and production requests', function () {
    signInForOutlookPilot($this);
    $this->mock(LocalOutlookPilot::class)->shouldNotReceive('run');

    $this->postJson('http://localhost:8000/admin/verwaltung/outlook/1/subjects', [], ['X-Forwarded-For' => '127.0.0.1'])
        ->assertNotFound();

    app()->instance('env', 'production');
    $this->postJson('http://localhost:8000/admin/verwaltung/outlook/1/subjects')->assertNotFound();
});
