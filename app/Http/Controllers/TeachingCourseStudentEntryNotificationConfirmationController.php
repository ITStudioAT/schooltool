<?php

namespace App\Http\Controllers;

use App\Models\TeachingCourseStudentEntryNotification;
use App\Models\User;
use App\Services\ParentStudentAccessService;
use App\Services\SchoolToolModuleStatusService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;

class TeachingCourseStudentEntryNotificationConfirmationController extends Controller
{
    public function __construct(private ParentStudentAccessService $parents) {}

    public function open(Request $request, TeachingCourseStudentEntryNotification $notification): Response
    {
        $this->validExpiry($request);
        TeachingCourseStudentEntryNotification::whereKey($notification->id)->whereNull('opened_at')->update(['opened_at' => now()]);

        return response(base64_decode('R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw=='))
            ->header('Content-Type', 'image/gif')
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    public function show(Request $request, TeachingCourseStudentEntryNotification $notification): Response
    {
        $expiresAt = $this->validExpiry($request);
        if ($this->recipient($request, $notification) === null) {
            return $this->confirmationResponse([
                'title' => 'Anmeldung erforderlich',
                'subtitle' => null,
                'text' => 'Melden Sie sich mit dem Empfängerkonto an. Verwenden Sie beim Schülerzugang bei Bedarf die Anmeldung per E-Mail-Code. Wählen Sie beim Elternzugang das betreffende Kind. Öffnen Sie danach den Bestätigungslink erneut.',
                'status' => 'EMPFÄNGER PRÜFEN',
                'form_url' => null,
                'button_label' => null,
                'back_url' => $notification->recipient_type === 'class_teacher' ? '/admin/login' : '/student',
                'back_label' => 'Zur Anmeldung',
            ], 403);
        }
        abort_if($notification->confirmed_at, 410, 'Der Bestätigungslink wurde bereits verwendet.');

        return $this->confirmationResponse([
            'title' => 'Empfang bestätigen',
            'subtitle' => null,
            'text' => 'Bitte bestätigen Sie, dass Sie diese Verständigung erhalten haben.',
            'status' => 'BESTÄTIGUNG ERFORDERLICH',
            'form_url' => URL::temporarySignedRoute('teaching-entry-notifications.confirm.store', $expiresAt, [
                'notification' => $notification,
            ]),
            'button_label' => 'Empfang bestätigen',
            'back_url' => null,
        ]);
    }

    public function store(Request $request, TeachingCourseStudentEntryNotification $notification): Response
    {
        $this->validExpiry($request);
        $recipient = $this->recipient($request, $notification);
        abort_unless($recipient !== null, 403, 'Bitte melden Sie sich mit dem vorgesehenen Empfängerkonto an.');
        $confirmed = TeachingCourseStudentEntryNotification::whereKey($notification->id)->whereNull('confirmed_at')
            ->update([
                'confirmed_at' => now(),
                'confirmation_method' => 'account',
                'confirmed_by_user_id' => $recipient['user_id'],
                'confirmed_by_label' => $recipient['label'],
            ]);
        abort_unless($confirmed === 1, 410, 'Der Bestätigungslink wurde bereits verwendet.');

        return $this->confirmationResponse([
            'title' => 'Empfang bestätigt',
            'subtitle' => null,
            'text' => 'Vielen Dank. Ihre Bestätigung wurde gespeichert.',
            'status' => 'BESTÄTIGT',
            'form_url' => null,
            'button_label' => null,
            'back_url' => null,
        ]);
    }

    /** @return array{user_id: int|null, label: string|null}|null */
    private function recipient(Request $request, TeachingCourseStudentEntryNotification $notification): ?array
    {
        $entry = $notification->teachingCourseStudentEntry;
        $student = $entry?->user;
        $course = $entry?->teachingCourse;
        $address = mb_strtolower(trim((string) $notification->email));
        if (! $student || ! $course || $address === '') {
            return null;
        }

        if ($notification->recipient_type === 'parents') {
            return app(SchoolToolModuleStatusService::class)->rolloutDecision('teaching', null) !== false
                && $this->parents->matchesVerifiedRecipient($student, $address, (int) $course->school_id, (int) $course->schoolyear_id)
                ? ['user_id' => null, 'label' => $notification->recipient_label]
                : null;
        }

        $user = $request->user();
        if (! $user instanceof User || $user->isExplicitlyInactive() || (int) $user->school_id !== (int) $course->school_id
            || app(SchoolToolModuleStatusService::class)->rolloutDecision('teaching', $user) === false
            || ! $user->hasCurrentMailboxProof() || mb_strtolower(trim((string) $user->email)) !== $address) {
            return null;
        }

        $authorized = match ($notification->recipient_type) {
            'student' => $user->is($student) && $user->hasRole('student'),
            'class_teacher' => $user->hasAnyRole(['teacher', 'teaching_admin', 'admin']),
            default => false,
        };

        return $authorized ? ['user_id' => $user->id, 'label' => $user->full_name] : null;
    }

    private function validExpiry(Request $request): int
    {
        $expiresAt = (int) $request->query('expires');
        abort_if($expiresAt <= now()->timestamp, 403, 'Der Link ist abgelaufen.');

        return $expiresAt;
    }

    private function confirmationResponse(array $data, int $status = 200): Response
    {
        return response()->view('homepage.restaurant-approval-response', $data, $status)
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
