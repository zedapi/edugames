<?php

namespace App\Services\Notifications;

use App\Enums\EmailNotificationCategory;
use App\Models\EmailSuppression;
use App\Models\User;
use App\Models\UserEmailPreference;
use App\Models\UserEmailPreferenceEvent;
use App\Support\Localization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The single gate every bulk e-mail passes through.
 *
 * Both the recipient preview in the admin panel and the per-recipient send read
 * this class, so the number the admin approves and the set that is actually
 * mailed are produced by one rule rather than two that can drift.
 */
class EmailAudienceResolver
{
    /**
     * Narrow a user query to the accounts that may receive one category.
     *
     * @param  Builder<User>  $users
     * @return Builder<User>
     */
    public function eligible(Builder $users, EmailNotificationCategory $category): Builder
    {
        $query = $users
            ->whereNotNull('users.email')
            ->where('users.email', '!=', '')
            // A never-confirmed address is not proven to belong to the account
            // holder, so it never receives bulk mail.
            ->whereNotNull('users.email_verified_at')
            ->where('users.is_ban', false)
            // The address is the authority; `user_id` is a projection of it kept truthful by
            // AppObserversSuppressionLinkObserver, because no portable expression can hash
            // `users.email` in SQL across MySQL and SQLite.
            // A row recorded against this host's own sending reputation is not a refusal of
            // the recipient, so it is read here as well: the account stays mailable while
            // the evidence stays on the list for the operator.
            ->whereNotIn(
                'users.id',
                EmailSuppression::query()->suppressing()->whereNotNull('user_id')->select('user_id'),
            )
            // Nothing writes `withdrawn_at` any more (O-112), but a row written before that
            // ruling may carry one and it is an act of the subject. A reader that ignored it
            // would take the permissive side of an absent answer (retro-06).
            ->whereDoesntHave('consents', fn (Builder $consent): Builder => $consent->whereNotNull('withdrawn_at'));

        // Every bulk category is opt-out, so eligibility is the absence of a refusal for
        // that one category and never a recorded subscription. A row holding any other
        // value than `subscribed` counts as a refusal, so an unrecognised state fails closed.
        return $query->whereDoesntHave('emailPreferences', fn (Builder $preference): Builder => $preference
            ->where('category', $category->value)
            ->where('state', '!=', UserEmailPreference::STATE_SUBSCRIBED));
    }

    /**
     * The same decision for one user, used at send time. A row that passed the
     * audience query minutes ago can have unsubscribed since.
     */
    public function allows(User $user, EmailNotificationCategory $category): bool
    {
        $email = trim((string) $user->email);

        if ($email === '' || $user->email_verified_at === null || $user->is_ban) {
            return false;
        }

        if (EmailSuppression::suppresses($email)) {
            return false;
        }

        if ($user->consents()->whereNotNull('withdrawn_at')->exists()) {
            return false;
        }

        $state = UserEmailPreference::query()
            ->where('user_id', $user->getKey())
            ->where('category', $category->value)
            ->value('state');

        return $state === null || $state === UserEmailPreference::STATE_SUBSCRIBED;
    }

    public function unsubscribe(
        User $user,
        EmailNotificationCategory $category,
        string $source,
        ?string $note = null,
        ?User $recordedBy = null,
    ): void {
        $this->record($user, $category, UserEmailPreference::STATE_UNSUBSCRIBED, $source, $note, $recordedBy);
    }

    public function subscribe(
        User $user,
        EmailNotificationCategory $category,
        string $source,
        ?string $note = null,
        ?User $recordedBy = null,
    ): void {
        $this->record($user, $category, UserEmailPreference::STATE_SUBSCRIBED, $source, $note, $recordedBy);
    }

    /**
     * The current state of every broadcastable category for one account.
     *
     * @return array<string, bool>
     */
    public function states(User $user): array
    {
        $rows = UserEmailPreference::query()
            ->where('user_id', $user->getKey())
            ->pluck('state', 'category');

        $states = [];

        foreach (EmailNotificationCategory::broadcastable() as $category) {
            $state = $rows->get($category->value);

            $states[$category->value] = $state === null || $state === UserEmailPreference::STATE_SUBSCRIBED;
        }

        return $states;
    }

    /**
     * Whether the account holder themselves refused this category.
     *
     * A one-click unsubscribe is the strongest signal the platform ever gets,
     * and the preferences row is overwritten in place, so without this check an
     * administrator could erase that refusal and leave nothing behind saying so.
     */
    public function isSelfUnsubscribed(User $user, EmailNotificationCategory $category): bool
    {
        $row = UserEmailPreference::query()
            ->where('user_id', $user->getKey())
            ->where('category', $category->value)
            ->first(['state', 'source']);

        return $row !== null
            && $row->state === UserEmailPreference::STATE_UNSUBSCRIBED
            && in_array($row->source, [
                UserEmailPreference::SOURCE_UNSUBSCRIBE_LINK,
                UserEmailPreference::SOURCE_PROFILE,
            ], true);
    }

