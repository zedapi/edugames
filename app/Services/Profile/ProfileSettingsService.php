<?php

namespace App\Services\Profile;

use App\Models\Profile;
use App\Models\User;
use App\Services\Mail\EmailDomainGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProfileSettingsService
{
    public const EMAIL_CHANGE_INTERVAL_DAYS = 14;

    public function __construct(
        private readonly EmailDomainGuard $domainGuard = new EmailDomainGuard,
    ) {}

    public function update(User $user, array $data): User
    {
        return DB::transaction(function () use ($user, $data) {
            $profile = $this->ensureProfile($user);

            $user->forceFill([
                'name' => trim((string) $data['name']),
                'username' => strtolower(trim((string) $data['username'])),
            ])->save();

            $profile->forceFill([
                'display_name' => $user->name,
                'country_id' => $data['country_id'] ?? null,
            ])->save();

            return $user->fresh(['profile.avatar', 'profile.country']);
        });
    }

    public function updateCountry(User $user, int $countryId): User
    {
        return DB::transaction(function () use ($user, $countryId) {
            $profile = $this->ensureProfile($user);

            $profile->forceFill([
                'country_id' => $countryId,
            ])->save();

            return $user->fresh(['profile.avatar', 'profile.country']);
        });
    }

    public function updateLocale(User $user, string $locale): User
    {
        return DB::transaction(function () use ($user, $locale) {
            $user->forceFill(['locale' => $locale])->save();

            $this->ensureProfile($user);

            return $user->fresh(['profile.avatar', 'profile.country']);
        });
    }

    public function emailChangeRemainingDays(User $user): int
    {
        $currentEmail = strtolower(trim((string) $user->email));
        if ($currentEmail === '' || $user->hasPlaceholderEmail()) {
            return 0;
        }

        $lastChangeAt = $user->email_verified_at ?: $user->created_at;
        if (! $lastChangeAt) {
            return 0;
        }

        $daysPassed = (int) $lastChangeAt->diffInDays(now());

        return max(0, self::EMAIL_CHANGE_INTERVAL_DAYS - $daysPassed);
    }

    public function ensureEmailCanBeChanged(User $user, string $email): void
    {
        $email = strtolower(trim($email));
        $currentEmail = strtolower(trim((string) $user->email));

        if ($email === '') {
            throw ValidationException::withMessages([
                'email' => __('validation.required', ['attribute' => 'email']),
            ]);
        }

        if ($currentEmail !== '' && $currentEmail === $email) {
            throw ValidationException::withMessages([
                'email' => __('profile.email_same_as_current'),
            ]);
        }

        $remainingDays = $this->emailChangeRemainingDays($user);
        if ($remainingDays > 0 && ! $this->domainGuard->isBlocked($currentEmail)) {
            throw ValidationException::withMessages([
                'email' => __('profile.email_change_wait', ['days' => $remainingDays]),
            ]);
        }

        $exists = User::query()
            ->where('email', $email)
            ->where($user->getKeyName(), '!=', $user->getKey())
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'email' => __('validation.unique', ['attribute' => 'email']),
            ]);
        }
    }

    private function ensureProfile(User $user): Profile
    {
        $profile = $user->profile()->firstOrCreate(
            [],
            [
                'display_name' => $user->name,
            ],
        );

        if (! $profile instanceof Profile) {
            throw new \RuntimeException('Failed to resolve profile record.');
        }

        return $profile;
    }
}
