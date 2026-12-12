<?php

namespace App\Services;

use App\Enums\AdminEmailCodePurpose;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

class AdminEmailCodes
{
    public const LIFETIME_MINUTES = 10;

    private const MAX_ATTEMPTS = 5;

    private const MAX_ISSUES = 5;

    public function issue(
        User|Teacher $user,
        AdminEmailCodePurpose $purpose,
        string $address,
        ?string $context = null,
        ?string $replacesContext = null,
    ): string {
        $subject = $this->key($user, $purpose);
        $key = $this->challengeKey($subject, $context);
        $cache = Cache::store('database');
        $publicRequest = $context !== null && in_array($purpose, [
            AdminEmailCodePurpose::EmailLogin,
            AdminEmailCodePurpose::Registration,
            AdminEmailCodePurpose::TeachingStudentLogin,
            AdminEmailCodePurpose::TimetableStudentLogin,
            AdminEmailCodePurpose::RestaurantLogin,
            AdminEmailCodePurpose::SchoolRegistration,
            AdminEmailCodePurpose::SchoolRegistrationLogin,
            AdminEmailCodePurpose::PasswordThrottleRecovery,
        ], true);

        $publicRegistration = $context !== null && in_array($purpose, [
            AdminEmailCodePurpose::Registration,
            AdminEmailCodePurpose::SchoolRegistration,
            AdminEmailCodePurpose::RestaurantRegistration,
        ], true);

        try {
            return $cache->lock($subject, 10)->block(3, function () use ($cache, $subject, $key, $user, $address, $context, $replacesContext, $publicRequest, $publicRegistration): string {
                $issueKey = ($publicRequest ? $key : $subject).':issued';
                $cache->add($issueKey, 0, now()->addMinutes(self::LIFETIME_MINUTES));
                abort_if((int) $cache->get($issueKey) >= self::MAX_ISSUES, 429, 'Bitte warten Sie, bevor Sie einen neuen Code anfordern.');

                if ($publicRequest) {
                    // Bound delivery without locking all browsers out for a full code lifetime.
                    $deliveryKey = $subject.':public-deliveries';
                    $cache->add($deliveryKey, 0, now()->addMinutes(self::LIFETIME_MINUTES));
                    abort_if((int) $cache->get($deliveryKey) >= self::MAX_ISSUES
                        && ! $cache->add($deliveryKey.':cooldown', true, 30), 429, 'Bitte warten Sie, bevor Sie einen neuen Code anfordern.');
                    $cache->increment($deliveryKey);
                }
                if ($publicRegistration) {
                    $this->reservePublicRegistrationDelivery((int) $user->school_id, $address);
                }
                $cache->increment($issueKey);

                $previousKey = $replacesContext === null ? null : $this->challengeKey($subject, $replacesContext);
                $previous = $previousKey === null ? null : $cache->get($previousKey);
                if ($previousKey !== null && $previous === null && ($legacy = $cache->get($subject)) !== null
                    && hash_equals($legacy['binding'] ?? '', $this->digest($subject, $user, $address, $replacesContext, ''))) {
                    $previousKey = $subject;
                    $previous = $legacy;
                }
                do {
                    $code = (string) random_int(100000, 999999);
                } while (isset($previous['digest'])
                    && hash_equals($previous['digest'], $this->digest($previousKey, $user, $address, $replacesContext, $code)));

                if ($previousKey !== null) {
                    $cache->forget($previousKey);
                }

                $expiresAt = now()->addMinutes(self::LIFETIME_MINUTES);
                abort_unless($cache->put($key, [
                    'binding' => $this->digest($key, $user, $address, $context, ''),
                    'digest' => $this->digest($key, $user, $address, $context, $code),
                    'expires_at' => $expiresAt->timestamp,
                    'attempts' => 0,
                ], $expiresAt), 503, 'Der Bestätigungscode konnte nicht gespeichert werden.');

                if ($key !== $subject && ($legacy = $cache->get($subject)) !== null
                    && hash_equals($legacy['binding'] ?? '', $this->digest($subject, $user, $address, $context, ''))) {
                    $cache->forget($subject);
                }

                return $code;
            });
        } catch (LockTimeoutException) {
            abort(429, 'Bitte versuchen Sie es erneut.');
        }
    }

