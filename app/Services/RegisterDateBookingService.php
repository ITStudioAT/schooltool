<?php

namespace App\Services;

use App\Models\Register;
use App\Models\RegisterDate;
use App\Models\RegisterDateBooking;
use App\Models\School;
use App\Models\User;
use App\Notifications\StandardEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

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

    public function bookingContact(User $actor, string $email): ?User
    {
        return $this->bookingContacts($actor)->where('email', $email)->first();
    }

    public function updateOrCreateUser(User $actor, array $validated): User
    {
        return DB::transaction(function () use ($actor, $validated): User {
            $contacts = $this->bookingContacts($actor);
            $details = Arr::only($validated, ['first_name', 'last_name', 'phone']);
            $identity = ['school_id' => $actor->school_id, 'email' => $validated['email']];
            $user = User::query()->where($identity)->lockForUpdate()->first()
                ?? User::query()->createOrFirst($identity, $details + [
                    'register_id' => $actor->register_id,
                    'password' => null,
                ]);

            if ($user->wasRecentlyCreated) {
                $user->forceFill(['confirmed_at' => now(), 'is_active' => true])->save();
            } else {
                if (! $contacts->whereKey($user->id)->exists()) {
                    throw ValidationException::withMessages([
                        'email' => 'Dieser Kontakt ist dem Anmeldeverfahren nicht zugeordnet.',
                    ]);
                }

                if ((int) $user->register_id === (int) $actor->register_id
                    && $user->roles()->where('name', '!=', 'register_user')->doesntExist()) {
                    $user->update($details);
                }
            }

            $user->assignRole('register_user');

            return $user;
        }, attempts: 3);
    }

    /** @return Builder<User> */
    private function bookingContacts(User $actor): Builder
    {
        Register::query()
            ->where('school_id', $actor->school_id)
            ->where('schoolyear_id', $actor->schoolyear_id)
            ->findOrFail($actor->register_id);

        return User::query()
            ->where('school_id', $actor->school_id)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $linked) => $linked
                    ->where('register_id', $actor->register_id)
                    ->role('register_user')
                    ->whereDoesntHave('roles', fn (Builder $roles) => $roles->whereIn('name', ['super_admin', 'admin', 'register_admin'])))
                ->orWhereHas('registerDateBookings', fn (Builder $bookings) => $this->scopeBookings($bookings, $actor)));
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
