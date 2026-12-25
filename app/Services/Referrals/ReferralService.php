<?php

namespace App\Services\Referrals;

use App\Models\Referral;
use App\Models\User;
use App\Support\QueryParam;
use App\Support\SafeExternalFailure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ReferralService
{
    public const SESSION_KEY = 'referral.touch';

    /**
     * Ambiguous glyphs are excluded, as OrganizationService does for join codes, so a code
     * read aloud or retyped from a screenshot cannot become a different valid code.
     */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const CODE_PATTERN = '/^[A-HJ-NP-Z2-9]{8}$/';

    private const MINT_ATTEMPTS = 12;

    public function __construct(
        private readonly ReferralRewardService $rewards,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('edugames.referral.enabled', false);
    }

    public function normalizeCode(string $code): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
    }

    public function isWellFormed(string $code): bool
    {
        return preg_match(self::CODE_PATTERN, $code) === 1;
    }

    public function resolve(string $code): ?User
    {
        $normalized = $this->normalizeCode($code);

        if (! $this->isWellFormed($normalized)) {
            return null;
        }

        return User::query()->where('referral_code', $normalized)->first();
    }

    /**
     * Minted inside the user row's lock: two concurrent reads of the invite page would both
     * probe clear and the loser would hit the unique index with a 500.
     */
    public function codeFor(User $user): string
    {
        if (is_string($user->referral_code) && $user->referral_code !== '') {
            return $user->referral_code;
        }

        return DB::transaction(function () use ($user): string {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->first();

            if (! $locked instanceof User) {
                return '';
            }

            if (is_string($locked->referral_code) && $locked->referral_code !== '') {
                $user->referral_code = $locked->referral_code;

                return $locked->referral_code;
            }

            for ($attempt = 0; $attempt < self::MINT_ATTEMPTS; $attempt++) {
                $code = $this->mint();

                if (User::query()->where('referral_code', $code)->exists()) {
                    continue;
                }

                $locked->forceFill(['referral_code' => $code])->save();
                $user->referral_code = $code;

                return $code;
            }

            throw new \RuntimeException('Could not mint a unique referral code.');
        });
    }

    public function capture(Request $request, string $code): void
    {
        $referrer = $this->resolve($code);

        if (! $referrer instanceof User) {
            return;
        }

        $payload = ['r' => (int) $referrer->getKey(), 't' => Carbon::now()->timestamp];

        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, $payload);
        }

        Cookie::queue(
            (string) config('edugames.referral.cookie', 'edugames_ref'),
            (string) json_encode($payload),
            max(1, (int) config('edugames.referral.window_days', 30)) * 24 * 60,
            '/',
            null,
            null,
            true,
            false,
            'Lax',
        );
    }

    public function captureFromQuery(Request $request): void
    {
        $code = QueryParam::nullable($request, 'ref');

        if (is_string($code) && $code !== '') {
            $this->capture($request, $code);
        }
    }

    /**
     * @return array{referrer_id: int, at: Carbon}|null
     */
    public function stored(Request $request): ?array
    {
        $payload = $request->hasSession()
            ? $request->session()->get(self::SESSION_KEY)
            : null;

        if (! is_array($payload)) {
            $raw = $request->cookie((string) config('edugames.referral.cookie', 'edugames_ref'));
            $payload = is_string($raw) ? json_decode($raw, true) : null;
        }

        if (! is_array($payload)) {
            return null;
        }

        $referrerId = (int) ($payload['r'] ?? 0);
        $at = (int) ($payload['t'] ?? 0);

        if ($referrerId <= 0 || $at <= 0) {
            return null;
        }

        return ['referrer_id' => $referrerId, 'at' => Carbon::createFromTimestamp($at)];
    }

    /**
     * Written at the two UserAuthService seams, after commit, so a failed referral write can
     * never roll back a registration.
     */
    public function recordFromRequest(?Request $request, User $invitee): void
    {
        if (! $this->enabled() || ! $request instanceof Request) {
            return;
        }

        try {
            $touch = $this->stored($request);

            if ($touch === null) {
                return;
            }

            $referrer = User::query()->whereKey($touch['referrer_id'])->first();

            if (! $referrer instanceof User) {
                return;
            }

            $referral = $this->record($referrer, $invitee, $touch['at']);

            // A Google account arrives already verified, so the null-to-set transition the
            // observer watches for never happens on that path. Qualifying here, after the row
            // exists, is also the only safe order: the observer's `created` hook would run
            // before this write and find nothing pending.
            if ($referral instanceof Referral && $invitee->email_verified_at !== null) {
                $this->qualify($invitee);
            }
        } catch (Throwable $exception) {
            Log::warning('referral.record_failed', [
                ...SafeExternalFailure::context($exception),
            ]);
        }
    }

    public function record(User $referrer, User $invitee, Carbon $touchedAt): ?Referral
    {
        if (Referral::query()->where('invitee_user_id', $invitee->getKey())->exists()) {
            return null;
        }

        return Referral::query()->create([
            'referrer_user_id' => $referrer->getKey(),
            'invitee_user_id' => $invitee->getKey(),
            'code' => (string) $referrer->referral_code,
            'status' => Referral::STATUS_PENDING,
            'credit_amounts' => null,
            'qualified_at' => null,
        ]);
    }

    /**
     * Called from every path that verifies an address. Qualification is separate from the
     * registration seam because `createPasswordUser()` writes no `email_verified_at`: the
     * account is created unverified and verified later, by one of four writers.
     */
    public function qualify(User $invitee): void
    {
        if (! $this->enabled()) {
            return;
        }

        try {
            $referral = Referral::query()
                ->where('invitee_user_id', $invitee->getKey())
                ->where('status', Referral::STATUS_PENDING)
                ->first();

            if (! $referral instanceof Referral) {
                return;
            }

            $referral = $this->decide($referral, $invitee);

            if (! $referral instanceof Referral) {
                return;
            }

            $referrer = $referral->referrer()->first();

            if ($referrer instanceof User) {
                $this->rewards->settle($referrer);
            }

            $this->rewards->grantInviteeReward($invitee, $referral);
        } catch (Throwable $exception) {
            // Logged at error, not warning: this swallow exists so a reward failure cannot
            // break the verification that triggered it, and the reward it drops is money. A
            // warning here hid a fatal class-resolution error through five grants.
            Log::error('referral.qualify_failed', [
                'invitee_id' => $invitee->getKey(),
                ...SafeExternalFailure::context($exception),
            ]);
        }
    }

    /**
     * The referrer's row lock is the transaction's first read, so two invitees verified at the same
     * moment are counted against the caps one after the other. Returns the referral only when this
     * call qualified it; rewards are settled by the caller, after the commit.
     */
    private function decide(Referral $pending, User $invitee): ?Referral
    {
        return DB::transaction(function () use ($pending, $invitee): ?Referral {
            User::query()->whereKey($pending->referrer_user_id)->lockForUpdate()->first();

            $referral = Referral::query()
                ->whereKey($pending->getKey())
                ->where('status', Referral::STATUS_PENDING)
                ->lockForUpdate()
                ->first();

            if (! $referral instanceof Referral) {
                return null;
            }

            $reason = $this->rejection($referral, $invitee);

            if ($reason !== null) {
                $referral->forceFill(['status' => Referral::STATUS_REJECTED, 'rejected_reason' => $reason])->save();

                return null;
            }

            $referral->forceFill([
                'status' => Referral::STATUS_QUALIFIED,
                'rejected_reason' => null,
                'credit_amounts' => $this->creditRates(),
                'qualified_at' => Carbon::now(),
            ])->save();

            return $referral;
        });
    }

    /**
     * A ban after qualification stops future credit without clawing back granted time; an
     * un-ban returns the row to `pending` so the next qualification attempt re-reads it. Gated
     * like every other entry point: with the flag off the programme writes nothing, and the
     * table need not exist for an admin to ban an account. The un-ban qualifies only a verified
     * address: `rejection()` reads an unverified one as nothing to refuse, so every other caller
     * of `qualify()` is a path that has just verified.
     */
    public function syncBanState(User $invitee, bool $banned): void
    {
        if (! $this->enabled()) {
            return;
        }

        $referral = Referral::query()->where('invitee_user_id', $invitee->getKey())->first();

        if (! $referral instanceof Referral) {
            return;
        }

        if ($banned && in_array($referral->status, [Referral::STATUS_QUALIFIED, Referral::STATUS_PENDING], true)) {
            $referral->forceFill([
                'status' => Referral::STATUS_VOIDED,
                'rejected_reason' => Referral::REASON_BANNED,
                'voided_at' => Carbon::now(),
            ])->save();

            return;
        }

        if (! $banned && $referral->status === Referral::STATUS_VOIDED
            && $referral->rejected_reason === Referral::REASON_BANNED) {
            $referral->forceFill([
                'status' => Referral::STATUS_PENDING,
                'rejected_reason' => null,
                'voided_at' => null,
            ])->save();

            if ($invitee->email_verified_at !== null) {
                $this->qualify($invitee);
            }
        }
    }

    private function rejection(Referral $referral, User $invitee): ?string
    {
        if ($invitee->email_verified_at === null) {
            return null;
        }

        $referrer = $referral->referrer()->first();

        if (! $referrer instanceof User) {
            return Referral::REASON_SELF;
        }

        if ((int) $referrer->getKey() === (int) $invitee->getKey()) {
            return Referral::REASON_SELF;
        }

        if ($this->sameMailbox((string) $referrer->email, (string) $invitee->email)) {
            return Referral::REASON_SELF;
        }

        if ($this->matchesAnotherInvitee($referral, (string) $invitee->email)) {
            return Referral::REASON_SELF;
        }

        if ((bool) $referrer->is_ban || (bool) $invitee->is_ban) {
            return Referral::REASON_BANNED;
        }

        if ($this->outsideWindow($referral, $invitee)) {
            return Referral::REASON_EXPIRED;
        }

        if ($this->overCap($referrer)) {
            return Referral::REASON_CAPPED;
        }

        return null;
    }

    private function outsideWindow(Referral $referral, User $invitee): bool
    {
        $days = max(1, (int) config('edugames.referral.window_days', 30));
        $registeredAt = $invitee->created_at;

        if (! $registeredAt instanceof Carbon) {
            return false;
        }

        return $registeredAt->greaterThan($referral->created_at?->copy()->addDays($days) ?? $registeredAt);
    }

    private function overCap(User $referrer): bool
    {
        $total = max(0, (int) config('edugames.referral.max_qualified_total', 100));
        $perDay = max(0, (int) config('edugames.referral.max_qualified_per_day', 10));

        $qualified = Referral::query()
            ->where('referrer_user_id', $referrer->getKey())
            ->where('status', Referral::STATUS_QUALIFIED);

        if ($total > 0 && (clone $qualified)->count() >= $total) {
            return true;
        }

        return $perDay > 0 && (clone $qualified)
            ->where('qualified_at', '>=', Carbon::now()->subDay())
            ->count() >= $perDay;
    }

    /**
     * A plain lower-cased comparison can never fire: `users_email_unique` has no `deleted_at`
     * component, so two live accounts cannot share an address. Alias normalisation is the only
     * version of this check that catches anything, because registration accepts `a+1@gmail.com`
     * through `a+100@gmail.com` as 100 verifiable accounts in one mailbox.
     */
    public function sameMailbox(string $first, string $second): bool
    {
        return $this->mailbox($first) === $this->mailbox($second);
    }

    private function matchesAnotherInvitee(Referral $referral, string $email): bool
    {
        $mailbox = $this->mailbox($email);

        foreach (Referral::query()
            ->where('referrer_user_id', $referral->referrer_user_id)
            ->whereKeyNot($referral->getKey())
            ->with('invitee:id,email')
            ->get() as $other) {
            $invitee = $other->invitee()->getResults();

            if ($invitee instanceof User && $this->mailbox((string) $invitee->email) === $mailbox) {
                return true;
            }
        }

        return false;
    }

    private function mailbox(string $email): string
    {
        $email = strtolower(trim($email));

        if ($email === '' || ! str_contains($email, '@')) {
            return $email;
        }

        [$local, $domain] = explode('@', $email, 2);
        $local = explode('+', $local, 2)[0];

        if (in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
            $local = str_replace('.', '', $local);
            $domain = 'gmail.com';
        }

        return $local.'@'.$domain;
    }

    /**
     * @return array<string, int>
     */
    public function creditRates(): array
    {
        $rates = [];

        foreach ((array) config('edugames.referral.credits', []) as $feature => $amount) {
            $amount = max(0, (int) $amount);

            if ($amount > 0) {
                $rates[(string) $feature] = $amount;
            }
        }

        return $rates;
    }

    private function mint(): string
    {
        $code = '';

        for ($i = 0; $i < 8; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }
}
