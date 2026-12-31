<?php

namespace App\Http\Controllers\Homepage;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RestrictModuleSession;
use App\Models\PeerTutoringContact;
use App\Models\PeerTutoringMessage;
use App\Models\PeerTutoringOffer;
use App\Models\PeerTutoringSetting;
use App\Models\School;
use App\Models\User;
use App\Services\ParentStudentAccessService;
use App\Services\PeerTutoringBoard;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Lab404\Impersonate\Services\ImpersonateManager;
use Normalizer;

class PeerTutoringController extends Controller
{
    private const PAGE_SIZE = 100;

    public function __construct(private readonly PeerTutoringBoard $board) {}

    public function index(Request $request, string $school): JsonResponse
    {
        [$site, $settings, $student, $switchAccount, $isImpersonating] = $this->access($request, $school);
        $theme = $student ? $request->session()->get($this->themeKey($student), 'original') : 'original';

        return $this->json([
            ...$this->board->contents($site, $settings, $student, $request->query('progress') === '1', $theme),
            'requires_account_switch' => $switchAccount,
            'is_impersonating' => $isImpersonating,
        ]);
    }

    public function design(Request $request, string $school): JsonResponse
    {
        return $this->withStudent($request, $school, function (User $student) use ($request): JsonResponse {
            $theme = $request->validate([
                'theme' => ['required', 'string', Rule::in(array_keys(PeerTutoringBoard::THEME_POINTS))],
            ])['theme'];
            $key = $this->themeKey($student);
            if ($theme === 'original') {
                $request->session()->forget($key);
            } else {
                abort_unless($this->board->canSelectTheme($student, $theme), 403, 'Dieses Design ist noch gesperrt.');
                $request->session()->put($key, $theme);
            }

            return $this->json(['theme' => $theme]);
        });
    }

    private function themeKey(User $student): string
    {
        return "peer_tutoring.theme.{$student->school_id}.{$student->id}";
    }

    public function store(Request $request, string $school): JsonResponse
    {
        return $this->withStudent($request, $school, function (User $student) use ($request): JsonResponse {
            $data = $this->offerData($request, $student);
            // Serialize simultaneous form submissions by the same provider.
            User::bySchoolAndRole($student->school_id, 'student')->where('is_active', true)
                ->lockForUpdate()->findOrFail($student->id);
            $duplicate = PeerTutoringOffer::query()->where('school_id', $student->school_id)
                ->where('user_id', $student->id)->whereNull('closed_at')->where('expires_at', '>', now())
                ->where('subject', $data['subject'])->where('description', $data['description'])
                ->where('availability', $data['availability'])->where('price', $data['price'])
                ->lockForUpdate()->get(['grades'])->contains('grades', $data['grades']);
            abort_if($duplicate, 409, 'Dieses Angebot hast du bereits erstellt.');

            $offer = PeerTutoringOffer::create([
                ...$data, 'user_id' => $student->id, 'school_id' => $student->school_id,
            ]);

            return $this->json(['id' => $offer->id], 201);
        });
    }

    public function update(Request $request, string $school, int $offer): JsonResponse
    {
        return $this->withStudent($request, $school, function (User $student) use ($request, $offer): JsonResponse {
            $listing = $this->ownOffer($student, $offer);
            $data = $this->offerData($request, $student);

            // Renewing an expired listing must never revive an unanswered request.
            if ($listing->status() !== 'active') {
                $listing->contacts()->where('status', 'pending')->update(['status' => 'declined']);
            }
            $listing->update([...$data, 'closed_at' => null]);

            return $this->json(['id' => $listing->id]);
        });
    }

    public function destroy(Request $request, string $school, int $offer): JsonResponse
    {
        return $this->withStudent($request, $school, function (User $student) use ($offer): JsonResponse {
            $listing = $this->ownOffer($student, $offer);
            $listing->update(['closed_at' => $listing->closed_at ?? now()]);
            $listing->contacts()->where('status', 'pending')->update(['status' => 'declined']);

            return $this->json(['id' => $listing->id]);
        });
    }

    public function contact(Request $request, string $school, int $offer): JsonResponse
    {
        return $this->withStudent($request, $school, function (User $student) use ($offer): JsonResponse {
            $listing = PeerTutoringOffer::atSchool($student->school_id)->visible()->lockForUpdate()->findOrFail($offer);
            abort_if((int) $listing->user_id === $student->id, 403, 'Das ist dein eigenes Angebot.');
            $existing = $listing->contacts()->where('user_id', $student->id)->lockForUpdate()->first();
            abort_if($existing, 409, 'Du hast zu diesem Angebot schon eine Anfrage geschickt.');

            $contact = $listing->contacts()->create(['user_id' => $student->id]);

            return $this->json(['id' => $contact->id], 201);
        });
    }

