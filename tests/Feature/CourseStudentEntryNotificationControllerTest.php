<?php

use App\Http\Middleware\RestrictModuleSession;
use App\Mail\TeachingCourseStudentEntryNotificationMail;
use App\Models\Import116;
use App\Models\Licence;
use App\Models\School;
use App\Models\SchoolTool;
use App\Models\Schoolyear;
use App\Models\TeachingClassHead;
use App\Models\TeachingClassHeadEmail;
use App\Models\TeachingCourse;
use App\Models\TeachingCourseStudentEntry;
use App\Models\TeachingCourseStudentEntryNotification;
use App\Models\TeachingEntryArea;
use App\Models\TeachingEntryDefinition;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    collect(['admin', 'teacher', 'student', 'user'])->each(fn (string $role) => Role::firstOrCreate([
        'name' => $role,
        'guard_name' => 'web',
    ]));

    $this->school = School::factory()->create();
    $this->schoolyear = Schoolyear::factory()->create([
        'school_id' => $this->school->id,
        'name' => '2026/27',
    ]);
    $teachingLicence = Licence::firstOrCreate(
        ['name' => 'Lehrertool'],
        ['long_name' => 'Lehrertool', 'is_selectable' => true],
    );
    $this->school->licences()->attach($teachingLicence->id, [
        'valid_until' => now()->addYear()->toDateString(),
    ]);
    SchoolTool::factory()->create([
        'school_id' => $this->school->id,
        'teaching_visible_admin' => true,
        'teaching_visible_user' => true,
    ]);

    $this->admin = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $this->admin->assignRole('admin');

    $this->student = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'first_name' => 'Lena',
        'last_name' => 'Muster',
        'schoolclass' => '2A',
        'email' => 'lena@example.test',
    ]);
    $this->student->assignRole('student');
    $this->import = Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->student->id,
        'import_user_id' => $this->admin->id,
        'class' => '2A',
        'first_name' => 'Lena',
        'last_name' => 'Muster',
        'email' => 'student@example.test',
        'mother_name' => 'Maria Muster',
        'mother_email' => 'mother@example.test',
        'father_name' => 'Max Muster',
        'father_email' => 'father@example.test',
    ]);
    $this->student->update(['import116_id' => $this->import->id]);

    $this->entryArea = TeachingEntryArea::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->admin->id,
    ]);
    $this->definition = TeachingEntryDefinition::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->admin->id,
        'teaching_entry_area_id' => $this->entryArea->id,
        'short_name' => 'V',
        'name' => 'Verwarnung',
        'category' => 'Verhalten',
        'has_notifications' => true,
        'notification_recipients' => ['class_teacher', 'parents', 'student'],
    ]);
    $this->course = TeachingCourse::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->admin->id,
        'teaching_entry_area_id' => $this->entryArea->id,
        'title' => 'Deutsch 2A',
        'classes' => ['2A'],
    ]);
    $this->courseStudent = $this->course->teachingCourseStudents()->create([
        'user_id' => $this->student->id,
        'import116_id' => $this->import->id,
    ]);
    TeachingClassHeadEmail::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $this->admin->id,
        'class_name' => '2A',
        'email_1' => 'head.one@example.test',
        'email_2' => 'head.two@example.test',
    ]);
    $this->entry = TeachingCourseStudentEntry::query()->create([
        'teaching_course_id' => $this->course->id,
        'user_id' => $this->student->id,
        'type' => 'V',
        'date' => '2026-10-20',
        'description' => 'Bitte um Kenntnisnahme.',
    ]);

    $this->actingAs($this->admin, 'sanctum');
});

