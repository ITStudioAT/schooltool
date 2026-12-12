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
            AdminEmailCodePurpose::TeachingStudentLogin,
            AdminEmailCodePurpose::TimetableStudentLogin,
            AdminEmailCodePurpose::RestaurantLogin,
            AdminEmailCodePurpose::SchoolRegistration,
            AdminEmailCodePurpose::SchoolRegistrationLogin,
        ], true);

        $publicRegistration = $context !== null && in_array($purpose, [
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
                    $this->reservePublicRegistrationDelivery((int) $user->school_id);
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

    public function reservePublicRegistrationDelivery(int $schoolId): void
    {
        $cache = Cache::store('database');
        $minute = intdiv(now()->timestamp, 60);
        $key = "public-registration-deliveries:{$schoolId}:{$minute}";

        $cache->add($key, 0, 120);
        $reserved = $cache->increment($key);
        abort_unless(is_int($reserved), 503, 'Der Bestätigungscode konnte nicht gesendet werden.');
        abort_if($reserved > (int) config('schooltool.public_registration_code_limit'), 429, 'Bitte warten Sie, bevor Sie einen neuen Code anfordern.');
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
