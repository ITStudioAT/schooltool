<?php

use App\Jobs\PrintRegisterExcelJob;
use App\Models\Register;
use App\Models\RegisterDate;
use App\Models\RegisterDateBooking;
use App\Models\School;
use App\Models\Schoolyear;
use App\Models\User;
use App\Notifications\StandardEmail;
use App\Services\PrintRegisterService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function sentRegisterExcelPath(): string
{
    return Notification::sent(new AnonymousNotifiable, StandardEmail::class)->sole()->attachments[0];
}

beforeEach(function () {
    // Clean up any existing Excel files BEFORE the test
    $excelDir = storage_path('app/private/excel');
    if (is_dir($excelDir)) {
        $files = glob($excelDir.'/*.xlsx');
        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    } else {
        mkdir($excelDir, 0775, true);
    }

    // Create test data
    $this->school = School::factory()->create([
        'long_name' => 'Test School Long Name',
        'short_name' => 'Test School',
        'logo' => 'test-logo.png',
    ]);

    $this->schoolyear = Schoolyear::factory()->create([
        'school_id' => $this->school->id,
    ]);

    $this->register = Register::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'name' => 'Test Register 2024',
    ]);

    $this->user = User::factory()->create([
        'first_name' => 'John',
        'last_name' => 'Doe',
        'email' => 'john.doe@example.com',
        'phone' => '1234567890',
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
    ]);
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $this->user->assignRole('admin');

    $this->data = [
        'register_id' => $this->register->id,
    ];
});

test('job rejects another school register before generating or notifying', function () {
    Notification::fake();
    $otherSchool = School::factory()->create();
    $otherSchoolyear = Schoolyear::factory()->create([
        'school_id' => $otherSchool->id,
    ]);
    $otherRegister = Register::factory()->create([
        'school_id' => $otherSchool->id,
        'schoolyear_id' => $otherSchoolyear->id,
    ]);

    $job = new PrintRegisterExcelJob($this->user, ['register_id' => $otherRegister->id]);

    expect(fn () => $job->handle())->toThrow(ModelNotFoundException::class);
    Notification::assertNothingSent();
});

afterEach(function () {
    // Clean up created Excel files AFTER the test
    $excelDir = storage_path('app/private/excel');
    if (is_dir($excelDir)) {
        $files = glob($excelDir.'/*.xlsx');
        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }
});

test('job can be instantiated', function () {
    $job = new PrintRegisterExcelJob($this->user, $this->data);

    expect($job)->toBeInstanceOf(PrintRegisterExcelJob::class)
        ->and($job->user)->toBe($this->user)
        ->and($job->data)->toBe($this->data);
});

test('job implements ShouldQueue interface', function () {
    $job = new PrintRegisterExcelJob($this->user, $this->data);

    expect($job)->toBeInstanceOf(ShouldQueue::class);
});

test('job can be dispatched to queue', function () {
    Queue::fake();

    PrintRegisterExcelJob::dispatch($this->user, $this->data);

    Queue::assertPushed(PrintRegisterExcelJob::class, function ($job) {
        return $job->user->id === $this->user->id
            && $job->data['register_id'] === $this->register->id;
    });
});

test('job sends notification email when handled', function () {
    Notification::fake();

    $job = new PrintRegisterExcelJob($this->user, $this->data);
    $job->handle();

    Notification::assertSentOnDemand(StandardEmail::class);
});

test('job notification contains correct email data', function () {
    Notification::fake();

    $job = new PrintRegisterExcelJob($this->user, $this->data);
    $job->handle();

    Notification::assertSentOnDemand(
        StandardEmail::class,
        function ($notification, $channels, $notifiable) {
            // Check email configuration
            expect($notification->data['from_address'])->toBe(config('schooltool.noreply_email'))
                ->and($notification->data['from_name'])->toBe($this->school->long_name)
                ->and($notification->data['subject'])->toContain($this->register->name)
                ->and($notification->data['subject'])->toContain('Excel-Datei')
                ->and($notification->data['markdown'])->toBe('mails.admin.sendPrint')
                ->and($notifiable->routes['mail'])->toBe($this->user->email);

            return true;
        }
    );
});

test('job uses PrintRegisterService to generate Excel file', function () {
    Notification::fake();

    $job = new PrintRegisterExcelJob($this->user, $this->data);
    $job->handle();

    expect(sentRegisterExcelPath())->toEndWith('.xlsx');
});

test('job retrieves correct register from data', function () {
    Notification::fake();

    $job = new PrintRegisterExcelJob($this->user, $this->data);
    $job->handle();

    // Verify the register exists and was used
    expect($this->register->fresh())->not->toBeNull()
        ->and($this->register->name)->toBe('Test Register 2024');
});

