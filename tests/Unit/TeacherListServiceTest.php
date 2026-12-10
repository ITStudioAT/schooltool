<?php

use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\Teacher;
use App\Models\User;
use App\Notifications\StandardEmail;
use App\Services\TeacherListService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $this->service = new TeacherListService;

    // Fake notifications
    Notification::fake();

    // Create test school
    $this->school = School::factory()->create([
        'short_name' => 'TestSchool',
        'long_name' => 'Test School Name',
    ]);
});

describe('create', function () {
    it('creates a teacher with valid data', function () {
        $data = [
            'short' => 'KRO',
            'first_name' => 'Max',
            'last_name' => 'Mustermann',
            'email' => 'max@example.com',
        ];

        $teacher = $this->service->create($this->school->id, $data);

        expect($teacher)->toBeInstanceOf(Teacher::class)
            ->and($teacher->school_id)->toBe($this->school->id)
            ->and($teacher->short)->toBe('KRO')
            ->and($teacher->first_name)->toBe('Max')
            ->and($teacher->last_name)->toBe('Mustermann')
            ->and($teacher->email)->toBe('max@example.com')
            ->and($teacher->exists)->toBeTrue();
    });

    it('aborts when short is already used in same school', function () {
        Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'KRO',
            'last_name' => 'Existing',
            'email' => 'existing@example.com',
        ]);

        $data = [
            'short' => 'KRO',
            'first_name' => 'New',
            'last_name' => 'Teacher',
            'email' => 'new@example.com',
        ];

        $this->service->create($this->school->id, $data);
    })->throws(HttpException::class, 'Das Kurzzeichen wird bereits verwendet');

    it('aborts when email is already used in same school', function () {
        Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'ABC',
            'last_name' => 'Existing',
            'email' => 'test@example.com',
        ]);

        $data = [
            'short' => 'DEF',
            'first_name' => 'New',
            'last_name' => 'Teacher',
            'email' => 'test@example.com',
        ];

        $this->service->create($this->school->id, $data);
    })->throws(HttpException::class, 'Die E-Mail-Adresse wird bereits verwendet');

    it('allows same short in different schools', function () {
        $school2 = School::factory()->create();

        Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'KRO',
            'last_name' => 'Teacher1',
            'email' => 'teacher1@example.com',
        ]);

        $data = [
            'short' => 'KRO',
            'first_name' => 'Teacher2',
            'last_name' => 'Teacher2',
            'email' => 'teacher2@example.com',
        ];

        $teacher = $this->service->create($school2->id, $data);

        expect($teacher->school_id)->toBe($school2->id)
            ->and($teacher->short)->toBe('KRO');
    });

    it('allows same email in different schools', function () {
        $school2 = School::factory()->create();

        Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'ABC',
            'last_name' => 'Teacher1',
            'email' => 'same@example.com',
        ]);

        $data = [
            'short' => 'DEF',
            'first_name' => 'Teacher2',
            'last_name' => 'Teacher2',
            'email' => 'same@example.com',
        ];

        $teacher = $this->service->create($school2->id, $data);

        expect($teacher->school_id)->toBe($school2->id)
            ->and($teacher->email)->toBe('same@example.com');
    });

    it('sets school_id from parameter not from data', function () {
        $data = [
            'short' => 'KRO',
            'first_name' => 'Max',
            'last_name' => 'Mustermann',
            'email' => 'max@example.com',
            'school_id' => 9999, // This should be ignored
        ];

        $teacher = $this->service->create($this->school->id, $data);

        expect($teacher->school_id)->toBe($this->school->id)
            ->and($teacher->school_id)->not->toBe(9999);
    });
});

