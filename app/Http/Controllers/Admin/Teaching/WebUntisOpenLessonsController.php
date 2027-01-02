<?php

namespace App\Http\Controllers\Admin\Teaching;

use App\Http\Controllers\Controller;
use App\Models\TeachingCourse;
use App\Models\User;
use App\Services\WebUntisClassAdministration;
use App\Services\WebUntisCourseStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Lab404\Impersonate\Services\ImpersonateManager;

class WebUntisOpenLessonsController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(
        Request $request,
        WebUntisClassAdministration $webUntis,
        WebUntisCourseStatus $courseStatus,
        ImpersonateManager $impersonation,
    ): JsonResponse {
        $user = $this->actor($request, $impersonation);

        $schoolUrl = $webUntis->schoolUrl($user);
        abort_if($schoolUrl === null, 422, 'Für diese Schule ist kein WebUntis-Zugang eingerichtet.');
        $schoolyear = $webUntis->schoolyear($user);
        $from = substr((string) $schoolyear->from, 0, 10);
        $until = substr((string) $schoolyear->until, 0, 10);
        $today = now('Europe/Vienna')->toDateString();
        abort_unless($from !== '' && $from <= $today && $today <= $until, 422, 'Wähle das laufende Schuljahr.');

        $headers = ['Cache-Control' => 'private, no-store'];
        $ciphertext = ['required', 'string', 'size:344', 'regex:/\A[A-Za-z0-9+\/]{342}==\z/'];
        $validated = $request->validate([
            'course_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'login' => ['sometimes', 'required', 'array:id,encryptedUsername,encryptedPassword'],
            'login.id' => ['required_with:login', 'uuid'],
            'login.encryptedUsername' => ['required_with:login', 'array', 'list', 'min:1', 'max:13'],
            'login.encryptedUsername.*' => $ciphertext,
            'login.encryptedPassword' => ['required_with:login', 'array', 'list', 'min:1', 'max:13'],
            'login.encryptedPassword.*' => $ciphertext,
        ]);
        $course = isset($validated['course_id']) ? $this->course((int) $validated['course_id'], $user) : null;
        $login = $validated['login'] ?? null;
        $binding = hash('sha256', json_encode([
            $request->session()->getId(), $user->id, $user->school_id, $schoolyear->id, $schoolUrl, $course?->id,
        ], JSON_THROW_ON_ERROR));
        $cache = Cache::store('file');
        $attempt = null;
        if ($login !== null) {
            $cacheKey = "webuntis-open-lessons-login:$binding:{$login['id']}";
            $stored = $cache->lock("{$cacheKey}:lock", 5)->get(fn () => $cache->pull($cacheKey));
            if (is_string($stored)) {
                $attempt = [
                    'privateKey' => Crypt::decryptString($stored),
                    'encryptedUsername' => $login['encryptedUsername'],
                    'encryptedPassword' => $login['encryptedPassword'],
                ];
            }
        }

        $result = $course ? $courseStatus->sync($user, $course, $attempt) : $courseStatus->syncOpenEntries($user, $attempt);
        if (($result['status'] ?? null) === 'login_required' && isset($result['publicKey'], $result['privateKey'])) {
            $id = (string) Str::uuid();
            $stored = $cache->put(
                "webuntis-open-lessons-login:$binding:$id",
                Crypt::encryptString($result['privateKey']),
                now()->addMinutes(3),
            );
            abort_unless($stored, 503, 'Die WebUntis-Anmeldung ist momentan nicht verfügbar.');

            return response()->json([
                'login' => ['id' => $id, 'key' => $result['publicKey']],
                'message' => $result['message'],
            ], headers: $headers);
        }
        abort_unless(
            $result['ok'],
            ($result['status'] ?? null) === 'busy' ? 409 : 502,
            $result['message'] ?? 'Die offenen Einträge konnten nicht abgefragt werden.',
        );

        return response()->json($result, headers: $headers);
    }

    public function login(Request $request, ImpersonateManager $impersonation): Response
    {
        $user = $this->actor($request, $impersonation);
        $query = $request->validate(['course_id' => ['sometimes', 'required', 'integer', 'min:1']]);
        $course = isset($query['course_id']) ? $this->course((int) $query['course_id'], $user) : null;

        return response()->view('admin.webuntis-stoff-login', ['openLessons' => true, 'courseId' => $course?->id], headers: [
            'Cache-Control' => 'private, no-store',
            'X-Frame-Options' => 'DENY',
        ]);
    }

    private function course(int $id, User $user): TeachingCourse
    {
        $course = TeachingCourse::query()->findOrFail($id);
        $this->authorizeTeachingCourseAccess($course, $user);
        abort_unless((int) $course->user_id === (int) $user->id, 403);

        return $course;
    }

    private function actor(Request $request, ImpersonateManager $impersonation): User
    {
        abort_unless($this->isLocalRequest($request), 404);
        $user = $request->user('web');
        abort_unless(
            $user instanceof User && ! $user->isExplicitlyInactive() && ! $impersonation->isImpersonating(),
            403,
        );

        return $user;
    }

    private function isLocalRequest(Request $request): bool
    {
        foreach ($request->headers->keys() as $header) {
            if (str_starts_with($header, 'x-forwarded-') || in_array($header, ['forwarded', 'via', 'x-real-ip', 'cf-connecting-ip'], true)) {
                return false;
            }
        }

        return app()->isLocal()
            && in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            && in_array($request->server('SERVER_ADDR') ?? $request->server('SERVER_NAME'), ['127.0.0.1', '::1', '[::1]', 'localhost'], true)
            && preg_match('/\A(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]{1,5})?\z/i', (string) $request->server('HTTP_HOST')) === 1;
    }
}