    public function report(Request $request, string $school, int $offer): JsonResponse
    {
        return $this->withStudent($request, $school, function (User $student) use ($request, $offer): JsonResponse {
            $listing = PeerTutoringOffer::atSchool($student->school_id)->whereNull('hidden_at')
                ->lockForUpdate()->findOrFail($offer);
            abort_unless($listing->status() === 'active' || $listing->contacts()
                ->where('user_id', $student->id)->whereNotNull('accepted_at')->exists(), 404);
            abort_if((int) $listing->user_id === $student->id, 403);
            $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
            $existing = $listing->reports()->where('user_id', $student->id)->lockForUpdate()->first();
            abort_if($existing, 409, 'Du hast dieses Angebot bereits gemeldet.');

            $report = $listing->reports()->create([
                'user_id' => $student->id,
                'school_id' => $student->school_id,
                'reason' => $data['reason'],
            ]);

            return $this->json(['id' => $report->id], 201);
        });
    }

    public function decide(Request $request, string $school, int $contact): JsonResponse
    {
        return $this->withStudent($request, $school, function (User $student) use ($request, $contact): JsonResponse {
            $entry = $this->conversation($student, $contact);
            $status = $request->validate(['status' => ['required', 'string', 'in:accepted,declined,closed']])['status'];

            if ($status === 'accepted') {
                abort_unless((int) $entry->offer->user_id === $student->id, 403);
                abort_unless($entry->offer->status() === 'active', 409, 'Das Angebot ist nicht mehr aktiv.');
                $entry->accepted_at = now();
            }
            // Either side may decline a pending invitation or end an accepted conversation.
            $expected = $status === 'closed' ? 'accepted' : 'pending';
            abort_unless($entry->status === $expected, 409, 'Diese Anfrage wurde bereits bearbeitet.');
            $entry->status = $status;
            $entry->save();

            return $this->json(['id' => $entry->id]);
        });
    }

    public function messages(Request $request, string $school, int $contact): JsonResponse
    {
        return $this->withStudent($request, $school, function (User $student) use ($request, $contact): JsonResponse {
            $entry = $this->conversation($student, $contact, chat: true, readOnly: true);
            $cursor = $request->validate(['before' => ['sometimes', 'integer', 'min:1']])['before'] ?? null;
            $messages = $entry->messages()->when($cursor, fn ($query) => $query->where('id', '<', $cursor))
                ->latest('id')->limit(self::PAGE_SIZE + 1)->get();

            return $this->json([
                'has_more' => $messages->count() > self::PAGE_SIZE,
                'messages' => $messages->take(self::PAGE_SIZE)->reverse()->values()->map(
                    fn (PeerTutoringMessage $message) => [
                        ...$message->only(['id', 'body', 'created_at']),
                        'mine' => (int) $message->user_id === $student->id,
                    ]),
            ]);
        });
    }

    public function send(Request $request, string $school, int $contact): JsonResponse
    {
        return $this->withStudent($request, $school, function (User $student) use ($request, $contact): JsonResponse {
            $entry = $this->conversation($student, $contact, chat: true);
            $data = $request->validate([
                'body' => ['required', 'string', 'max:1500'],
                'client_id' => ['nullable', 'uuid'],
            ]);
            if (isset($data['client_id'])) {
                $sent = $entry->messages()->where('user_id', $student->id)
                    ->where('client_id', $data['client_id'])->lockForUpdate()->first();
                if ($sent) {
                    abort_unless($sent->body === $data['body'], 409, 'Diese Nachricht wurde schon gesendet.');

                    return $this->json(['id' => $sent->id]);
                }
            }

            $message = $entry->messages()->create([...$data, 'user_id' => $student->id]);
            $entry->touch();

            return $this->json(['id' => $message->id], 201);
        });
    }

    public function confirm(Request $request, string $school, int $contact): JsonResponse
    {
        return $this->withStudent($request, $school, function (User $student) use ($contact): JsonResponse {
            $entry = $this->conversation($student, $contact);
            abort_unless($entry->wasAccepted(), 403);
            $column = (int) $entry->user_id === $student->id ? 'requester_confirmed_at' : 'provider_confirmed_at';
            if ($entry->{$column} === null) {
                $entry->{$column} = now();
                $entry->save();
            }

            return $this->json(['id' => $entry->id]);
        });
    }

    public function review(Request $request, string $school, int $contact): JsonResponse
    {
        return $this->withStudent($request, $school, function (User $student) use ($request, $contact): JsonResponse {
            $entry = $this->conversation($student, $contact);
            abort_unless((int) $entry->user_id === $student->id, 403);
            abort_if($entry->offer_rating !== null, 409, 'Du hast diesen Kontakt schon bewertet.');
            abort_unless($entry->canReview($student), 403);
            $entry->update($request->validate([
                'offer_rating' => ['required', 'integer:strict', 'between:1,5'],
                'provider_rating' => ['required', 'integer:strict', 'between:1,5'],
                'feedback_tags' => ['sometimes', 'array', 'list', 'max:3'],
                'feedback_tags.*' => ['required', 'string', 'distinct', Rule::in(PeerTutoringContact::FEEDBACK_TAGS)],
            ]));

            return $this->json(['id' => $entry->id]);
        });
    }