describe('update', function () {
    it('updates teacher data successfully', function () {
        $teacher = Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'OLD',
            'first_name' => 'Old',
            'last_name' => 'Name',
            'email' => 'old@example.com',
        ]);

        $data = [
            'id' => $teacher->id,
            'short' => 'NEW',
            'first_name' => 'New',
            'last_name' => 'Name',
            'email' => 'new@example.com',
        ];

        $updated = $this->service->update($this->school->id, $data);

        expect($updated->short)->toBe('NEW')
            ->and($updated->first_name)->toBe('New')
            ->and($updated->last_name)->toBe('Name')
            ->and($updated->email)->toBe('new@example.com');
    });

    it('throws exception when teacher does not exist', function () {
        $data = [
            'id' => 99999,
            'short' => 'NEW',
            'first_name' => 'New',
            'last_name' => 'Name',
            'email' => 'new@example.com',
        ];

        $this->service->update($this->school->id, $data);
    })->throws(ModelNotFoundException::class);

    it('aborts when school_id does not match', function () {
        $otherSchool = School::factory()->create();

        $teacher = Teacher::create([
            'school_id' => $otherSchool->id,
            'short' => 'ABC',
            'last_name' => 'Teacher',
            'email' => 'teacher@example.com',
        ]);

        $data = [
            'id' => $teacher->id,
            'short' => 'DEF',
            'first_name' => 'Test',
            'last_name' => 'Teacher',
            'email' => 'teacher@example.com',
        ];

        $this->service->update($this->school->id, $data);
    })->throws(HttpException::class, 'Diese Änderung kann nicht durchgeführt werden');

    it('aborts when updating short to existing one in same school', function () {
        $teacher1 = Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'ABC',
            'last_name' => 'Teacher1',
            'email' => 'teacher1@example.com',
        ]);

        $teacher2 = Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'DEF',
            'last_name' => 'Teacher2',
            'email' => 'teacher2@example.com',
        ]);

        $data = [
            'id' => $teacher2->id,
            'short' => 'ABC', // Already used by teacher1
            'first_name' => 'Test',
            'last_name' => 'Teacher2',
            'email' => 'teacher2@example.com',
        ];

        $this->service->update($this->school->id, $data);
    })->throws(HttpException::class, 'Das Kurzzeichen des Lehrers existiert bereits');

    it('aborts when updating email to existing one in same school', function () {
        $teacher1 = Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'ABC',
            'last_name' => 'Teacher1',
            'email' => 'existing@example.com',
        ]);

        $teacher2 = Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'DEF',
            'last_name' => 'Teacher2',
            'email' => 'teacher2@example.com',
        ]);

        $data = [
            'id' => $teacher2->id,
            'short' => 'DEF',
            'first_name' => 'Test',
            'last_name' => 'Teacher2',
            'email' => 'existing@example.com', // Already used by teacher1
        ];

        $this->service->update($this->school->id, $data);
    })->throws(HttpException::class, 'Die E-Mail des Lehrers existiert bereits');

    it('allows updating to same short when not changed', function () {
        $teacher = Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'ABC',
            'last_name' => 'Teacher',
            'email' => 'teacher@example.com',
        ]);

        $data = [
            'id' => $teacher->id,
            'short' => 'ABC', // Same as before
            'first_name' => 'New',
            'last_name' => 'Name',
            'email' => 'teacher@example.com',
        ];

        $updated = $this->service->update($this->school->id, $data);

        expect($updated->short)->toBe('ABC')
            ->and($updated->first_name)->toBe('New');
    });

    it('allows updating to same email when not changed', function () {
        $teacher = Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'ABC',
            'last_name' => 'Teacher',
            'email' => 'teacher@example.com',
        ]);

        $data = [
            'id' => $teacher->id,
            'short' => 'DEF',
            'first_name' => 'New',
            'last_name' => 'Name',
            'email' => 'teacher@example.com', // Same as before
        ];

        $updated = $this->service->update($this->school->id, $data);

        expect($updated->email)->toBe('teacher@example.com')
            ->and($updated->short)->toBe('DEF');
    });
});

describe('previewDeletion', function () {
    it('previews exactly the selected teachers without deleting any row', function () {
        $teacher1 = Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'T1',
            'last_name' => 'Teacher1',
            'email' => 'teacher1@example.com',
        ]);

        $teacher2 = Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'T2',
            'last_name' => 'Teacher2',
            'email' => 'teacher2@example.com',
        ]);

        $teacher3 = Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'T3',
            'last_name' => 'Teacher3',
            'email' => 'teacher3@example.com',
        ]);

        $actor = User::factory()->create(['school_id' => $this->school->id]);
        $preview = $this->service->previewDeletion($actor, [$teacher2->id, $teacher1->id]);

        expect($preview['ids'])->toBe([$teacher1->id, $teacher2->id])
            ->and(collect($preview['items'])->pluck('id')->all())->toBe([$teacher1->id, $teacher2->id]);
        $this->assertDatabaseCount('teachers', 3);
    });

    it('rejects a preview containing a teacher from a different school', function () {
        $otherSchool = School::factory()->create();

        $teacher1 = Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'T1',
            'last_name' => 'Teacher1',
            'email' => 'teacher1@example.com',
        ]);

        $teacher2 = Teacher::create([
            'school_id' => $otherSchool->id,
            'short' => 'T2',
            'last_name' => 'Teacher2',
            'email' => 'teacher2@example.com',
        ]);

        $actor = User::factory()->create(['school_id' => $this->school->id]);
        expect(fn () => $this->service->previewDeletion($actor, [$teacher1->id, $teacher2->id]))
            ->toThrow(HttpException::class, 'Mindestens eine Lehrkraft wurde an Ihrer Schule nicht gefunden.');
    });

    it('requires a selection', function () {
        $actor = User::factory()->create(['school_id' => $this->school->id]);
        expect(fn () => $this->service->previewDeletion($actor, []))
            ->toThrow(HttpException::class, 'Wählen Sie mindestens eine Lehrkraft aus.');
    });
});

