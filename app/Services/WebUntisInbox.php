<?php

namespace App\Services;

use App\Models\User;
use App\Models\WebUntisInboxCheck;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Facades\DB;

class WebUntisInbox
{
    public function latest(User $user, string $url): ?array
    {
        $check = WebUntisInboxCheck::query()->where($this->scope($user, $url))->first();
        if ($check === null) {
            return null;
        }

        return [
            'checked_at' => $this->date($check->checked_at)?->utc()->toISOString(),
            'since' => $check->snapshot['since'] ?? null,
            'messages' => $check->snapshot['messages'] ?? [],
            'next_since' => $check->snapshot['next_since'] ?? null,
        ];
    }

    public function recheckFrom(User $user, string $url, CarbonImmutable $from): void
    {
        DB::transaction(function () use ($user, $url, $from): void {
            $scope = $this->scope($user, $url);
            $check = WebUntisInboxCheck::query()->where($scope)->lockForUpdate()->first()
                ?? new WebUntisInboxCheck([...$scope, 'checked_at' => '']);
            $check->snapshot = [...($check->snapshot ?? []), 'next_since' => $from->utc()->toISOString()];
            $check->save();
        });
    }

    public function record(User $user, string $url, ?array $inbox): bool
    {
        $checkedAt = $this->date($inbox['checked_at'] ?? null);
        $items = $inbox['items'] ?? null;
        if ($checkedAt === null || ! is_array($items) || ! array_is_list($items)) {
            return false;
        }

        $scope = $this->scope($user, $url);
        $check = WebUntisInboxCheck::query()->where($scope)->lockForUpdate()->first();
        $previousCheck = $this->date($check?->checked_at);
        if ($previousCheck !== null && $checkedAt->lessThanOrEqualTo($previousCheck)) {
            return true;
        }

        $recheck = $this->date($check?->snapshot['next_since'] ?? null);
        $since = $recheck ?? $previousCheck ?? $checkedAt->subDays(7);
        $previousIds = $recheck === null ? array_fill_keys($check?->snapshot['seen'] ?? [], true) : [];
        $seen = [];
        $messages = [];

        foreach ($items as $item) {
            $date = $this->date($item['sent_at'] ?? null);
            $id = $item['id'] ?? null;
            if ($date === null || ! is_string($id) || $id === '' || ! is_string($item['subject'] ?? null)
                || ! is_string($item['sender'] ?? null)) {
                return false;
            }

            $seen[$id] = true;
            if (! isset($previousIds[$id]) && $date->greaterThanOrEqualTo($since)) {
                $messages[$id] = [
                    'id' => $id,
                    'sender' => $item['sender'],
                    'subject' => $item['subject'],
                    'sent_at' => $date->utc()->toISOString(),
                ];
            }
        }

        $check ??= new WebUntisInboxCheck($scope);
        $check->fill([
            'checked_at' => $checkedAt->utc()->toISOString(),
            'snapshot' => [
                'since' => $since->utc()->toISOString(),
                'messages' => collect($messages)->sortByDesc('sent_at')->values()->all(),
                'seen' => array_map('strval', array_keys($seen)),
            ],
        ])->save();

        return true;
    }

    private function scope(User $user, string $url): array
    {
        return [
            'school_id' => $user->school_id,
            'user_id' => $user->id,
            'mailbox_key' => hash('sha256', $url."\n".$user->email),
        ];
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}/', $value)) {
            return null;
        }
        try {
            return CarbonImmutable::parse($value, 'Europe/Vienna');
        } catch (InvalidFormatException) {
            return null;
        }
    }
}
