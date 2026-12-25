<?php

namespace App\Services\Auth;

use App\Enums\MailSendResult;
use App\Models\AuthVerificationCode;
use App\Models\User;
use App\Support\EmailAddress;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;

class AuthCodeService
{
    public const PURPOSE_EMAIL_VERIFICATION = 'email_verification';

    public const PURPOSE_PASSWORD_RESET = 'password_reset';

    public const PURPOSE_EMAIL_CHANGE = 'email_change';

    public const PURPOSE_ACCOUNT_RESTORE = 'account_restore';

    /**
     * Progressive resend cool-down (seconds) applied after each issued code:
     * 1st resend after 1 min, then 3 min, 5 min, and 10 min for every one after.
     */
    private const RESEND_SCHEDULE = [60, 180, 300, 600];

    public function __construct(
        private readonly AuthCodeMailService $mail,
    ) {}

    public function issue(User $user, string $purpose, ?string $locale = null): MailSendResult
    {
        return $this->issueToRecipient(
            $user,
            $purpose,
            (string) $user->email,
            (string) $user->name,
            $locale
        );
    }

    public function issueToRecipient(
        User $user,
        string $purpose,
        string $email,
        string $name,
        ?string $locale = null
    ): MailSendResult {
        $email = strtolower(trim($email));
        $name = trim($name);

        if ($email === '') {
            return MailSendResult::Failed;
        }

        $ttlMinutes = (int) config('edugames.auth.verification_code_ttl_minutes', 15);
        $ttlMinutes = max(5, $ttlMinutes);
        $code = (string) random_int(100000, 999999);

        $record = AuthVerificationCode::create([
            'user_id' => $user->id,
            'email' => $email,
            'purpose' => $purpose,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes($ttlMinutes),
        ]);

        $result = $this->mail->sendTo($email, $name, $purpose, $code, $ttlMinutes, $locale ?: $user->locale);

        if ($result->isSent()) {
            // Only once the replacement is actually delivered: a failed or blocked resend
            // must not strip the recipient of the code they already hold.
            AuthVerificationCode::query()
                ->where('user_id', $user->id)
                ->where('purpose', $purpose)
                ->whereNull('consumed_at')
                ->whereKeyNot($record->getKey())
                ->update(['consumed_at' => now()]);

            $this->recordIssue($user, $purpose);

            return $result;
        }

        $record->forceFill(['consumed_at' => now()])->save();

        return $result;
    }

    /**
     * Seconds the user must still wait before another code may be resent (0 = ready).
     */
    public function secondsUntilResend(User $user, string $purpose): int
    {
        $state = $this->resendState($user, $purpose);

        return $this->secondsUntilResendFromState(
            (int) ($state['count'] ?? 0),
            (int) ($state['at'] ?? 0),
        );
    }

    /**
     * Cooldown seconds for a raw (count, issuedAt) pair. Shared by the real
     * cache-backed flow and the decoy (unknown-email) flow so both are timed
     * with the exact same progressive schedule and cannot be told apart.
     */
    public function secondsUntilResendFromState(int $count, int $issuedAt): int
    {
        if ($count <= 0) {
            return 0;
        }

        $index = min($count - 1, count(self::RESEND_SCHEDULE) - 1);

        return max(0, self::RESEND_SCHEDULE[$index] - (now()->timestamp - $issuedAt));
    }

    /**
     * Unix timestamp when the next resend becomes available (for the UI countdown).
     */
    public function nextResendAvailableAt(User $user, string $purpose): int
    {
        return now()->timestamp + $this->secondsUntilResend($user, $purpose);
    }

    private function resendCacheKey(User $user, string $purpose): string
    {
        return "auth_resend:{$purpose}:{$user->id}";
    }

    /**
     * @return array{count: int, at: int}
     */
    private function resendState(User $user, string $purpose): array
    {
        $state = Cache::get($this->resendCacheKey($user, $purpose));

        return is_array($state) ? $state : ['count' => 0, 'at' => 0];
    }