describe('requestEnrollmentCode', function () {
    it('does not send an enrollment code for an unknown account', function () {
        $this->service->requestEnrollmentCode($this->school->id, 'noone@example.com');

        Notification::assertNothingSent();
    });

    it('sends an enrollment code to an eligible teacher', function () {
        Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'T1',
            'last_name' => 'Teacher',
            'email' => 'teacher@example.com',
        ]);

        $this->service->requestEnrollmentCode($this->school->id, 'teacher@example.com');

        expect(lastAdminEmailCode())->toHaveLength(6);
    });

    it('issues a code scoped to the chosen school when the address exists in more than one school', function () {
        $school2 = School::factory()->create();

        $first = Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'T1',
            'last_name' => 'Teacher1',
            'email' => 'teacher@example.com',
        ]);

        $second = Teacher::create([
            'school_id' => $school2->id,
            'short' => 'T2',
            'last_name' => 'Teacher2',
            'email' => 'teacher@example.com',
        ]);

        $this->service->requestEnrollmentCode($school2->id, 'teacher@example.com');
        $code = lastAdminEmailCode();

        expect($this->service->checkToken($first, $code))->toBeFalse()
            ->and($this->service->checkToken($second, $code))->toBeTrue();
    });

    it('checks for an existing account in the chosen school only', function () {
        $school2 = School::factory()->create();

        Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'T1',
            'last_name' => 'Teacher1',
            'email' => 'teacher@example.com',
        ]);

        Teacher::create([
            'school_id' => $school2->id,
            'short' => 'T2',
            'last_name' => 'Teacher2',
            'email' => 'teacher@example.com',
        ]);

        // Create user for first teacher
        User::factory()->create([
            'school_id' => $this->school->id,
            'email' => 'teacher@example.com',
        ]);

        $this->service->requestEnrollmentCode($this->school->id, 'teacher@example.com');
        Notification::assertNothingSent();

        $this->service->requestEnrollmentCode($school2->id, 'teacher@example.com');
        expect(lastAdminEmailCode())->toHaveLength(6);
    });

    it('leaves an existing account untouched when enrollment is requested', function () {
        Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'T1',
            'last_name' => 'Teacher',
            'email' => 'teacher@example.com',
        ]);

        $existing = User::factory()->create([
            'school_id' => $this->school->id,
            'email' => 'teacher@example.com',
        ]);

        $passwordHash = $existing->password;
        $this->service->requestEnrollmentCode($this->school->id, 'teacher@example.com');

        Notification::assertNothingSent();
        expect($existing->fresh()->password)->toBe($passwordHash);
    });
});

describe('sendCode', function () {
    it('sends code to teacher email', function () {
        $teacher = Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'T1',
            'last_name' => 'Teacher',
            'email' => 'teacher@example.com',
        ]);

        $this->service->sendCode($this->school->id, 'teacher@example.com');

        $teacher->refresh();

        expect($teacher->token)->toBeNull()
            ->and($teacher->token_expires_at)->toBeNull();

        Notification::assertSentTo(
            [Notification::route('mail', 'teacher@example.com')],
            StandardEmail::class
        );
    });

    it('generates 6-digit token', function () {
        $teacher = Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'T1',
            'last_name' => 'Teacher',
            'email' => 'teacher@example.com',
        ]);

        $this->service->sendCode($this->school->id, 'teacher@example.com');

        $teacher->refresh();

        expect(lastAdminEmailCode())->toMatch('/^\d{6}$/');
    });

    it('sets token expiration time', function () {
        $teacher = Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'T1',
            'last_name' => 'Teacher',
            'email' => 'teacher@example.com',
        ]);

        $this->service->sendCode($this->school->id, 'teacher@example.com');
        $code = lastAdminEmailCode();
        $this->travel(9)->minutes();
        expect($this->service->checkToken($teacher, $code))->toBeTrue();
        $this->travel(2)->minutes();
        expect($this->service->checkToken($teacher, $code))->toBeFalse();
    });
});

