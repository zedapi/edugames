<?php

namespace App\Services\Auth;

use App\Exceptions\GoogleIdentityMismatchException;
use App\Exceptions\GoogleAccountRestoreOfferedException;
use App\Exceptions\GoogleRegistrationRequiredException;
use App\Models\Profile;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Analytics\CampaignAttributionService;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Legal\ConsentContext;
use App\Services\Legal\ConsentService;
use App\Services\Profile\AccountRestoreService;
use App\Services\Referrals\ReferralService;
use App\Support\EmailAddress;
use App\Support\Localization;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class UserAuthService
{
    public function __construct(
        private readonly UsernameService $usernames,
        private readonly FreeSubscriptionService $freeSubscriptions,
        private readonly RegistrationAvailability $registration,
        private readonly ConsentService $consents,
        private readonly DeviceSessionService $devices,
        private readonly LoginUserResolver $loginUsers,
        private readonly CampaignAttributionService $attribution,
        private readonly ReferralService $referrals,
        private readonly AccountRestoreService $restores,
        private readonly AuthCodeService $codes,
    ) {}

    public function createPasswordUser(array $data, ConsentContext $consent): User
    {
        $this->registration->ensureEnabled();

        return DB::transaction(function () use ($data, $consent) {
            $user = User::create([
                'name' => trim((string) $data['name']),
                'username' => strtolower(trim((string) $data['username'])),
                'email' => strtolower(trim((string) $data['email'])),
                'locale' => app()->getLocale(),
                'registered_via' => 'email',
                'password' => $data['password'],
            ]);
            $user->forceFill([
                'password_changed_at' => now(),
            ])->save();

            Profile::create([
                'user_id' => $user->id,
                'display_name' => $user->name,
            ]);

            $this->consents->recordRegistrationAcceptance($user, $consent);
            $this->attachCampaign($user);

            // Attach the free plan at registration so the allowance exists before
            // first login. The login listener stays as an idempotent safety net.
            $this->freeSubscriptions->ensure($user);

            return $user;
        });
    }

    /**
     * Both are written after the registration commits, never inside it: an account must exist
     * even when its campaign or its referrer cannot be recorded.
     */
    private function attachCampaign(User $user): void
    {
        DB::afterCommit(function () use ($user): void {
            $this->attribution->attachToUser(request(), $user);
            $this->referrals->recordFromRequest(request(), $user);
        });
    }

    public function findLoginUser(string $login): ?User
    {
        return $this->loginUsers->resolve($login);
    }

    public function findClosedLoginUser(string $login): ?User
    {
        return $this->loginUsers->resolveClosed($login);
    }

    public function ensureCanLogin(User $user): void
    {
        if ($user->isBanned()) {
            throw ValidationException::withMessages([
                'username' => __('auth.messages.account_banned'),
            ]);
        }

        if ($user->email_verified_at === null) {
            session(['auth.pending_verification_user_id' => $user->id]);
            session()->forget('auth.pending_verification_via_google');

            throw ValidationException::withMessages([
                'username' => __('auth.messages.email_not_verified'),
            ]);
        }
    }

    public function loginPath(): string
    {
        return Localization::path('/login');
    }

    public function afterLoginPath(): string
    {
        return Localization::path('/dashboard');
    }

    public function findPasswordResetUser(string $email): ?User
    {
        return User::query()
            ->where('email', strtolower(trim($email)))
            ->first();
    }

    public function updatePassword(User $user, string $password, bool $provesAddress = false): void
    {
        $promoted = $provesAddress && $user->email_verified_at === null;

        $user->forceFill([
            'password' => Hash::make($password),
            'remember_token' => Str::random(60),
            'password_changed_at' => now(),
            'email_verified_at' => $user->email_verified_at ?: ($provesAddress ? now() : null),
        ])->save();

        $this->codes->voidRecovery($user);

        if ($promoted) {
            $this->codes->voidEmailVerification($user);
        }
    }

    public function findOrCreateGoogleUser(array $profile, ConsentContext $consent): User
    {
        return $this->resolveGoogleUser($profile, $consent);
    }

    /**
     * Sign-in only: the path One Tap takes while `GOOGLE_ONE_TAP_REGISTRATION` is off, where an
     * unknown identity is refused instead of registered.
     */
    public function findGoogleUserForSignIn(array $profile): User
    {
        return $this->resolveGoogleUser($profile, null);
    }

    private function resolveGoogleUser(array $profile, ?ConsentContext $consent): User
    {
        $providerId = $this->firstProfileValue($profile, [
            'sub',
            'provider_id',
            'user_metadata.sub',
            'user_metadata.provider_id',
        ]);
        $email = strtolower($this->firstProfileValue($profile, [
            'email',
            'user_metadata.email',
        ]));
        $name = $this->googleDisplayName($profile, $email);
        $usernameSource = $this->googleUsernameSource($profile, $name, $email);

        if ($providerId === '' || $email === '') {
            throw ValidationException::withMessages([
                'google' => __('auth.messages.google_profile_invalid'),
            ]);
        }

        return DB::transaction(function () use ($providerId, $email, $name, $usernameSource, $profile, $consent) {
            $social = SocialAccount::query()
                ->where('provider', 'google')
                ->where('provider_id', $providerId)
                ->first();

            if ($social && ! $social->user) {
                $social->delete();
                $social = null;
            }

            if ($social) {
                return $this->signInLinkedGoogleAccount($social, $email, $name, $profile);
            }

            if (! Str::isAscii($email)) {
                throw ValidationException::withMessages([
                    'google' => __('auth.messages.google_profile_invalid'),
                ]);
            }

            // users_email_unique covers soft-deleted rows, so a deleted owner would turn the
            // INSERT below into a duplicate-key 500 instead of an answerable error.
            $closed = User::onlyTrashed()->where('email', $email)->first();

            $this->ensureGoogleAddressMatches($closed, $email, $providerId);

            if ($closed instanceof User) {
                // O-134: inside the window the refusal becomes the restore offer. The address is
                // the only key left — the social link went with the close — so a Google account
                // whose address has since changed does not reach this branch at all.
                if ($this->restores->restorable($closed)) {
                    // SEC-04: the grant is written onto a fresh session id, as the one-tap claim is.
                    session()->migrate(true);
                    session([
                        'auth.pending_restore_user_id' => $closed->getKey(),
                        'auth.pending_restore_google' => ['email' => $email],
                    ]);

                    throw new GoogleAccountRestoreOfferedException;
                }

                throw ValidationException::withMessages([
                    'google' => __('auth.messages.google_account_deleted'),
                ]);
            }

            $user = User::query()->where('email', $email)->lockForUpdate()->first();

            $this->ensureGoogleAddressMatches($user, $email, $providerId);

            $googleLinks = $user ? $this->lockedGoogleLinks($user) : collect();
            $sameIdentity = $googleLinks->first(fn (SocialAccount $link): bool => (string) $link->provider_id === $providerId);

            if ($sameIdentity instanceof SocialAccount) {
                return $this->signInLinkedGoogleAccount($sameIdentity->setRelation('user', $user), $email, $name, $profile);
            }

            // Refused before the unverified branch so no password, session or link is touched.
            if ($user && $googleLinks->isNotEmpty()) {
                Log::warning('auth.google_identity_mismatch', [
                    'user_id' => $user->getKey(),
                    'provider_id_hash' => hash('sha256', $providerId),
                    'email_hash' => hash('sha256', $email),
                ]);

                throw new GoogleIdentityMismatchException($user);
            }

            if (! $user) {
                $this->registration->ensureEnabled();

                if ($consent === null) {
                    throw new GoogleRegistrationRequiredException;
                }

                $user = User::create([
                    'name' => $name,
                    'username' => $this->usernames->suggest($usernameSource, $email),
                    'email' => $email,
                    'registered_via' => 'google',
                    'locale' => app()->getLocale(),
                    'password' => Str::random(48),
                ]);
                $user->forceFill([
                    'email_verified_at' => now(),
                    'password_changed_at' => null,
                ])->save();

                Profile::create([
                    'user_id' => $user->id,
                    'display_name' => $user->name,
                ]);

                $this->consents->recordRegistrationAcceptance($user, $consent);
                $this->attachCampaign($user);
            } else {
                $updates = ['email_verified_at' => $user->email_verified_at ?: now()];
                $unverified = $user->email_verified_at === null;

                // A row registered by e-mail and never verified may belong to a stranger who typed
                // this address: Google proves the address, not that password, so the credential is
                // neutralised before the row is promoted to verified (pre-hijack, retro-30).
                if ($unverified) {
                    $updates += [
                        'password' => Str::random(48),
                        'password_changed_at' => null,
                        'registered_via' => 'google',
                    ];
                }

                $this->ensureIdentityFields($user, $email, $name, $updates);

                if ($unverified) {
                    $this->codes->voidRecovery($user);
                    $this->codes->voidEmailVerification($user);
                    $this->devices->revokeAllSessionsForUser($user);
                }
            }

            SocialAccount::create([
                'user_id' => $user->id,
                'provider' => 'google',
                'provider_id' => $providerId,
                'email' => $email,
                'profile' => $profile,
            ]);

            return $user;
        });
    }

    private function ensureGoogleAddressMatches(?User $user, string $email, string $providerId): void
    {
        // An account is the same one only when its address is byte-equal.
        if ($user === null || EmailAddress::matches($user->email, $email)) {
            return;
        }

        Log::warning('auth.google_address_mismatch', [
            'user_id' => $user->getKey(),
            'provider_id_hash' => hash('sha256', $providerId),
            'email_hash' => hash('sha256', $email),
        ]);

        throw ValidationException::withMessages([
            'google' => __('auth.messages.google_failed'),
        ]);
    }

    /**
     * @return Collection<int, SocialAccount>
     */
    private function lockedGoogleLinks(User $user): Collection
    {
        return SocialAccount::query()
            ->where('user_id', $user->getKey())
            ->where('provider', 'google')
            ->lockForUpdate()
            ->get();
    }

    private function signInLinkedGoogleAccount(SocialAccount $social, string $email, string $name, array $profile): User
    {
        $social->forceFill([
            'email' => $email,
            'profile' => $profile,
        ])->save();

        $sameAddress = strtolower(trim((string) $social->user->email)) === $email;
        $promoted = $sameAddress && $social->user->email_verified_at === null;

        $this->ensureIdentityFields($social->user, $email, $name, [
            'email_verified_at' => $social->user->email_verified_at ?: ($sameAddress ? now() : null),
            'registered_via' => $social->user->registered_via ?: 'google',
        ]);

        if ($promoted) {
            $this->codes->voidEmailVerification($social->user);
        }

        return $social->user;
    }

    private function googleDisplayName(array $profile, string $email): string
    {
        $name = Str::squish($this->firstProfileValue($profile, [
            'full_name',
            'name',
            'user_metadata.full_name',
            'user_metadata.name',
        ]));

        if ($name === '') {
            $name = $this->googleUsernameSource($profile, '', '');
        }

        if ($name !== '') {
            return Str::limit($name, 120, '');
        }

        return $this->usernames->displayNameFromEmail($email);
    }

    private function googleUsernameSource(array $profile, string $name, string $email): string
    {
        $givenName = $this->firstProfileValue($profile, [
            'given_name',
            'first_name',
            'user_metadata.given_name',
            'user_metadata.first_name',
        ]);
        $familyName = $this->firstProfileValue($profile, [
            'family_name',
            'last_name',
            'user_metadata.family_name',
            'user_metadata.last_name',
        ]);
        $fromParts = Str::squish(trim($givenName.' '.$familyName));

        if ($fromParts !== '') {
            return $fromParts;
        }

        return $name !== '' ? $name : $email;
    }

    private function firstProfileValue(array $profile, array $keys): string
    {
        foreach ($keys as $key) {
            $value = data_get($profile, $key);

            if (is_scalar($value)) {
                $value = trim((string) $value);

                if ($value !== '') {
                    return $value;
                }
            }
        }

        return '';
    }

    private function ensureIdentityFields(User $user, string $email, string $name, array $extra = []): void
    {
        $updates = $extra;

        if (trim((string) $user->name) === '') {
            $updates['name'] = $name;
        }

        if (trim((string) $user->username) === '') {
            $updates['username'] = $this->usernames->suggest($email, $email, (int) $user->getKey());
        }

        if ($updates !== []) {
            $user->forceFill($updates)->save();
        }
    }
}
