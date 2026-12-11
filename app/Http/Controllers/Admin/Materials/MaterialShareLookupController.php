<?php

namespace App\Http\Controllers\Admin\Materials;

use App\Http\Controllers\Controller;
use App\Models\School;
use App\Models\User;
use App\Services\Materials\MaterialShareConsent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MaterialShareLookupController extends Controller
{
    public function users(Request $request): JsonResponse
    {
        $authUser = $this->materialsShareUser();

        $search = trim((string) $request->query('search', ''));
        if ($search === '') {
            return response()->json(['data' => []]);
        }

        $tokens = preg_split('/\s+/', $search) ?: [];

        $rows = User::query()
            ->where('school_id', (int) $authUser->school_id)
            ->whereKeyNot((int) $authUser->id)
            ->whereHas('roles', function ($query) {
                $query->whereIn('name', $this->materialsAccessRoleNames());
            })
            ->where(function ($query) use ($search, $tokens) {
                $like = '%'.$search.'%';
                $query
                    ->where('email', 'like', $like)
                    ->orWhere('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like)
                    ->orWhere('short', 'like', $like);

                foreach ($tokens as $token) {
                    $token = trim((string) $token);
                    if ($token === '') {
                        continue;
                    }

                    $query->orWhere('first_name', 'like', '%'.$token.'%')
                        ->orWhere('last_name', 'like', '%'.$token.'%')
                        ->orWhere('short', 'like', '%'.$token.'%');
                }
            })
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->limit(25)
            ->get(['id', 'first_name', 'last_name', 'short', 'email']);

        return response()->json([
            'data' => $rows->map(function (User $user) {
                $fullName = trim((string) (($user->last_name ?? '').' '.($user->first_name ?? '')));

                return [
                    'id' => (int) $user->id,
                    'label' => $fullName !== '' ? $fullName : ($user->email ?: 'Benutzer'),
                    'first_name' => (string) ($user->first_name ?? ''),
                    'last_name' => (string) ($user->last_name ?? ''),
                    'short' => (string) ($user->short ?? ''),
                    'email' => (string) ($user->email ?? ''),
                ];
            })->values(),
        ]);
    }

    public function schools(): JsonResponse
    {
        $authUser = $this->materialsShareUser();

        $schools = School::query()
            ->where('id', '!=', (int) $authUser->school_id)
            ->orderBy('long_name')
            ->get(['id', 'long_name', 'short_name']);

        return response()->json([
            'data' => $schools->map(function (School $school) {
                $label = trim((string) ($school->long_name ?: $school->short_name ?: 'Schule'));

                return [
                    'id' => (int) $school->id,
                    'label' => $label,
                    'long_name' => (string) ($school->long_name ?? ''),
                    'short_name' => (string) ($school->short_name ?? ''),
                ];
            })->values(),
        ]);
    }

    public function issueExternalConsent(MaterialShareConsent $consent): JsonResponse
    {
        $authUser = $this->materialsShareUser();

        return response()->json(['data' => ['code' => $consent->issue($authUser)]], 201);
    }

    public function externalUser(Request $request, MaterialShareConsent $consent): JsonResponse
    {
        $authUser = $this->materialsShareUser();
        $data = $request->validate(['consent_code' => ['required', 'string', 'regex:/\A[A-Za-z0-9]{32}\z/']]);
        $user = $consent->recipient($authUser, $data['consent_code']);
        $fullName = trim((string) (($user->last_name ?? '').' '.($user->first_name ?? '')));

        return response()->json([
            'data' => [
                'school_label' => trim((string) ($user->selectedSchool?->long_name ?: $user->selectedSchool?->short_name)),
                'label' => $fullName !== '' ? $fullName : 'Freigegebener Kontakt',
            ],
        ]);
    }

    private function materialsShareUser(): User
    {
        $authUser = $this->userHasRole(['admin', 'materials_admin', 'materials_moderator']);
        if (! $authUser instanceof User) {
            abort(403, 'Sie haben keine Berechtigung');
        }

        return $authUser;
    }

    /**
     * @return array<int, string>
     */
    private function materialsAccessRoleNames(): array
    {
        return [
            'super_admin',
            'admin',
            'materials_admin',
            'materials_moderator',
        ];
    }
}