test('a Sokrates warning keeps notifications locked until its dated OVH original exists', function (): void {
    Mail::fake();
    $disk = Storage::fake('ovh_submissions');
    $this->definition->update(['short_name' => 'FW', 'category' => 'Weitere', 'eduflow_info' => true]);
    $this->entry->update(['type' => 'FW']);
    $base = "/api/admin/teaching/course_student_entries/{$this->entry->id}";
    $notifications = "$base/notifications";
    $pdf = "%PDF-1.7\nSynthetic\n%%EOF\n";
    $digest = hash('sha256', $pdf);
    $selectedRecipients = ['recipients' => [hash('sha256', 'student|lena@example.test')]];
    $prefix = "teaching/students/{$this->school->id}/user-{$this->student->id}/documents/mahnungen/kurs-{$this->course->id}";
    $disk->put("$prefix/2026-10-19-$digest.pdf", $pdf);
    $disk->put("$prefix/2026-10-20-".str_repeat('0', 64).'.pdf', '');

    $this->getJson("$base/sokrates-pdf/status")->assertOk()->assertJsonPath('ready', false)
        ->assertJsonPath('created_at', $this->entry->created_at->toISOString())
        ->assertJsonPath('eduflow_recipients', null);
    $this->getJson($notifications)->assertOk()->assertJsonCount(0, 'data');
    $this->postJson($notifications, $selectedRecipients)->assertConflict();
    $this->putJson($base, ['type' => 'FW', 'eduflow_info' => true])->assertConflict();
    Mail::assertNothingSent();

    $disk->put("$prefix/2026-10-20-$digest.pdf", $pdf);
    $this->getJson("$base/sokrates-pdf/status")->assertOk()->assertJsonPath('ready', true)
        ->assertJsonPath('created_at', $this->entry->created_at->toISOString())
        ->assertJsonPath('eduflow_recipients.0.recipient_label', 'Maria Muster')
        ->assertJsonPath('eduflow_recipients.1.email', 'father@example.test')
        ->assertJsonPath('eduflow_recipients.2.email', 'head.one@example.test')
        ->assertJsonPath('eduflow_recipients.3.email', 'head.two@example.test')
        ->assertJsonPath('eduflow_recipients.4.email', 'student@example.test');
    expect($this->get("$base/sokrates-pdf")->assertDownload('Sokrates-Fruehwarnung.pdf')->streamedContent())->toBe($pdf);
    $this->getJson($notifications)->assertOk()->assertJsonCount(0, 'data');
    $this->postJson($notifications, $selectedRecipients)->assertUnprocessable();
    $this->putJson($base, ['type' => 'FW', 'eduflow_info' => true])->assertOk()
        ->assertJsonPath('data.eduflow_info', true);
    Mail::assertNothingSent();
});

test('configured recipients are listed individually and available by default', function () {
    $this->getJson("/api/admin/teaching/course_student_entries/{$this->entry->id}/notifications")
        ->assertOk()
        ->assertJsonCount(5, 'data')
        ->assertJsonFragment([
            'group_label' => 'Klassenvorstand',
            'email' => 'head.one@example.test',
            'available' => true,
            'informed_at' => null,
            'opened_at' => null,
            'confirmed_at' => null,
        ])
        ->assertJsonFragment([
            'group_label' => 'Eltern',
            'recipient_label' => 'Maria Muster',
            'email' => 'mother@example.test',
        ])
        ->assertJsonFragment([
            'group_label' => 'Schüler:in',
            'email' => 'student@example.test',
        ]);
});

test('a course teacher needs an official class assignment to see parent recipients', function () {
    $teacher = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ])->assignRole('teacher');
    $this->course->update(['user_id' => $teacher->id]);
    $this->entryArea->update(['user_id' => $teacher->id]);
    $this->definition->update(['user_id' => $teacher->id]);
    $this->actingAs($teacher, 'sanctum');
    $url = "/api/admin/teaching/course_student_entries/{$this->entry->id}/notifications";

    $this->getJson($url)->assertOk()
        ->assertJsonMissing(['email' => 'mother@example.test'])
        ->assertJsonMissing(['email' => 'father@example.test'])
        ->assertJsonFragment(['recipient_type' => 'parents', 'email' => null, 'available' => false]);

    TeachingClassHead::query()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $teacher->id,
        'class_name' => '2A',
    ]);
    $this->getJson($url)->assertOk()->assertJsonFragment([
        'recipient_type' => 'parents',
        'email' => 'mother@example.test',
        'available' => true,
    ]);
});