test('job accesses user selected school', function () {
    Notification::fake();

    $job = new PrintRegisterExcelJob($this->user, $this->data);
    $job->handle();

    expect($this->user->selectedSchool)->not->toBeNull()
        ->and($this->user->selectedSchool->id)->toBe($this->school->id)
        ->and($this->user->selectedSchool->long_name)->toBe('Test School Long Name');
});

test('job notification routes to correct email address', function () {
    Notification::fake();

    $job = new PrintRegisterExcelJob($this->user, $this->data);
    $job->handle();

    Notification::assertSentOnDemand(
        StandardEmail::class,
        function ($notification, $channels, $notifiable) {
            return $notifiable->routes['mail'] === 'john.doe@example.com';
        }
    );
});

test('job handles multiple register dates with bookings', function () {
    Notification::fake();

    // Create register dates
    $registerDate1 = RegisterDate::factory()->create([
        'register_id' => $this->register->id,
        'date' => now()->addDays(1),
        'from' => '08:00',
        'to' => '12:00',
        'supervisor' => 'Teacher A',
    ]);

    $registerDate2 = RegisterDate::factory()->create([
        'register_id' => $this->register->id,
        'date' => now()->addDays(2),
        'from' => '13:00',
        'to' => '17:00',
        'supervisor' => 'Teacher B',
    ]);

    // Create bookings with student data
    RegisterDateBooking::factory()->create([
        'register_date_id' => $registerDate1->id,
        'user_id' => $this->user->id,
        'student_first_name' => 'Max',
        'student_last_name' => 'Mustermann',
        'student_birthdate' => '2010-01-15',
    ]);

    RegisterDateBooking::factory()->create([
        'register_date_id' => $registerDate2->id,
        'user_id' => $this->user->id,
        'student_first_name' => 'Emma',
        'student_last_name' => 'Schmidt',
        'student_birthdate' => '2011-05-20',
    ]);

    $job = new PrintRegisterExcelJob($this->user, $this->data);
    $job->handle();

    // Verify bookings were created and job completed
    expect($this->register->bookings()->count())->toBe(2);
});

test('job attaches Excel file to notification', function () {
    Notification::fake();

    $job = new PrintRegisterExcelJob($this->user, $this->data);
    $job->handle();

    Notification::assertSentOnDemand(
        StandardEmail::class,
        function ($notification) {
            return is_array($notification->attachments) && count($notification->attachments) > 0;
        }
    );
});

test('job uses school logo in email', function () {
    Notification::fake();

    $job = new PrintRegisterExcelJob($this->user, $this->data);
    $job->handle();

    Notification::assertSentOnDemand(
        StandardEmail::class,
        function ($notification) {
            $expectedLogoPath = asset('/storage/images/'.$this->school->logo);

            return $notification->data['logo'] === $expectedLogoPath;
        }
    );
});

test('job throws exception when register not found', function () {
    Notification::fake();

    $invalidData = ['register_id' => 99999];

    $job = new PrintRegisterExcelJob($this->user, $invalidData);

    expect(fn () => $job->handle())
        ->toThrow(ModelNotFoundException::class);
});

test('job can be serialized and unserialized', function () {
    $job = new PrintRegisterExcelJob($this->user, $this->data);

    $serialized = serialize($job);
    $unserialized = unserialize($serialized, ['allowed_classes' => true]);

    expect($unserialized)->toBeInstanceOf(PrintRegisterExcelJob::class)
        ->and($unserialized->data)->toBe($this->data);
});

test('job subject line includes register name and Excel indicator', function () {
    Notification::fake();

    $job = new PrintRegisterExcelJob($this->user, $this->data);
    $job->handle();

    Notification::assertSentOnDemand(
        StandardEmail::class,
        function ($notification) {
            $subject = $notification->data['subject'];

            return str_contains($subject, 'Test Register 2024')
                && str_contains($subject, 'Excel-Datei');
        }
    );
});

test('job creates Excel file with correct filename format', function () {
    Notification::fake();

    $job = new PrintRegisterExcelJob($this->user, $this->data);
    $job->handle();

    $filename = basename(sentRegisterExcelPath());
    expect($filename)->toContain('test_register_2024')
        ->and($filename)->toEndWith('.xlsx');
});

test('job generates Excel file in correct directory', function () {
    Notification::fake();

    $job = new PrintRegisterExcelJob($this->user, $this->data);
    $job->handle();

    $filePath = sentRegisterExcelPath();
    expect(dirname(dirname($filePath)))->toBe(storage_path('app/private/excel'))
        ->and(is_dir(dirname($filePath)))->toBeFalse();
});