    /**
     * The decision history for one account, newest first.
     *
     * @return Collection<int, UserEmailPreferenceEvent>
     */
    public function history(User $user, int $limit = 50): Collection
    {
        return UserEmailPreferenceEvent::query()
            ->with('recordedBy:id,name')
            ->where('user_id', $user->getKey())
            ->orderByDesc('id')
            ->limit(max(1, min($limit, 200)))
            ->get();
    }

    private function record(
        User $user,
        EmailNotificationCategory $category,
        string $state,
        string $source,
        ?string $note,
        ?User $recordedBy,
    ): void {
        $acceptedAt = now();

        DB::transaction(function () use ($user, $category, $state, $source, $note, $recordedBy, $acceptedAt): void {
            UserEmailPreference::query()->updateOrCreate(
                ['user_id' => $user->getKey(), 'category' => $category->value],
                [
                    'state' => $state,
                    'source' => $source,
                    'note' => $note,
                    'recorded_by_id' => $recordedBy?->getKey(),
                    'accepted_at' => $acceptedAt,
                ],
            );

            // The row above is overwritten on every change; this one never is,
            // so a later reader can still see who decided what and when.
            UserEmailPreferenceEvent::query()->create([
                'user_id' => $user->getKey(),
                'category' => $category->value,
                'state' => $state,
                'source' => $source,
                'note' => $note,
                'recorded_by_id' => $recordedBy?->getKey(),
                'locale' => Localization::normalize((string) $user->preferredLocale()),
                // Null when an operator recorded the choice: the request address is then
                // the administrator's, and the published text describes this field as the
                // address the choice was made from by the account holder.
                'ip_hash' => $source === UserEmailPreference::SOURCE_ADMIN ? null : $this->requestIpHash(),
                'accepted_at' => $acceptedAt,
            ]);
        });
    }

    private function requestIpHash(): ?string
    {
        $ip = trim((string) request()->ip());

        return $ip === '' ? null : hash('sha256', $ip);
    }

    /**
     * Records a hard bounce, a complaint or a manual block. The account is
     * linked whenever one exists so the audience query can exclude it; the hash
     * is what survives once the account is gone.
     */
    public function suppress(string $email, string $reason, ?string $note = null): void
    {
        $address = mb_strtolower(trim($email));

        if ($address === '') {
            return;
        }

        EmailSuppression::query()->updateOrCreate(
            ['email_hash' => EmailSuppression::hash($address)],
            [
                'user_id' => $this->accountIdForAddress($address),
                'reason' => $reason,
                'suppressed_at' => now(),
                'note' => self::withoutAddresses($note),
            ],
        );
    }

    /**
     * Keep the account projection on the suppression list truthful after an address moves.
     *
     * The list is keyed on the address, so a suppression follows the address and never the
     * person: the account that gave up a bounced address becomes mailable again, and an
     * account that takes on an already-suppressed address is excluded from that moment.
     * Called for every write of `users.email`, registration included, so a late
     * registration on a suppressed address is covered by the same path as a change.
     */
    public function relinkSuppressions(User $user, ?string $previousEmail = null): void
    {
        $userId = (int) $user->getKey();

        if ($userId <= 0) {
            return;
        }

        $previous = mb_strtolower(trim((string) $previousEmail));

        if ($previous !== '') {
            EmailSuppression::query()
                ->where('email_hash', EmailSuppression::hash($previous))
                ->where('user_id', $userId)
                ->update(['user_id' => null]);
        }

        $current = mb_strtolower(trim((string) $user->email));

        if ($current === '') {
            return;
        }

        EmailSuppression::query()
            ->where('email_hash', EmailSuppression::hash($current))
            ->update(['user_id' => $userId]);
    }

    /**
     * The published wording says this table holds a hash and not the address, and a
     * provider's bounce text routinely quotes the rejected address back at us.
     */
    private static function withoutAddresses(?string $note): ?string
    {
        if ($note === null) {
            return null;
        }

        $clean = trim((string) preg_replace('/[^\s<>"\'()\[\],;:]+@[^\s<>"\'()\[\],;:]+/u', '[address]', $note));

        return $clean === '' ? null : $clean;
    }

    private function accountIdForAddress(string $address): ?int
    {
        // Equality first so the unique index on `users.email` serves the lookup; the
        // MySQL collation is case-insensitive. The scan is the SQLite miss-fallback.
        $id = User::query()->where('email', $address)->value('id')
            ?? User::query()->whereRaw('LOWER(email) = ?', [$address])->value('id');

        return $id === null ? null : (int) $id;
    }
}