test('schoolwide class head assignments replace legacy course recipients', function () {
    $head = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'new.head@example.test',
    ]);
    $head->assignRole('teacher');
    TeachingClassHead::query()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $head->id,
        'class_name' => '2A',
    ]);
    $otherHeads = collect([2, 3])->map(function (int $number): User {
        $teacher = User::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'email' => "new.head.{$number}@example.test",
        ]);
        $teacher->assignRole('teacher');
        TeachingClassHead::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'user_id' => $teacher->id,
            'class_name' => '2A',
        ]);

        return $teacher;
    });

    $response = $this->getJson("/api/admin/teaching/course_student_entries/{$this->entry->id}/notifications")
        ->assertOk()
        ->assertJsonCount(6, 'data')
        ->assertJsonFragment(['group_label' => 'Klassenvorstand', 'email' => 'new.head@example.test']);

    expect(collect($response->json('data'))->pluck('email'))
        ->toContain('new.head.2@example.test', 'new.head.3@example.test')
        ->not->toContain('head.one@example.test', 'head.two@example.test');

    foreach ($otherHeads->prepend($head) as $teacher) {
        $this->putJson("/api/admin/teachers/{$teacher->id}/class-head", ['class_names' => []])
            ->assertOk();
    }

    $response = $this->getJson("/api/admin/teaching/course_student_entries/{$this->entry->id}/notifications")
        ->assertOk()
        ->assertJsonCount(4, 'data');

    expect(collect($response->json('data'))->pluck('email'))
        ->not->toContain('new.head@example.test', 'head.one@example.test', 'head.two@example.test');
});

test('class head notification excludes users who no longer have the teacher role', function () {
    $formerTeacher = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'former.teacher@example.test',
    ]);
    $formerTeacher->assignRole('teacher');
    TeachingClassHead::query()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $formerTeacher->id,
        'class_name' => '2A',
    ]);
    $formerTeacher->removeRole('teacher');

    $response = $this->getJson("/api/admin/teaching/course_student_entries/{$this->entry->id}/notifications")
        ->assertOk()
        ->assertJsonCount(4, 'data');

    expect(collect($response->json('data'))->pluck('email'))
        ->not->toContain('former.teacher@example.test', 'head.one@example.test', 'head.two@example.test');
});

test('configured recipients can be previewed before an entry is created', function () {
    $this->entry->delete();

    $this->getJson('/api/admin/teaching/course_student_entry_notification_recipients?'.http_build_query([
        'course_id' => $this->course->id,
        'user_id' => $this->student->id,
        'type' => 'V',
    ]))
        ->assertOk()
        ->assertJsonCount(5, 'data')
        ->assertJsonFragment([
            'group_label' => 'Klassenvorstand',
            'email' => 'head.one@example.test',
            'available' => true,
            'informed_at' => null,
            'opened_at' => null,
            'confirmed_at' => null,
        ])
        ->assertJsonFragment([
            'group_label' => 'Eltern',
            'recipient_label' => 'Maria Muster',
            'email' => 'mother@example.test',
        ])
        ->assertJsonFragment([
            'group_label' => 'Schüler:in',
            'email' => 'student@example.test',
        ]);

    $this->assertDatabaseCount('teaching_course_student_entries', 0);
});

test('the edu.FLOW preview lists both parents and all class heads before saving', function (): void {
    Mail::fake();
    $this->entry->delete();
    $this->definition->update(['short_name' => 'FW', 'category' => 'Weitere', 'has_notifications' => false]);
    $this->import->update(['father_email' => 'mother@example.test']);
    $classHeads = collect(['Anna', 'Bela', 'Clara'])->map(function (string $name): User {
        $head = User::factory()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'first_name' => $name,
            'last_name' => 'Beispiel',
            'email' => strtolower($name).'@example.test',
            'is_active' => true,
        ]);
        $head->assignRole('teacher');
        TeachingClassHead::query()->create([
            'school_id' => $this->school->id,
            'schoolyear_id' => $this->schoolyear->id,
            'class_name' => '2A',
            'user_id' => $head->id,
        ]);

        return $head;
    });
    $url = '/api/admin/teaching/course_student_entry_notification_recipients?'.http_build_query([
        'course_id' => $this->course->id,
        'user_id' => $this->student->id,
        'type' => 'FW',
        'channel' => 'eduflow',
    ]);

    $response = $this->getJson($url)->assertOk()->assertJsonCount(6, 'data')
        ->assertJsonPath('data.0.recipient_label', 'Maria Muster')
        ->assertJsonPath('data.1.recipient_label', 'Max Muster')
        ->assertJsonPath('data.1.email', 'mother@example.test')
        ->assertJsonPath('data.5.email', 'student@example.test');
    expect($response->json('data.0.key'))->not->toBe($response->json('data.1.key'));
    foreach ($classHeads as $head) {
        $response->assertJsonFragment(['recipient_type' => 'class_teacher', 'recipient_label' => $head->full_name, 'email' => $head->email]);
    }

    $this->import->update(['father_email' => null]);
    $this->getJson($url)->assertOk()->assertJsonPath('data.1.available', false)->assertJsonPath('data.1.recipient_label', 'Max Muster');
    $this->assertDatabaseCount('teaching_course_student_entries', 0);
    Mail::assertNothingSent();
});