    /** @return array{School, PeerTutoringSetting, ?User, bool, bool} */
    private function access(Request $request, string $school, bool $lock = false): array
    {
        abort_if(trim($school) === '' || preg_match('~[/\\\\\x00-\x1f]~', $school), 404);
        $site = School::selectables()->where('short_name', $school)->firstOrFail();
        $actor = $request->user() ?? $request->user('sanctum');
        $settings = PeerTutoringSetting::forBoard($site, $lock, $actor);
        abort_unless($settings, 404);

        $student = null;
        $parent = app(ParentStudentAccessService::class)->verifiedSchool() !== null;
        $module = $request->session()->get(RestrictModuleSession::SESSION_KEY);
        $isImpersonating = app(ImpersonateManager::class)->isImpersonating();

        if ($actor instanceof User && ! $parent && in_array($module, [null, RestrictModuleSession::TEACHING], true)) {
            $student = User::bySchoolAndRole($site->id, 'student')->where('is_active', true)->find($actor->id);
        }

        return [$site, $settings, $student, ! $student && ($actor instanceof User || $parent), $isImpersonating];
    }

    /** @param Closure(User): JsonResponse $action */
    private function withStudent(Request $request, string $school, Closure $action): JsonResponse
    {
        return DB::transaction(function () use ($request, $school, $action): JsonResponse {
            [, , $student] = $this->access($request, $school, lock: true);
            abort_unless($student, 403, 'Melde dich als Schüler oder Schülerin dieser Schule an.');

            return $action($student);
        }, 3);
    }

    private function ownOffer(User $student, int $offer): PeerTutoringOffer
    {
        $listing = PeerTutoringOffer::atSchool($student->school_id)->lockForUpdate()->findOrFail($offer);
        abort_unless((int) $listing->user_id === $student->id, 403);
        abort_if($listing->hidden_at !== null, 403, 'Die Betreuung hat das Angebot ausgeblendet.');

        return $listing;
    }

    private function conversation(User $student, int $id, bool $chat = false, bool $readOnly = false): PeerTutoringContact
    {
        $target = PeerTutoringContact::forParticipant($student)->findOrFail($id, ['offer_id']);
        // Always lock in listing → request order, including when a listing is closed.
        $listing = PeerTutoringOffer::atSchool($student->school_id)->whereNull('hidden_at')
            ->lock(! $readOnly)->findOrFail($target->offer_id);
        $contact = $listing->contacts()->lock(! $readOnly)->findOrFail($id);
        if ($chat) {
            abort_unless($contact->hasOpenChat(), 403,
                'Der Chat ist nur bei einer angenommenen Anfrage verfügbar.');
        }

        return $contact->setRelation('offer', $listing);
    }

    private function offerData(Request $request, User $student): array
    {
        $anonymous = function (string $attribute, string $value, Closure $fail) use ($student): void {
            if ($this->identifiesProvider($value, $student)) {
                $fail('Bitte entferne Namen, Kontaktdaten und Links aus deinem öffentlichen Angebot.');
            }
        };
        $data = $request->validate([
            'subject' => ['bail', 'required', 'string', 'min:2', 'max:64', $anonymous],
            'description' => ['bail', 'required', 'string', 'min:5', 'max:700', $anonymous],
            'availability' => ['bail', 'required', 'string', 'min:2', 'max:180', $anonymous],
            'grades' => ['required', 'array', 'list', 'min:1', 'max:13'],
            'grades.*' => ['required', 'integer:strict', 'between:1,13', 'distinct'],
            'price' => ['required', 'numeric', 'between:0,150', 'decimal:0,2'],
            'duration_days' => ['required', 'integer:strict', 'in:7,14,30'],
        ]);

        sort($data['grades']);
        $data['expires_at'] = now()->addDays($data['duration_days']);
        unset($data['duration_days']);

        return $data;
    }

    private function identifiesProvider(string $text, User $student): bool
    {
        $text = preg_replace('/\p{Cf}/u', '', Normalizer::normalize($text, Normalizer::FORM_KC) ?: $text);
        if (trim($text) === ''
            || preg_match('~@|https?://|www\.|\pL[\pL\d-]*\.\pL{2,}\b|\b(?:instagram|insta|snapchat|whatsapp|telegram|discord|tiktok)\b~iu', $text)
            || preg_match('/\b(?:mein name ist|ich heiße|ich heisse)\b|\[at\]|\(at\)/iu', $text)) {
            return true;
        }

        // Exclude dates and time ranges from phone-number detection.
        $withoutTimes = preg_replace([
            '/\b(?:0?[1-9]|[12]\d|3[01])\.(?:0?[1-9]|1[0-2])\.20\d{2}\b/u',
            '/(?<!\d)(?:[01]?\d|2[0-3])[:.][0-5]\d(?!\d)/u',
        ], ' ', $text);
        if (preg_match('~(?:\d[\s()+./–-]*){7}~u', $withoutTimes)) {
            return true;
        }

        $name = trim($student->first_name.' '.$student->last_name);
        foreach ([$name, ...preg_split('/[\s-]+/u', $name)] as $part) {
            if (mb_strlen($part) >= 3 && preg_match('/(?<!\pL)'.preg_quote($part, '/').'(?!\pL)/iu', $text)) {
                return true;
            }
        }

        return false;
    }

    private function json(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }
}
