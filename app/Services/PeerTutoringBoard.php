<?php

namespace App\Services;

use App\Models\PeerTutoringContact;
use App\Models\PeerTutoringOffer;
use App\Models\PeerTutoringSetting;
use App\Models\School;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class PeerTutoringBoard
{
    public const THEME_POINTS = [
        'original' => 0,
        'start' => 10,
        'spark' => 20,
        'orbit' => 30,
        'nova' => 50,
    ];

    /** @return array{school: array, requires_login: bool, authenticated: bool, offers: array, mine: array, contacts: array, progress?: array, theme?: string} */
    public function contents(
        School $school,
        PeerTutoringSetting $settings,
        ?User $student,
        bool $withProgress = false,
        string $theme = 'original',
    ): array {
        $board = [
            'school' => $school->only(['long_name', 'short_name']),
            'requires_login' => $settings->login_required,
            'authenticated' => $student !== null,
            'offers' => [],
            'mine' => [],
            'contacts' => [],
        ];

        if (! $student && $settings->login_required) {
            return $board;
        }

        $offers = PeerTutoringOffer::query()->atSchool($school->id)
            ->where(function (Builder $query) use ($student): void {
                $query->visible();
                if ($student) {
                    $query->orWhere('user_id', $student->id);
                }
            })
            ->withAvg('contacts as rating', 'offer_rating')
            ->withCount(['contacts as rating_count' => fn (Builder $query) => $query->whereNotNull('offer_rating')])
            ->latest('id')->get();

        // Average each partner's votes first, so repeated offers never give one person extra weight.
        $partnerRatings = PeerTutoringContact::query()
            ->join('peer_tutoring_offers as offers', 'offers.id', '=', 'peer_tutoring_contacts.offer_id')
            ->where('offers.school_id', $school->id)->whereNull('offers.hidden_at')
            ->whereIn('offers.user_id', $offers->pluck('user_id')->unique())
            ->whereNotNull('provider_rating')
            ->selectRaw('offers.user_id, AVG(provider_rating) as partner_rating')
            ->groupBy('offers.user_id', 'peer_tutoring_contacts.user_id');
        $providers = DB::query()->fromSub($partnerRatings, 'partner_ratings')
            ->selectRaw('user_id, AVG(partner_rating) as rating, COUNT(*) as rating_count')
            ->groupBy('user_id')->get()->keyBy('user_id');

        foreach ($offers as $offer) {
            $provider = $providers->get($offer->user_id);
            $item = [
                ...$offer->only(['id', 'subject', 'description', 'grades', 'price', 'availability', 'expires_at']),
                'own' => (int) $offer->user_id === $student?->id,
                'status' => $offer->status(),
                'rating' => $offer->rating === null ? null : round((float) $offer->rating, 1),
                'rating_count' => (int) $offer->rating_count,
                'provider_rating' => $provider ? round((float) $provider->rating, 1) : null,
                'provider_rating_count' => (int) ($provider?->rating_count ?? 0),
            ];

            if ($item['status'] === 'active') {
                $board['offers'][] = $item;
            }
            if ($item['own']) {
                $board['mine'][] = $item;
            }
        }

        if ($student) {
            $contacts = PeerTutoringContact::query()->forParticipant($student)
                ->with('offer:id,user_id,subject,expires_at,closed_at,hidden_at')
                ->withMax('messages as last_message_at', 'created_at')
                ->withCasts(['last_message_at' => 'datetime'])
                ->latest('updated_at')->latest('id')->get();

            $board['contacts'] = $this->contacts($student, $contacts);
            $board['theme'] = 'original';
            if ($withProgress || $theme !== 'original') {
                $progress = $this->progress($student, $contacts);
                if ($withProgress) {
                    $board['progress'] = $progress;
                }
                if ($this->unlocked($theme, $progress['points'])) {
                    $board['theme'] = $theme;
                }
            }
        }

        return $board;
    }

    public function canSelectTheme(User $student, string $theme): bool
    {
        $contacts = PeerTutoringContact::forParticipant($student)
            ->whereNotNull('provider_confirmed_at')->whereNotNull('requester_confirmed_at')
            ->with('offer:id,user_id')->get();

        return $this->unlocked($theme, $this->progress($student, $contacts)['points']);
    }

    private function unlocked(string $theme, int $points): bool
    {
        return isset(self::THEME_POINTS[$theme]) && $points >= self::THEME_POINTS[$theme];
    }

    /** @param Collection<int, PeerTutoringContact> $contacts */
    private function contacts(User $student, Collection $contacts): array
    {
        // Never load another student's identity for a pending or ended request.
        $peerIds = $contacts->filter(fn (PeerTutoringContact $contact) => $contact->hasOpenChat())
            ->map(fn (PeerTutoringContact $contact) => $this->peerId($contact, $student))
            ->unique();
        $peers = User::bySchoolAndRole($student->school_id, 'student')->where('is_active', true)
            ->whereIn('id', $peerIds)->get(['id', 'first_name', 'last_name', 'email'])->keyBy('id');

        return $contacts->map(function (PeerTutoringContact $contact) use ($student, $peers): array {
            $provider = (int) $contact->offer->user_id === $student->id;
            $peer = $contact->hasOpenChat() ? $peers->get($this->peerId($contact, $student)) : null;
            $confirmedByMe = ($provider ? $contact->provider_confirmed_at : $contact->requester_confirmed_at) !== null;
            $confirmedByPeer = ($provider ? $contact->requester_confirmed_at : $contact->provider_confirmed_at) !== null;

            return [
                ...$contact->only(['id', 'offer_id', 'status', 'created_at', 'last_message_at']),
                'subject' => $contact->offer->subject,
                'role' => $provider ? 'provider' : 'requester',
                'peer' => $peer ? ['name' => $peer->full_name, 'email' => $peer->email] : null,
                'confirmed_by_me' => $confirmedByMe,
                'confirmed_by_peer' => $confirmedByPeer,
                'can_confirm' => $contact->wasAccepted() && ! $confirmedByMe,
                'reviewed' => ! $provider && $contact->offer_rating !== null,
                'can_review' => $contact->canReview($student),
                'can_accept' => $provider && $contact->status === 'pending' && $contact->offer->status() === 'active',
            ];
        })->all();
    }

    /**
     * @param  Collection<int, PeerTutoringContact>  $contacts
     * @return array{points: int, duos: int, helped: int, learned: int, thanks: array<string, int>}
     */
    private function progress(User $student, Collection $contacts): array
    {
        $helped = [];
        $learned = [];
        $thanks = array_fill_keys(PeerTutoringContact::FEEDBACK_TAGS, []);

        foreach ($contacts as $contact) {
            if (! $contact->wasAccepted() || ! $contact->provider_confirmed_at || ! $contact->requester_confirmed_at) {
                continue;
            }

            $peerId = $this->peerId($contact, $student);
            if ($peerId === $student->id) {
                continue;
            }
            if ((int) $contact->user_id === $student->id) {
                $learned[$peerId] = true;

                continue;
            }

            $helped[$peerId] = true;
            foreach ($contact->feedback_tags ?? [] as $tag) {
                if (isset($thanks[$tag])) {
                    $thanks[$tag][$peerId] = true;
                }
            }
        }

        // A pair earns points once across all offers, even if they swap roles.
        $duos = count($helped + $learned);

        return [
            'points' => 10 * $duos,
            'duos' => $duos,
            'helped' => count($helped),
            'learned' => count($learned),
            'thanks' => array_map('count', $thanks),
        ];
    }

    private function peerId(PeerTutoringContact $contact, User $student): int
    {
        return (int) $contact->user_id === $student->id ? $contact->offer->user_id : $contact->user_id;
    }
}
