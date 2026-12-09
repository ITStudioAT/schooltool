<?php

namespace App\Http\Controllers;

use App\Models\TeachingCourseStudentEntryNotification;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;

class TeachingCourseStudentEntryNotificationConfirmationController extends Controller
{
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
        $confirmed = TeachingCourseStudentEntryNotification::whereKey($notification->id)->whereNull('confirmed_at')
            ->update([
                'confirmed_at' => now(),
                'confirmation_method' => 'email',
                'confirmed_by_user_id' => null,
                'confirmed_by_label' => null,
            ]);
        abort_unless($confirmed === 1, 410, 'Der Bestätigungslink wurde bereits verwendet.');

        return $this->confirmationResponse([
            'title' => 'Empfang bestätigt',
            'subtitle' => null,
            'text' => 'Vielen Dank. Die Bestätigung über den E-Mail-Link wurde gespeichert.',
            'status' => 'BESTÄTIGT',
            'form_url' => null,
            'button_label' => null,
            'back_url' => null,
        ]);
    }

    private function validExpiry(Request $request): int
    {
        $expiresAt = (int) $request->query('expires');
        abort_if($expiresAt <= now()->timestamp, 403, 'Der Link ist abgelaufen.');

        return $expiresAt;
    }

    private function confirmationResponse(array $data): Response
    {
        return response()->view('homepage.restaurant-approval-response', $data)
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
