<?php

namespace App\Services;

use App\Models\RegisterDate;
use App\Models\RegisterDateBooking;
use App\Models\School;
use App\Models\User;
use App\Notifications\StandardEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class RegisterDateBookingService
{
    public function adminDates(User $user): Builder
    {
        return RegisterDate::query()
            ->where('school_id', $user->school_id)
            ->where('schoolyear_id', $user->schoolyear_id)
            ->where('register_id', $user->register_id)
            ->with(['bookings' => fn ($query) => $this->scopeBookings($query, $user)
                ->with(['user' => fn ($query) => $query->where('school_id', $user->school_id)])]);
    }

    public function scopeBookings(Builder|Relation $query, User $user): Builder|Relation
    {
        return $query->where('school_id', $user->school_id)
            ->where('schoolyear_id', $user->schoolyear_id)
            ->where('register_id', $user->register_id);
    }

    public function deleteBookings(User $user, array $bookingIds, bool $notify, bool $enforceOwnership = false): void
    {
        $bookingIds = array_unique(array_map('intval', $bookingIds));
        $bookings = DB::transaction(function () use ($user, $bookingIds, $enforceOwnership) {
            $bookings = RegisterDateBooking::query()
                ->where('school_id', $user->school_id)
                ->where('register_id', $user->register_id)
                ->whereHas('user', fn ($query) => $query->where('school_id', $user->school_id))
                ->when($enforceOwnership, fn ($query) => $query->where('user_id', $user->id))
                ->whereIn('id', $bookingIds)
                ->with(['register', 'registerDate', 'user'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            abort_unless($bookings->count() === count($bookingIds), 404);

            foreach ($bookings as $booking) {
                $booking->delete();
            }

            return $bookings;
        });

        if (! $notify || $bookings->isEmpty()) {
            return;
        }

        $school = School::findOrFail($user->school_id);
        $mail = [
            'from_address' => config('schooltool.noreply_email'),
            'from_name' => $school->long_name,
            'logo' => asset('/storage/images/'.$school->logo),
            'subject' => 'Stornierung Termin',
            'markdown' => 'mails.admin.deleteRegisterDateBooking',
        ];

        foreach ($bookings as $booking) {
            $mail['register_name'] = $booking->register->name;
            $mail['student_last_name'] = $booking->student_last_name;
            $mail['student_first_name'] = $booking->student_first_name;
            $mail['note'] = $booking->note;
            $mail['siblings'] = $booking->siblings ?? [];
            $mail['date'] = $booking->registerDate->date;
            $mail['from'] = $booking->registerDate->from;
            $mail['to'] = $booking->registerDate->to;
            Notification::route('mail', EmailAliasResolver::resolveConfigured($booking->user->email))->notify((new StandardEmail($mail))->afterCommit());
        }
    }

    public function updateOrCreateUser($school_id, $validated): User
    {
        $user = User::where('school_id', $school_id)->where('email', $validated['email'])->first();
        if (! $user) {
            $validated['school_id'] = $school_id;
            $validated['password'] = null;
            $user = User::create($validated);

            $user->confirmed_at = now();
            $user->is_active = 1;
            $user->save();
        } else {
            if ($user->roles()->where('name', '!=', 'register_user')->doesntExist()) {
                $user->update($validated);
            }
        }
        $user->assignRole('register_user');

        return $user;
    }

    public function createBooking($school_id, $schoolyear_id, $register_id, $user_id, $validated): RegisterDateBooking
    {
        RegisterDate::query()->where('school_id', $school_id)
            ->where('schoolyear_id', $schoolyear_id)->where('register_id', $register_id)
            ->findOrFail($validated['register_date_id']);

        $validated['school_id'] = $school_id;
        $validated['schoolyear_id'] = $schoolyear_id;
        $validated['register_id'] = $register_id;
        $validated['user_id'] = $user_id;

        $is_notify = $validated['is_notify'] ?? false;
        unset($validated['is_notify']);

        $booking = RegisterDateBooking::create($validated);

        $school = $booking->school;

        if ($is_notify) {

            $mail = [
                'from_address' => config('schooltool.noreply_email'),
                'from_name' => $school->long_name,
                'logo' => asset('/storage/images/'.$school->logo),
                'subject' => 'Buchung Termin',
                'markdown' => 'mails.admin.bookRegisterDateBooking',
            ];

            $mail['register_name'] = $booking->register->name;
            $mail['student_last_name'] = $booking->student_last_name;
            $mail['student_first_name'] = $booking->student_first_name;
            $mail['note'] = $booking->note;
            $mail['siblings'] = $booking->siblings ?? [];
            $mail['date'] = $booking->registerDate->date;
            $mail['from'] = $booking->registerDate->from;
            $mail['to'] = $booking->registerDate->to;
            Notification::route('mail', EmailAliasResolver::resolveConfigured($booking->user->email))->notify(new StandardEmail($mail));
        }

        return $booking;
    }
}
