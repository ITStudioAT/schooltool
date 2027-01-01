<?php

namespace App\Support;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use RuntimeException;

class LocalAbsenceStartDate
{
    public function lastDownload(User $user): ?string
    {
        return Cache::store('file')->get($this->downloadKey($user));
    }

    public function recordDownload(User $user): string
    {
        $time = now()->utc()->toISOString();
        abort_unless(Cache::store('file')->forever($this->downloadKey($user), $time), 503);

        return $time;
    }

    public function reviewDate(User $user): ?string
    {
        return Cache::store('file')->get($this->reviewKey($user));
    }

    public function setReviewDate(User $user, CarbonImmutable $date): void
    {
        abort_unless(Cache::store('file')->forever($this->reviewKey($user), $date->utc()->toISOString()), 503);
    }

    private function reviewKey(User $user): string
    {
        return 'absence-review:'.$user->id.':'.$user->school_id.':'.$user->schoolyear_id;
    }

    private function downloadKey(User $user): string
    {
        return 'absence-download:'.$user->id.':'.$user->school_id.':'.$user->schoolyear_id;
    }

    public function get(): ?CarbonImmutable
    {
        if (! app()->isLocal() || config('app.env') !== 'local') {
            return null;
        }

        $file = storage_path('app/private/local-absence-start-date');
        if (! File::isFile($file)) {
            return null;
        }

        $value = trim(File::get($file));
        if (! preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value)) {
            throw new RuntimeException('Das lokale Abrufdatum muss im Format JJJJ-MM-TT gespeichert sein.');
        }
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, 'Europe/Vienna');
        if ($date?->format('Y-m-d') !== $value) {
            throw new RuntimeException('Das lokale Abrufdatum ist ungültig.');
        }

        return $date;
    }
}