test('recipient previews reject students from another school', function () {
    $otherStudent = User::factory()->create([
        'school_id' => School::factory()->create()->id,
    ]);

    $this->getJson('/api/admin/teaching/course_student_entry_notification_recipients?'.http_build_query([
        'course_id' => $this->course->id,
        'user_id' => $otherStudent->id,
        'type' => 'V',
    ]))->assertForbidden();
});

test('recipient previews reject same-school students outside the course', function () {
    $otherStudent = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'outside-student@example.test',
    ]);
    Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'user_id' => $otherStudent->id,
        'import_user_id' => $this->admin->id,
        'email' => 'outside-import@example.test',
        'mother_email' => 'outside-parent@example.test',
    ]);

    $this->getJson('/api/admin/teaching/course_student_entry_notification_recipients?'.http_build_query([
        'course_id' => $this->course->id,
        'user_id' => $otherStudent->id,
        'type' => 'V',
    ]))
        ->assertForbidden()
        ->assertJsonMissing(['email' => 'outside-parent@example.test']);
});

test('recipient access rejects canceled course memberships before listing or sending', function () {
    Mail::fake();
    $notification = TeachingCourseStudentEntryNotification::factory()->create([
        'teaching_course_student_entry_id' => $this->entry->id,
        'informed_at' => now()->subHour(),
        'confirmed_at' => null,
    ]);
    $this->courseStudent->update(['canceled_at' => now()]);
    $previewUrl = '/api/admin/teaching/course_student_entry_notification_recipients?'.http_build_query([
        'course_id' => $this->course->id,
        'user_id' => $this->student->id,
        'type' => 'V',
    ]);
    $notificationsUrl = "/api/admin/teaching/course_student_entries/{$this->entry->id}/notifications";

    $this->getJson($previewUrl)->assertForbidden();
    $this->getJson($notificationsUrl)->assertForbidden();
    $this->postJson($notificationsUrl, [
        'recipients' => [hash('sha256', 'parents|mother@example.test')],
    ])->assertForbidden();
    $this->patchJson("{$notificationsUrl}/{$notification->id}")->assertForbidden();

    Mail::assertNothingSent();
    expect($notification->fresh()->confirmed_at)->toBeNull();
});

test('a membership from another schoolyear does not authorize recipient access', function () {
    $otherSchoolyear = Schoolyear::factory()->create([
        'school_id' => $this->school->id,
        'name' => '2025/26',
    ]);
    $otherImport = Import116::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $otherSchoolyear->id,
        'user_id' => $this->student->id,
        'import_user_id' => $this->admin->id,
    ]);
    $this->courseStudent->update([
        'user_id' => null,
        'import116_id' => $otherImport->id,
    ]);

    $this->getJson('/api/admin/teaching/course_student_entry_notification_recipients?'.http_build_query([
        'course_id' => $this->course->id,
        'user_id' => $this->student->id,
        'type' => 'V',
    ]))->assertForbidden();
});

test('linked import membership preserves recipient access for an active course student', function () {
    $this->courseStudent->update(['user_id' => null]);

    $this->getJson('/api/admin/teaching/course_student_entry_notification_recipients?'.http_build_query([
        'course_id' => $this->course->id,
        'user_id' => $this->student->id,
        'type' => 'V',
    ]))
        ->assertOk()
        ->assertJsonFragment([
            'recipient_label' => 'Maria Muster',
            'email' => 'mother@example.test',
        ]);
});

test('recipient previews return 403 for a same-school nonmember', function () {
    $nonmember = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);

    $this->getJson('/api/admin/teaching/course_student_entry_notification_recipients?'.http_build_query([
        'course_id' => $this->course->id,
        'user_id' => $nonmember->id,
        'type' => 'V',
    ]))->assertForbidden();
});