describe('checkToken', function () {
    it('returns truthy value when token matches and is valid', function () {
        $teacher = Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'T1',
            'last_name' => 'Teacher',
            'email' => 'teacher@example.com',
        ]);

        $this->service->sendCode($this->school->id, $teacher->email);

        expect($this->service->checkToken($teacher, lastAdminEmailCode()))->toBeTrue();
    });

    it('returns falsy value when token does not match', function () {
        $teacher = Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'T1',
            'last_name' => 'Teacher',
            'email' => 'teacher@example.com',
        ]);

        $this->service->sendCode($this->school->id, $teacher->email);

        expect($this->service->checkToken($teacher, '000000'))->toBeFalse();
    });

    it('ignores previously stored teacher tokens', function () {
        $teacher = Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'T1',
            'last_name' => 'Teacher',
            'email' => 'teacher@example.com',
            'token' => '123456',
            'token_expires_at' => now()->addMinutes(10),
        ]);

        expect($this->service->checkToken($teacher, '123456'))->toBeFalse();
    });
});

describe('consumeToken', function () {
    it('consumes a valid token only once', function () {
        $teacher = Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'T1',
            'last_name' => 'Teacher',
            'email' => 'teacher@example.com',
        ]);

        $this->service->sendCode($this->school->id, $teacher->email);
        $code = lastAdminEmailCode();

        $originalSessionId = session()->getId();
        session()->regenerate();
        expect($this->service->consumeToken($teacher, $code))->toBeFalse();
        session()->setId($originalSessionId);

        expect($this->service->consumeToken($teacher, $code))->toBeTrue()
            ->and($this->service->consumeToken($teacher, $code))->toBeFalse();
    });
});

describe('createUserFromTeacher', function () {
    it('creates user from teacher data', function () {
        $teacher = Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'KRO',
            'first_name' => 'Max',
            'last_name' => 'Mustermann',
            'email' => 'teacher@example.com',
        ]);

        $data = [
            'school_id' => $this->school->id,
            'email' => 'teacher@example.com',
        ];

        $user = $this->service->createUserFromTeacher($data);

        expect($user)->toBeInstanceOf(User::class)
            ->and($user->school_id)->toBe($this->school->id)
            ->and($user->short)->toBe('KRO')
            ->and($user->first_name)->toBe('Max')
            ->and($user->last_name)->toBe('Mustermann')
            ->and($user->email)->toBe('teacher@example.com')
            ->and($user->email_verified_at)->toBeNull()
            ->and($user->confirmed_at)->not->toBeNull()
            ->and($user->login_at)->not->toBeNull();
    });

    it('sets login_ip from request', function () {
        $teacher = Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'KRO',
            'last_name' => 'Mustermann',
            'email' => 'teacher@example.com',
        ]);

        $data = [
            'school_id' => $this->school->id,
            'email' => 'teacher@example.com',
        ];

        request()->server->set('REMOTE_ADDR', '192.168.1.100');

        $user = $this->service->createUserFromTeacher($data);

        expect($user->login_ip)->not->toBeNull();
    });

    it('creates a teacher roster user without a password', function () {
        $teacher = Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'KRO',
            'last_name' => 'Mustermann',
            'email' => 'teacher@example.com',
        ]);

        $data = [
            'school_id' => $this->school->id,
            'email' => 'teacher@example.com',
        ];

        $user = $this->service->createUserFromTeacher($data);

        expect($user->fresh()->password)->toBeNull();
    });

    it('sets schoolyear_id from school tools active_schoolyear_id', function () {
        $schoolyear = Schoolyear::factory()->create([
            'school_id' => $this->school->id,
        ]);

        SchoolTool::factory()->create([
            'school_id' => $this->school->id,
            'active_schoolyear_id' => $schoolyear->id,
        ]);

        Teacher::create([
            'school_id' => $this->school->id,
            'short' => 'KRO',
            'first_name' => 'Max',
            'last_name' => 'Mustermann',
            'email' => 'teacher@example.com',
        ]);

        $data = [
            'school_id' => $this->school->id,
            'email' => 'teacher@example.com',
        ];

        $user = $this->service->createUserFromTeacher($data);

        expect($user->schoolyear_id)->toBe($schoolyear->id);
    });
});