    private function recordIssue(User $user, string $purpose): void
    {
        $state = $this->resendState($user, $purpose);
        $count = (int) ($state['count'] ?? 0) + 1;

        Cache::put(
            $this->resendCacheKey($user, $purpose),
            ['count' => $count, 'at' => now()->timestamp],
            now()->addMinutes(30),
        );
    }

    public function voidRecovery(User $user): void
    {
        Password::broker()->deleteToken($user);

        AuthVerificationCode::query()
            ->where('user_id', $user->getKey())
            ->where('purpose', self::PURPOSE_PASSWORD_RESET)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);
    }

    public function voidEmailVerification(User $user): void
    {
        AuthVerificationCode::query()
            ->where('user_id', $user->getKey())
            ->where('purpose', self::PURPOSE_EMAIL_VERIFICATION)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);
    }

    public function recoveryAddressKey(string $email): string
    {
        return hash('sha256', strtolower(trim($email)));
    }

    public function secondsUntilRecoveryRequest(string $addressKey): int
    {
        $state = $this->recoveryRequestState($addressKey);

        return $this->secondsUntilResendFromState($state['count'], $state['at']);
    }

    public function claimRecoveryRequest(string $addressKey): bool
    {
        $key = $this->recoveryRequestCacheKey($addressKey);

        return (bool) Cache::lock($key.':lock', 5)->get(function () use ($addressKey, $key): bool {
            if ($this->secondsUntilRecoveryRequest($addressKey) > 0) {
                return false;
            }

            Cache::put(
                $key,
                ['count' => $this->recoveryRequestState($addressKey)['count'] + 1, 'at' => now()->timestamp],
                now()->addMinutes(30),
            );

            return true;
        });
    }

    private function recoveryRequestCacheKey(string $addressKey): string
    {
        return 'auth_recovery_request:'.$addressKey;
    }

    /**
     * @return array{count: int, at: int}
     */
    private function recoveryRequestState(string $addressKey): array
    {
        $state = Cache::get($this->recoveryRequestCacheKey($addressKey));

        return is_array($state) ? $state : ['count' => 0, 'at' => 0];
    }

    public function consume(User $user, string $purpose, string $code, ?string $email = null, ?string $absentHash = null): bool
    {
        $unusable = static function () use ($code, $absentHash): bool {
            if ($absentHash !== null) {
                Hash::check($code, $absentHash);
            }

            return false;
        };

        $query = AuthVerificationCode::query()
            ->where('user_id', $user->id)
            ->where('purpose', $purpose)
            ->whereNull('consumed_at');

        $email = EmailAddress::normalize($email);
        if ($email !== '') {
            $query->where('email', $email);
        }

        $record = $query->latest('id')->first();

        if (! $record || ($email !== '' && ! EmailAddress::matches($record->email, $email))) {
            return $unusable();
        }

        // One-time credential: re-read the row under a lock so parallel requests
        // with the same code serialize and exactly one consumption succeeds.
        return DB::transaction(function () use ($record, $code, $purpose, $unusable): bool {
            $locked = AuthVerificationCode::query()
                ->whereKey($record->getKey())
                ->whereNull('consumed_at')
                ->lockForUpdate()
                ->first();

            if (! $locked || $locked->expires_at->isPast()) {
                return $unusable();
            }

            $maxAttempts = $purpose === self::PURPOSE_PASSWORD_RESET
                ? (int) config('edugames.auth.password_reset_code_max_attempts', 20)
                : (int) config('edugames.auth.verification_code_max_attempts', 5);
            if ($locked->attempts >= max(1, $maxAttempts)) {
                return $unusable();
            }

            $locked->forceFill(['attempts' => $locked->attempts + 1])->save();

            if (! Hash::check($code, $locked->code_hash)) {
                return false;
            }

            $consumed = AuthVerificationCode::query()
                ->whereKey($locked->getKey())
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);

            return $consumed === 1;
        });
    }
}