test('notification sends return 403 for a same-school nonmember entry', function () {
    Mail::fake();
    $nonmember = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'email' => 'nonmember@example.test',
    ]);
    $entry = TeachingCourseStudentEntry::query()->create([
        'teaching_course_id' => $this->course->id,
        'user_id' => $nonmember->id,
        'type' => 'V',
        'date' => '2026-10-20',
    ]);

    $this->postJson("/api/admin/teaching/course_student_entries/{$entry->id}/notifications", [
        'recipients' => [hash('sha256', 'student|nonmember@example.test')],
    ])->assertForbidden();

    Mail::assertNothingSent();
    $this->assertDatabaseCount('teaching_course_student_entry_notifications', 0);
});

test('selected recipients are emailed and their informed time is stored', function () {
    Mail::fake();
    Carbon::setTestNow('2026-10-20 14:35:00');
    $recipientKeys = [
        hash('sha256', 'parents|mother@example.test'),
        hash('sha256', 'student|student@example.test'),
    ];

    $this->postJson("/api/admin/teaching/course_student_entries/{$this->entry->id}/notifications", [
        'recipients' => $recipientKeys,
    ])
        ->assertOk()
        ->assertJsonPath('message', 'Die ausgewählten Personen wurden per E-Mail informiert.')
        ->assertJsonFragment([
            'email' => 'mother@example.test',
            'informed_at' => now()->toIso8601String(),
            'confirmed_at' => null,
        ]);

    Mail::assertSent(TeachingCourseStudentEntryNotificationMail::class, 2);
    Mail::assertSent(TeachingCourseStudentEntryNotificationMail::class, function ($mail) {
        return $mail->hasTo('mother@example.test')
            && str_contains($mail->confirmationUrl, '/teaching/entry-notifications/');
    });
    $this->assertDatabaseHas('teaching_course_student_entry_notifications', [
        'teaching_course_student_entry_id' => $this->entry->id,
        'recipient_type' => 'parents',
        'email' => 'mother@example.test',
        'informed_at' => '2026-10-20 14:35:00',
        'opened_at' => null,
        'confirmed_at' => null,
    ]);
});

test('a sent notification can be confirmed manually by an authorized teaching user', function () {
    Carbon::setTestNow('2026-10-20 15:05:00');
    $notification = TeachingCourseStudentEntryNotification::factory()->create([
        'teaching_course_student_entry_id' => $this->entry->id,
        'informed_at' => now()->subHour(),
        'confirmed_at' => null,
    ]);

    $this->patchJson("/api/admin/teaching/course_student_entries/{$this->entry->id}/notifications/{$notification->id}")
        ->assertOk()
        ->assertJsonPath('message', 'Die Bestätigung wurde manuell erfasst.')
        ->assertJsonFragment([
            'notification_id' => $notification->id,
            'confirmed_at' => now()->toIso8601String(),
            'confirmation_method' => 'manual',
            'confirmed_by' => $this->admin->full_name,
        ]);

    $notification->refresh();
    expect($notification->confirmed_at?->toDateTimeString())->toBe('2026-10-20 15:05:00')
        ->and($notification->confirmation_method)->toBe('manual')
        ->and($notification->confirmed_by_user_id)->toBe($this->admin->id)
        ->and($notification->confirmed_by_label)->toBe($this->admin->full_name);
});

test('manual confirmation rejects unsent notifications and notifications from another entry', function () {
    $unsentNotification = TeachingCourseStudentEntryNotification::factory()->create([
        'teaching_course_student_entry_id' => $this->entry->id,
        'informed_at' => null,
    ]);
    $otherEntry = TeachingCourseStudentEntry::query()->create([
        'teaching_course_id' => $this->course->id,
        'user_id' => $this->student->id,
        'type' => 'V',
        'date' => '2026-10-21',
    ]);
    $otherNotification = TeachingCourseStudentEntryNotification::factory()->create([
        'teaching_course_student_entry_id' => $otherEntry->id,
    ]);

    $this->patchJson("/api/admin/teaching/course_student_entries/{$this->entry->id}/notifications/{$unsentNotification->id}")
        ->assertUnprocessable();
    $this->patchJson("/api/admin/teaching/course_student_entries/{$this->entry->id}/notifications/{$otherNotification->id}")
        ->assertNotFound();

    expect($unsentNotification->fresh()->confirmed_at)->toBeNull()
        ->and($otherNotification->fresh()->confirmed_at)->toBeNull();
});