test('job handles empty register with no bookings', function () {
    Notification::fake();

    $job = new PrintRegisterExcelJob($this->user, $this->data);
    $job->handle();

    // Should complete successfully even with no bookings
    Notification::assertSentOnDemand(StandardEmail::class);

    expect(file_exists(sentRegisterExcelPath()))->toBeFalse();
});

test('job delivers its existing attachment through the array mailer and removes it immediately afterwards', function () {
    config(['mail.default' => 'array']);
    Queue::fake();
    $attachment = null;
    Event::listen(NotificationSending::class, function (NotificationSending $event) use (&$attachment): void {
        $attachment = $event->notification->attachments[0];
        expect(is_file($attachment))->toBeTrue()
            ->and(filesize($attachment))->toBeGreaterThan(0);
    });

    // Create a booking with full data
    $registerDate = RegisterDate::factory()->create([
        'register_id' => $this->register->id,
        'date' => '2024-12-01',
        'from' => '09:00',
        'to' => '15:00',
        'supervisor' => 'Mrs. Smith',
    ]);

    RegisterDateBooking::factory()->create([
        'register_date_id' => $registerDate->id,
        'user_id' => $this->user->id,
        'student_first_name' => 'Sophie',
        'student_last_name' => 'Mueller',
        'student_birthdate' => '2012-03-10',
    ]);

    $job = new PrintRegisterExcelJob($this->user, $this->data);
    $job->handle();

    expect($attachment)->toBeString()
        ->and(file_exists($attachment))->toBeFalse()
        ->and(is_dir(dirname($attachment)))->toBeFalse();
    Queue::assertNothingPushed();
});

test('job uses correct email template', function () {
    Notification::fake();

    $job = new PrintRegisterExcelJob($this->user, $this->data);
    $job->handle();

    Notification::assertSentOnDemand(
        StandardEmail::class,
        function ($notification) {
            return $notification->data['markdown'] === 'mails.admin.sendPrint';
        }
    );
});

test('job handles register with special characters in name', function () {
    Notification::fake();

    // Create register with special characters
    $specialRegister = Register::factory()->create([
        'school_id' => $this->school->id,
        'schoolyear_id' => $this->schoolyear->id,
        'name' => 'Spezial-Register: Klasse 5/A (Gruppe 2024)',
    ]);

    $data = ['register_id' => $specialRegister->id];

    $job = new PrintRegisterExcelJob($this->user, $data);
    $job->handle();

    Notification::assertSentOnDemand(StandardEmail::class);

    expect(basename(sentRegisterExcelPath()))->toStartWith('spezial_register_klasse_5a_gruppe_2024_');
});

test('job attaches file with correct path', function () {
    Notification::fake();

    $job = new PrintRegisterExcelJob($this->user, $this->data);
    $job->handle();

    Notification::assertSentOnDemand(
        StandardEmail::class,
        function ($notification) {
            if (! is_array($notification->attachments) || count($notification->attachments) === 0) {
                return false;
            }

            $attachmentPath = $notification->attachments[0];

            return str_contains($attachmentPath, 'app/private/excel') && ! file_exists($attachmentPath);
        }
    );
});

test('export checks the current account again after rendering and removes the file when access was revoked', function () {
    Notification::fake();
    $service = app(PrintRegisterService::class);
    $path = null;

    expect(function () use ($service, &$path): void {
        $service->sendExport($this->user->id, $this->register->id, function (Register $register) use ($service, &$path): string {
            $path = $service->printExcel($register);
            $this->user->forceFill(['is_active' => false])->save();

            return $path;
        }, 'Excel-Datei');
    })->toThrow(HttpException::class);

    expect($path)->toBeString()->and(file_exists($path))->toBeFalse();
    Notification::assertNothingSent();
});

test('a queued export is rejected before rendering if the account was suspended', function () {
    Notification::fake();
    $job = new PrintRegisterExcelJob($this->user, $this->data);
    $this->user->forceFill(['is_active' => false])->save();

    expect(fn () => $job->handle())->toThrow(HttpException::class);
    Notification::assertNothingSent();
    expect(glob(storage_path('app/private/excel').'/*', GLOB_ONLYDIR))->toBe([]);
});

test('a legacy queued register notification cannot send an unchecked attachment', function () {
    $legacy = new StandardEmail(['markdown' => 'mails.admin.sendPrint'], ['previous-export.xlsx']);

    expect($legacy->shouldSend(new AnonymousNotifiable, 'mail'))->toBeFalse();
});
