<?php

namespace App\Services\Materials;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MaterialShareConsent
{
    public function issue(User $recipient): string
    {
        $code = Str::random(32);
        $expiresAt = now()->addMinutes(15);
        abort_unless(Cache::store('database')->put($this->key($code), [
            'recipient' => $this->binding($recipient),
            'sender' => null,
            'expires_at' => $expiresAt->timestamp,
        ], $expiresAt), 503, 'Der Kontaktcode konnte nicht gespeichert werden.');

        return $code;
    }

    public function recipient(User $sender, string $code): User
    {
        $key = $this->key($code);
        $cache = Cache::store('database');

        return $cache->lock($key, 10)->block(3, function () use ($key, $cache, $sender): User {
            $consent = $cache->get($key);
            $recipient = isset($consent['recipient'][0]) ? User::query()->find($consent['recipient'][0]) : null;
            if (! $recipient || $recipient->isExplicitlyInactive()
                || (int) $recipient->school_id === (int) $sender->school_id
                || $this->binding($recipient) !== $consent['recipient']
                || ($consent['expires_at'] ?? 0) <= now()->timestamp
                || ($consent['sender'] !== null && $consent['sender'] !== $this->binding($sender))
                || ! $recipient->hasAnyRole(['admin', 'super_admin', 'materials_admin', 'materials_moderator'])) {
                throw ValidationException::withMessages(['consent_code' => 'Der Kontaktcode ist ungültig oder abgelaufen.']);
            }
            if ($consent['sender'] === null) {
                $consent['sender'] = $this->binding($sender);
                abort_unless($cache->put($key, $consent, now()->setTimestamp($consent['expires_at'])), 503);
            }

            return $recipient;
        });
    }

    private function binding(User $user): array
    {
        return [$user->id, $user->school_id, $user->auth_session_version];
    }

    private function key(string $code): string
    {
        return 'material-share-consent:'.hash('sha256', $code);
    }
}