test('users without a teaching role cannot confirm notifications manually', function () {
    $notification = TeachingCourseStudentEntryNotification::factory()->create([
        'teaching_course_student_entry_id' => $this->entry->id,
    ]);
    $regularUser = User::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    $regularUser->assignRole('user');

    $this->actingAs($regularUser, 'sanctum')
        ->patchJson("/api/admin/teaching/course_student_entries/{$this->entry->id}/notifications/{$notification->id}")
        ->assertForbidden();

    expect($notification->fresh()->confirmed_at)->toBeNull();
});

test('a signed link requires the intended student account and stores the confirmation time', function () {
    $this->student->verifyCurrentMailbox($this->student->email);
    $notification = TeachingCourseStudentEntryNotification::query()->create([
        'teaching_course_student_entry_id' => $this->entry->id,
        'recipient_type' => 'student',
        'recipient_label' => 'Lena Muster',
        'email' => $this->student->email,
        'informed_at' => now()->subHour(),
    ]);
    $this->get(URL::signedRoute('teaching-entry-notifications.confirm.show', ['notification' => $notification]))
        ->assertForbidden();
    $expires = now()->addDay();
    $promptUrl = URL::temporarySignedRoute('teaching-entry-notifications.confirm.show', $expires, [
        'notification' => $notification,
    ]);

    $this->get($promptUrl)->assertForbidden()->assertSee('Anmeldung erforderlich');
    $this->actingAs($this->student)->withSession([RestrictModuleSession::SESSION_KEY => RestrictModuleSession::TEACHING]);
    $this->get($promptUrl)
        ->assertOk()
        ->assertSee('Empfang bestätigen')
        ->assertDontSee('Maria Muster')
        ->assertHeader('Referrer-Policy', 'no-referrer');
    expect($notification->fresh()->confirmed_at)->toBeNull();

    Carbon::setTestNow('2026-10-20 15:05:00');
    $actionUrl = URL::temporarySignedRoute('teaching-entry-notifications.confirm.store', $expires, [
        'notification' => $notification,
    ]);
    $this->post($actionUrl)
        ->assertOk()
        ->assertSee('Empfang bestätigt')
        ->assertDontSee('Maria Muster');
    $this->post($actionUrl)->assertGone();
    $this->get($promptUrl)->assertGone();

    $notification->refresh();
    expect($notification->confirmed_at?->toDateTimeString())->toBe('2026-10-20 15:05:00')
        ->and($notification->confirmation_method)->toBe('account')
        ->and($notification->confirmed_by_user_id)->toBe($this->student->id)
        ->and($notification->confirmed_by_label)->toBe($this->student->full_name);
});

test('the signed tracking image stores when the email was opened', function () {
    $notification = TeachingCourseStudentEntryNotification::query()->create([
        'teaching_course_student_entry_id' => $this->entry->id,
        'recipient_type' => 'student',
        'recipient_label' => 'Lena Muster',
        'email' => 'student@example.test',
        'informed_at' => now()->subMinute(),
    ]);
    Carbon::setTestNow('2026-10-20 14:50:00');
    $trackingUrl = URL::temporarySignedRoute('teaching-entry-notifications.open', now()->addHour(), [
        'notification' => $notification,
    ]);

    $this->get($trackingUrl)
        ->assertOk()
        ->assertHeader('Content-Type', 'image/gif');

    expect($notification->fresh()->opened_at?->toDateTimeString())->toBe('2026-10-20 14:50:00');
});

test('unsigned confirmation links and unavailable recipient keys are rejected', function () {
    $notification = TeachingCourseStudentEntryNotification::query()->create([
        'teaching_course_student_entry_id' => $this->entry->id,
        'recipient_type' => 'student',
        'recipient_label' => 'Lena Muster',
        'email' => 'student@example.test',
    ]);

    $this->get("/teaching/entry-notifications/{$notification->id}/confirm")->assertForbidden();
    $this->postJson("/api/admin/teaching/course_student_entries/{$this->entry->id}/notifications", [
        'recipients' => [str_repeat('a', 64)],
    ])->assertUnprocessable();
});

test('entries without configured notifications cannot expose or send recipients', function () {
    $this->definition->update([
        'has_notifications' => false,
        'notification_recipients' => [],
    ]);

    $this->getJson("/api/admin/teaching/course_student_entries/{$this->entry->id}/notifications")
        ->assertUnprocessable();
});