    public function reservePublicRegistrationDelivery(int $schoolId, string $address): void
    {
        $cache = Cache::store('database');
        $recipient = hash_hmac('sha256', mb_strtolower(trim($address)), (string) config('app.key'));
        $limits = config('schooltool.public_registration_mail_limits');

        try {
            // Validate both windows under one lock before charging the delivery.
            $cache->lock('public-registration-mail:reserve', 5)->block(1, function () use ($cache, $schoolId, $recipient, $limits): void {
                $now = now()->timestamp;
                $windows = [];

                foreach ([60 => 'minute', 3600 => 'hour'] as $seconds => $period) {
                    $key = "public-registration-mail:{$period}";
                    $state = $cache->get($key);
                    if ($state === null || $state['expires_at'] <= $now) {
                        $state = ['expires_at' => $now + $seconds, 'total' => 0, 'schools' => [], 'recipients' => []];
                    }

                    $schoolLimit = $period === 'minute' ? (int) config('schooltool.public_registration_code_limit') : $limits['school_per_hour'];
                    $schoolCount = $state['schools'][$schoolId] ?? 0;
                    $recipientCount = $state['recipients'][$recipient] ?? 0;
                    if ($state['total'] >= $limits["total_per_{$period}"] || $schoolCount >= $schoolLimit
                        || ($period === 'hour' && $recipientCount >= $limits['recipient_per_hour'])) {
                        abort(429, 'Bitte warten Sie, bevor Sie einen neuen Code anfordern.', [
                            'Retry-After' => (string) ($state['expires_at'] - $now),
                        ]);
                    }

                    $state['total']++;
                    $state['schools'][$schoolId] = $schoolCount + 1;
                    if ($period === 'hour') {
                        $state['recipients'][$recipient] = $recipientCount + 1;
                    }
                    $windows[$key] = $state;
                }

                // Reuse two cache records. Their recipient maps are bounded by the delivery limits.
                foreach ($windows as $key => $state) {
                    abort_unless($cache->put($key, $state, $state['expires_at'] - $now), 503, 'Der Bestätigungscode konnte nicht gesendet werden.');
                }
            });
        } catch (LockTimeoutException) {
            abort(429, 'Bitte versuchen Sie es erneut.', ['Retry-After' => '1']);
        }
    }

    public function verify(
        User|Teacher $user,
        AdminEmailCodePurpose $purpose,
        string $address,
        string $code,
        ?string $context = null,
        bool $consume = true,
    ): bool {
        $subject = $this->key($user, $purpose);
        $key = $this->challengeKey($subject, $context);
        $cache = Cache::store('database');

        try {
            return $cache->lock($subject, 10)->block(3, function () use ($cache, $subject, $key, $user, $address, $context, $code, $consume): bool {
                $challengeKey = $key;
                $challenge = $cache->get($challengeKey);
                if ($challenge === null && $context !== null) {
                    $challengeKey = $subject;
                    $challenge = $cache->get($challengeKey);
                }
                if ($challenge === null || $challenge['expires_at'] <= now()->timestamp
                    || ! hash_equals($challenge['binding'] ?? '', $this->digest($challengeKey, $user, $address, $context, ''))) {
                    return false;
                }

                if (hash_equals($challenge['digest'], $this->digest($challengeKey, $user, $address, $context, $code))) {
                    return ! $consume || $cache->forget($challengeKey);
                }

                $challenge['attempts']++;
                if ($challenge['attempts'] >= self::MAX_ATTEMPTS) {
                    $cache->forget($challengeKey);
                } else {
                    $cache->put($challengeKey, $challenge, now()->setTimestamp($challenge['expires_at']));
                }

                return false;
            });
        } catch (LockTimeoutException) {
            abort(429, 'Bitte versuchen Sie es erneut.');
        }
    }

    private function key(User|Teacher $user, AdminEmailCodePurpose $purpose): string
    {
        if ($user instanceof User && $user->getKey() === null) {
            return 'pending-email-code:'.$user->school_id.':'.hash('sha256', mb_strtolower(trim($user->email))).':'.$purpose->value;
        }

        $prefix = $user instanceof Teacher ? 'teacher-email-code' : 'admin-email-code';

        return "{$prefix}:{$user->school_id}:{$user->getKey()}:{$purpose->value}";
    }

    private function challengeKey(string $subject, ?string $context): string
    {
        return $context === null ? $subject : $subject.':context:'.hash('sha256', $context);
    }

    private function digest(string $key, User|Teacher $user, string $address, ?string $context, string $code): string
    {
        $data = json_encode([
            $key,
            $user->email,
            $user instanceof User ? $user->email_2fa : null,
            $user instanceof User ? $user->getAuthPassword() : null,
            $user instanceof User ? $user->auth_session_version : null,
            $address,
            $context,
            $code,
        ], JSON_THROW_ON_ERROR);

        return hash_hmac('sha256', $data, Crypt::getKey());
    }
}
