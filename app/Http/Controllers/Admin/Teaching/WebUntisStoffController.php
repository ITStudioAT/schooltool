<?php

namespace App\Http\Controllers\Admin\Teaching;

use App\Http\Controllers\Controller;
use App\Models\TeachingCourseDate;
use App\Models\User;
use App\Services\WebUntisStoffDispatch;
use App\Services\WebUntisStoffService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Lab404\Impersonate\Services\ImpersonateManager;

class WebUntisStoffController extends Controller
{
    public function __invoke(
        Request $request,
        TeachingCourseDate $courseDate,
        ImpersonateManager $impersonation,
        WebUntisStoffService $transfer,
        WebUntisStoffDispatch $dispatch,
    ): JsonResponse {
        $user = $this->actor($request, $courseDate, $impersonation);
        $validated = $request->validate(['savedContent' => ['present', 'nullable', 'string', 'max:4096']]);
        abort_unless(
            (string) $validated['savedContent'] === (string) $courseDate->content,
            409,
            'Der Stoff wurde zwischenzeitlich geändert. Bitte den Termin neu öffnen.',
        );

        $snapshot = $dispatch->snapshot($courseDate);
        if (app()->isProduction()) {
            return response()->json($dispatch->start($user, $courseDate, $snapshot['revision']), 202, ['Cache-Control' => 'private, no-store']);
        }

        return response()->json($transfer->run($user, $snapshot['url'], $snapshot['lesson']), headers: ['Cache-Control' => 'private, no-store']);
    }

    public function status(Request $request, TeachingCourseDate $courseDate, ImpersonateManager $impersonation, WebUntisStoffDispatch $dispatch): JsonResponse
    {
        $user = $this->actor($request, $courseDate, $impersonation);

        return response()->json($dispatch->status(
            $user->id, $courseDate->id, $request->boolean('frame'), $request->boolean('preferForm'),
        ), headers: ['Cache-Control' => 'private, no-store']);
    }

    public function login(Request $request, TeachingCourseDate $courseDate, ImpersonateManager $impersonation, WebUntisStoffDispatch $dispatch): Response
    {
        $user = $this->actor($request, $courseDate, $impersonation);
        $operation = $request->validate(['operation' => ['required', 'uuid']])['operation'];
        abort_unless(($dispatch->status($user->id, $courseDate->id)['id'] ?? null) === $operation, 404);

        return response()->view('admin.webuntis-stoff-login', [
            'courseDateId' => $courseDate->id,
            'operation' => $operation,
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function input(Request $request, TeachingCourseDate $courseDate, ImpersonateManager $impersonation, WebUntisStoffDispatch $dispatch): JsonResponse
    {
        $user = $this->actor($request, $courseDate, $impersonation);
        abort_unless(WebUntisStoffService::onlineAvailable(), 404);
        $ciphertext = ['string', 'size:344', 'regex:/\A[A-Za-z0-9+\/]+={0,2}\z/'];
        $validated = $request->validate([
            'id' => ['required', 'uuid'],
            'type' => ['required', 'in:click,key,text,credentials'],
            'x' => ['required_if:type,click', 'integer', 'between:0,1023'],
            'y' => ['required_if:type,click', 'integer', 'between:0,767'],
            'key' => ['required_if:type,key', 'string', 'in:Tab,Shift+Tab,Enter,Escape,Backspace,Delete,Home,End,ArrowLeft,ArrowRight,ArrowUp,ArrowDown,Space,ControlOrMeta+a'],
            'encrypted' => ['required_if:type,text', ...$ciphertext],
            'encryptedUsername' => ['required_if:type,credentials', 'array', 'list', 'min:1', 'max:10'],
            'encryptedUsername.*' => ['required', ...$ciphertext],
            'encryptedPassword' => ['required_if:type,credentials', 'array', 'list', 'min:1', 'max:10'],
            'encryptedPassword.*' => ['required', ...$ciphertext],
        ]);
        $id = $validated['id'];
        unset($validated['id']);
        abort_unless($dispatch->input($user->id, $courseDate->id, $id, $validated), 409, 'Die WebUntis-Anmeldeansicht ist gerade beschäftigt.');

        return response()->json(['ok' => true], headers: ['Cache-Control' => 'private, no-store']);
    }

    private function actor(Request $request, TeachingCourseDate $courseDate, ImpersonateManager $impersonation): User
    {
        if (app()->isProduction()) {
            abort_unless(WebUntisStoffService::onlineAvailable(), 503, 'Die Online-Stoffübertragung ist noch nicht verfügbar.');
        } else {
            abort_unless(
                app()->isLocal()
                && in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
                && in_array($request->server('SERVER_ADDR') ?? $request->server('SERVER_NAME'), ['127.0.0.1', '::1', '[::1]', 'localhost'], true)
                && preg_match('/\A(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]{1,5})?\z/i', (string) $request->server('HTTP_HOST')) === 1,
                404,
            );
            foreach ($request->headers->keys() as $header) {
                abort_if(
                    str_starts_with($header, 'x-forwarded-') || in_array($header, ['forwarded', 'via', 'x-real-ip', 'cf-connecting-ip'], true),
                    404,
                );
            }
        }

        $user = $request->user('web');
        $course = $courseDate->teachingCourse;
        abort_unless(
            $user instanceof User && $course && ! $impersonation->isImpersonating()
            && $user->hasAnyRole(['admin', 'teaching_admin', 'teacher'])
            && (int) $course->user_id === (int) $user->getKey(),
            403,
            'WebUntis kann nur für eigene Kurse verwendet werden.',
        );
        $this->authorizeTeachingCourseAccess($course, $user);

        return $user;
    }
}
