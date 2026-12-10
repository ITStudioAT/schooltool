<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

class TeacherService
{
    public function create(int $schoolId, array $data): User
    {
        $short = trim((string) ($data['short'] ?? ''));
        if ($short !== '') {
            $shortExists = User::where('school_id', $schoolId)
                ->where('short', $short)
                ->exists();

            if ($shortExists) {
                abort(409, 'Das Kurzzeichen wird bereits verwendet');
            }

            $data['short'] = $short;
        } else {
            $data['short'] = null;
        }

        $emailExists = User::where('school_id', $schoolId)
            ->where('email', $data['email'])
            ->exists();

        if ($emailExists) {
            abort(409, 'Die E-Mail-Adresse wird bereits verwendet');
        }

        $data['school_id'] = $schoolId;
        $data['password'] = null;

        $user = User::create($data);
        $user->confirmed_at = now();
        $user->is_active = 1;
        $user->save();

        $user->assignRole('teacher');

        return $user;
    }

    public function update($authUser, array $data): User
    {
        $schoolId = $authUser->school_id;
        $user = User::findOrFail($data['id']);
        $short = trim((string) ($data['short'] ?? ''));

        if ($user->hasRole('super_admin')) {
            Gate::forUser($authUser)->authorize('update', [$user, $data['email']]);
        }

        if ($user->school_id !== $schoolId) {
            abort(401, 'Diese Änderung kann nicht durchgeführt werden.');
        }

        if ($short !== (string) ($user->short ?? '')) {
            if ($short !== '') {
                $shortExists = User::where('school_id', $schoolId)
                    ->whereNot('id', $data['id'])
                    ->where('short', $short)
                    ->exists();

                if ($shortExists) {
                    abort(409, 'Das Kurzzeichen des Lehrers existiert bereits.');
                }
            }
        }

        if ($data['email'] !== $user->email) {
            $emailExists = User::where('school_id', $schoolId)
                ->whereNot('id', $data['id'])
                ->where('email', $data['email'])
                ->exists();

            if ($emailExists) {
                abort(409, 'Die E-Mail des Lehrers existiert bereits.');
            }
        }

        $user->update([
            'short' => $short !== '' ? $short : null,
            'last_name' => $data['last_name'],
            'first_name' => $data['first_name'] ?? null,
            'email' => $data['email'],
        ]);

        return $user;
    }

    /** @return array{ids: list<int>, accounts: list<array>, eligible: Collection<int, User>, deletable_count: int, preview: string} */
    public function deletionPreview(User $actor, array $ids, bool $lock = false): array
    {
        ['ids' => $ids] = UserService::accountSelection($ids);
        $users = User::query()->where('school_id', $actor->school_id)
            ->whereIn('id', $ids)->with('roles')->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())->get();
        abort_unless($users->count() === count($ids), 403, 'Mindestens eine Lehrkraft gehört nicht zu Ihrer Schule.');

        $accounts = [];
        $state = [];
        $eligible = new Collection;
        foreach ($users as $user) {
            $deletable = $actor->isNot($user) && $this->canDeleteTeacher($user);
            $row = [
                'id' => $user->id,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'deletable' => $deletable,
            ];
            $accounts[] = $row;
            $state[] = [$row, $user->email, $user->roles->pluck('name')->sort()->values()->all()];
            if ($deletable) {
                $eligible->push($user);
            }
        }

        return [
            'ids' => $ids,
            'accounts' => $accounts,
            'eligible' => $eligible,
            'deletable_count' => $eligible->count(),
            'preview' => TeacherBulkActionPreview::fingerprint($actor, 'delete-teachers', $state),
        ];
    }

    /** @param Collection<int, User> $teachers */
    public function deleteTeachers(User $actor, Collection $teachers, UserService $accounts): void
    {
        foreach ($teachers as $teacher) {
            $accounts->recordDeletion($actor, $teacher);
            $teacher->syncRoles([]);
            $teacher->delete();
        }
    }

    private function canDeleteTeacher(User $user): bool
    {
        return $user->roles->count() === 1 && $user->hasRole('teacher') && ! $user->hasDependencies();
    }
}
