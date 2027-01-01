<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

class WebUntisAbsenceReasons
{
    public function forSchool(User $user, ?string $schoolUrl): array
    {
        return $schoolUrl === null ? [] : Cache::store('file')->get($this->cacheKey($user, $schoolUrl), []);
    }

    public function remember(User $user, string $schoolUrl, mixed $options): void
    {
        if (! is_array($options)) {
            return;
        }

        $reasons = [];
        foreach ($options as $option) {
            $id = $option['id'] ?? null;
            $label = $option['label'] ?? null;
            if (is_string($id) && preg_match('/\A[1-9]\d{0,19}\z/', $id) && is_string($label) && trim($label) !== '' && mb_strlen($label) <= 255) {
                $reasons[$id] = ['id' => $id, 'label' => $label];
            }
        }

        if ($reasons !== []) {
            Cache::store('file')->add($this->cacheKey($user, $schoolUrl), array_values($reasons));
        }
    }

    private function cacheKey(User $user, string $schoolUrl): string
    {
        return 'webuntis-absence-reasons:'.hash('sha256', $user->school_id.'|'.$schoolUrl);
    }
}
