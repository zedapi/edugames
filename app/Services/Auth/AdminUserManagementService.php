<?php

namespace App\Services\Auth;

use App\Enums\EmailNotificationCategory;
use App\Enums\SubscriptionStatus;
use App\Mail\Auth\AdminAccountStateChangedMail;
use App\Mail\Auth\AdminPasswordChangedMail;
use App\Models\FreeGameRanking;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\SocialAccount;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserEmailPreference;
use App\Notifications\Auth\AdminPasswordResetLinkNotification;
use App\Services\Admin\AdminAuditLogService;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\ProviderCancellationService;
use App\Services\Games\FreeGameLeaderboardService;
use App\Services\Mail\Auth\EmailRebindAlertService;
use App\Services\Notifications\EmailAudienceResolver;
use App\Services\Profile\AccountDeletionService;
use App\Services\Notifications\TelegramLinkService;
use App\Services\Organizations\InviteService;
use App\Services\Profile\AccountRestoreService;
use App\Support\SafeExternalFailure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Throwable;

class AdminUserManagementService
{
    public const GOOGLE_UNLINK_EVIDENCE = [
        'payment_provider_proof',
        'telegram_confirmation',
        'prior_support_thread',
        'private_set_content',
    ];

    public function __construct(
        private readonly DeviceSessionService $devices,
        private readonly AdminAuditLogService $audit,
        private readonly AccountRestoreService $restores,
    ) {}

    public function roleOptionsFor(?User $actor): array
    {
        return $this->roleQueryFor($actor)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    public function canManageRoles(?User $actor): bool
    {
        if (! $actor) {
            return false;
        }

        return $actor->isSuperAdmin()
            && $actor->hasAdminPermission(config('admin.permissions.roles_manage'));
    }

    public function toggleBan(User $actor, User $target): bool
    {
        return $this->setBanState($actor, $target, ! $target->isBanned());
    }

    public function setBanState(User $actor, User $target, bool $isBanned): bool
    {
        $this->assertCanUpdate($actor, $target);

        $wasBanned = $target->isBanned();

        if ($wasBanned === $isBanned) {
            return $isBanned;
        }

        return DB::transaction(function () use ($actor, $target, $isBanned, $wasBanned): bool {
            $target->forceFill([
                'is_ban' => $isBanned,
            ])->save();

            if ($isBanned) {
                $this->devices->revokeAllSessionsForUser($target);
                $this->stopRenewals((int) $target->getKey());
            }

            $this->audit->record(
                $actor,
                $target,
                $isBanned ? 'user.banned' : 'user.unbanned',
                $isBanned ? __('admin.audit.summaries.user_banned') : __('admin.audit.summaries.user_unbanned'),
                before: ['is_ban' => $wasBanned],
                after: ['is_ban' => $isBanned],
            );

            $this->notifyAndEmailTargetUser(
                $actor,
                $target,
                $isBanned ? 'error' : 'success',
                $isBanned ? 'notifications.account.banned_title' : 'notifications.account.unbanned_title',
                $isBanned ? 'notifications.account.banned_message' : 'notifications.account.unbanned_message',
                [
                    'status' => $isBanned ? 'banned' : 'unbanned',
                ],
            );

            return $isBanned;
        });
    }

    private function stopRenewals(int $userId): void
    {
        Subscription::query()
            ->where('user_id', $userId)
            ->locallyRenewed()
            ->where('auto_renew', true)
            ->update(['auto_renew' => false]);

        app(ProviderCancellationService::class)->request($userId);
    }

    public function toggleVerify(User $actor, User $target): bool
    {
        return $this->setVerifyState($actor, $target, ! $target->isVerified());
    }

    public function setVerifyState(User $actor, User $target, bool $isVerified): bool
    {
        $this->assertCanUpdate($actor, $target);

        $wasVerified = $target->isVerified();

        if ($wasVerified === $isVerified) {
            return $isVerified;
        }

        return DB::transaction(function () use ($actor, $target, $isVerified, $wasVerified): bool {
            $target->forceFill([
                'is_verified' => $isVerified,
                'email_verified_at' => $isVerified ? ($target->email_verified_at ?? now()) : $target->email_verified_at,
            ])->save();

            $this->audit->record(
                $actor,
                $target,
                $isVerified ? 'user.verified' : 'user.unverified',
                $isVerified ? __('admin.audit.summaries.user_verified') : __('admin.audit.summaries.user_unverified'),
                before: ['is_verified' => $wasVerified],
                after: ['is_verified' => $isVerified],
            );

            $this->notifyAndEmailTargetUser(
                $actor,
                $target,
                $isVerified ? 'success' : 'warning',
                $isVerified ? 'notifications.account.verified_title' : 'notifications.account.unverified_title',
                $isVerified ? 'notifications.account.verified_message' : 'notifications.account.unverified_message',
                [
                    'status' => $isVerified ? 'verified' : 'unverified',
                ],
            );

            return $isVerified;
        });
    }

    public function requestPasswordReset(User $actor, User $target): bool
    {
        $this->assertCanUpdate($actor, $target);

        $locale = $target->preferredLocale();

        try {
            $status = Password::broker(config('auth.defaults.passwords'))
                ->sendResetLink(
                    ['email' => $target->getEmailForPasswordReset()],
                    function (User $user, string $token) use ($locale): void {
                        $user->notify(new AdminPasswordResetLinkNotification($token, $locale));
                    },
                );
        } catch (\Throwable $exception) {
            // The reset notification is sent synchronously, so any transport
            // failure (e.g. SMTP host down) lands here — surface a clean
            // message instead of a 500 and never report a false success.
            report($exception);

            throw ValidationException::withMessages([
                'email' => __('auth.messages.mail_send_failed'),
            ]);
        }

        if ($status !== Password::RESET_LINK_SENT) {
            $message = match ($status) {
                Password::RESET_THROTTLED => __('auth.messages.password_reset_request_throttled'),
                Password::INVALID_USER => __('auth.messages.recovery_identity_not_found'),
                default => __('auth.messages.mail_send_failed'),
            };

            throw ValidationException::withMessages([
                'email' => $message,
            ]);
        }

        $this->audit->record(
            $actor,
            $target,
            'user.password_reset_requested',
            __('admin.audit.summaries.password_reset_requested'),
        );

        $this->notifyTargetUser(
            $actor,
            $target,
            'info',
            'notifications.account.password_reset_requested_title',
            'notifications.account.password_reset_requested_message',
            ['status' => 'password_reset_requested'],
        );

        return true;
    }

    public function changePassword(User $actor, User $target, string $password): bool
    {
        $this->assertCanUpdate($actor, $target);

        $email = strtolower(trim((string) $target->email));

        DB::transaction(function () use ($actor, $target, $password): void {
            $previousPasswordChangedAt = $target->password_changed_at;

            $target->forceFill([
                'password' => $password,
                'password_changed_at' => now(),
                'remember_token' => Str::random(60),
            ])->save();

            $this->devices->revokeAllSessionsForUser($target);
            app(AuthCodeService::class)->voidRecovery($target);

            $this->audit->record(
                $actor,
                $target,
                'user.password_changed',
                __('admin.audit.summaries.password_changed'),
                before: ['password_changed_at' => $previousPasswordChangedAt],
                after: ['password_changed_at' => $target->password_changed_at],
                context: ['sessions_revoked' => true],
            );

            $this->notifyTargetUser(
                $actor,
                $target,
                'warning',
                'notifications.account.password_changed_title',
                'notifications.account.password_changed_message',
                ['status' => 'password_changed'],
            );
        });

        if ($email !== '') {
            $this->sendPasswordChangedMail($actor, $target);
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string> the identity fields that changed
     */
    public function updateAccountDetails(User $actor, User $target, array $data): array
    {
        $this->assertCanUpdate($actor, $target);

        if (array_key_exists('email', $data) && ! $actor->isSuperAdmin()) {
            if ($this->normalizedIdentity('email', $data['email']) !== $this->normalizedIdentity('email', $target->email)) {
                throw new AuthorizationException;
            }

            unset($data['email']);
        }

        return DB::transaction(function () use ($actor, $target, $data): array {
            $before = $this->identityOf($target);
            $previousVerifiedAt = $target->email_verified_at;

            if (array_key_exists('email', $data)
                && $this->normalizedIdentity('email', $data['email']) !== $this->normalizedIdentity('email', $target->email)) {
                app(AuthCodeService::class)->voidRecovery($target);
            }

            $target->fill(Arr::except($data, ['password']));

            $after = $this->identityOf($target);
            $changed = array_values(array_filter(
                array_keys($before),
                fn (string $field): bool => $this->normalizedIdentity($field, $before[$field]) !== $this->normalizedIdentity($field, $after[$field]),
            ));
            $emailChanged = in_array('email', $changed, true);
            $isTakeoverRisk = $emailChanged && ! $actor->is($target);

            if ($isTakeoverRisk) {
                $target->forceFill(['email_verified_at' => null]);
            }

            $target->save();

            if ($changed === []) {
                return [];
            }

            $auditBefore = Arr::only($before, $changed);
            $auditAfter = Arr::only($after, $changed);

            if ($isTakeoverRisk) {
                $auditBefore['email_verified_at'] = $previousVerifiedAt;
                $auditAfter['email_verified_at'] = null;
                $this->devices->revokeAllSessionsForUser($target);
            }

            if ($emailChanged) {
                $previousEmail = (string) $before['email'];
                $newEmail = (string) $after['email'];

                DB::afterCommit(fn () => app(EmailRebindAlertService::class)->alertPreviousAddress($target, $previousEmail, $newEmail));

                if ($previousVerifiedAt !== null) {
                    DB::afterCommit(fn () => rescue(fn () => app(InviteService::class)->withdrawAddress($previousEmail)));
                }
            }

            $this->audit->record(
                $actor,
                $target,
                'user.identity_changed',
                __('admin.audit.summaries.identity_changed'),
                before: $auditBefore,
                after: $auditAfter,
                context: $isTakeoverRisk ? ['sessions_revoked' => true] : [],
            );

            return $changed;
        });
    }

    public function softDeleteByAdmin(User $actor, User $target): bool
    {
        if (! $actor->can('delete', $target)) {
            throw new AuthorizationException;
        }

        if ($target->trashed()) {
            return false;
        }

        $this->assertOwnsNoOrganization($target);
        app(CheckoutService::class)->expireOrdersFor((int) $target->getKey());

        return DB::transaction(function () use ($actor, $target): bool {
            $this->devices->revokeAllSessionsForUser($target);
            app(TelegramLinkService::class)->revokeByUser($target);

            if (! $target->delete()) {
                return false;
            }

            $this->stopRenewals((int) $target->getKey());

            $rankingEntries = FreeGameRanking::query()
                ->where('user_id', $target->getKey())
                ->get(['game_slug', 'identity_key']);

            DB::afterCommit(function () use ($rankingEntries): void {
                $leaderboards = app(FreeGameLeaderboardService::class);

                foreach ($rankingEntries as $entry) {
                    $leaderboards->forgetLeaderboardEntry((string) $entry->game_slug, (string) $entry->identity_key);
                }
            });

            $this->audit->record(
                $actor,
                $target,
                'user.deleted',
                __('admin.audit.summaries.user_deleted'),
                before: ['deleted_at' => null],
                after: ['deleted_at' => $target->deleted_at],
                context: ['sessions_revoked' => true, 'telegram_revoked' => true],
            );

            return true;
        });
    }

    private function assertOwnsNoOrganization(User $target): void
    {
        if (app(AccountDeletionService::class)->ownsOrganization((int) $target->getKey())) {
            throw ValidationException::withMessages([
                'account' => __('admin.users.delete_organization_owner_refused'),
            ]);
        }
    }

    public function restoreByAdmin(User $actor, User $target): bool
    {
        if (! $actor->can('restore', $target)) {
            throw new AuthorizationException;
        }

        if (! $target->trashed()) {
            return false;
        }

        if ($target->self_erased_at !== null) {
            // O-134: support is the third restore door, for a holder who cannot reach their
            // mailbox. Outside the window, and after the erasure, the refusal stands: there is
            // no identity left to restore and the address may already belong to someone else.
            if (! $this->restores->restorable($target)) {
                throw ValidationException::withMessages([
                    'restore' => $target->identity_erased_at !== null
                        ? __('admin.users.restore_erased_refused')
                        : __('admin.users.restore_self_erased_refused'),
                ]);
            }

            $deletedAt = $target->deleted_at;

            if (! $this->restores->restore($target, AccountRestoreService::VIA_SUPPORT) instanceof User) {
                return false;
            }

            $this->audit->record(
                $actor,
                $target,
                'user.restored',
                __('admin.audit.summaries.user_restored'),
                before: ['deleted_at' => $deletedAt],
                after: ['deleted_at' => null],
                context: ['restored_via' => AccountRestoreService::VIA_SUPPORT],
            );

            return true;
        }

        return DB::transaction(function () use ($actor, $target): bool {
            $deletedAt = $target->deleted_at;

            if (! $target->restore()) {
                return false;
            }

            $this->audit->record(
                $actor,
                $target,
                'user.restored',
                __('admin.audit.summaries.user_restored'),
                before: ['deleted_at' => $deletedAt],
                after: ['deleted_at' => null],
                context: [
                    'access_granting_subscription_ids' => $target->subscriptions()
                        ->whereIn('status', SubscriptionStatus::accessGrantingValues())
                        ->pluck('id')
                        ->map(fn (mixed $id): int => (int) $id)
                        ->all(),
                ],
            );

            return true;
        });
    }

    public function syncPrimaryRole(User $actor, User $target, int|string|null $roleId): bool
    {
        if (! $this->canManageRoles($actor)) {
            throw new AuthorizationException;
        }

        $role = $this->roleQueryFor($actor)->find((int) $roleId);

        if (! $role instanceof Role) {
            throw ValidationException::withMessages([
                'role_id' => __('validation.required', ['attribute' => __('admin.navigation.role')]),
            ]);
        }

        $before = $this->roleNamesFor($target);
        $after = collect([$role->name])->filter()->values()->all();

        if ($before === $after) {
            return false;
        }

        return DB::transaction(function () use ($actor, $target, $before, $after): bool {
            $target->syncRoles($after);
            $this->devices->revokeAllSessionsForUser($target);

            $this->audit->record(
                $actor,
                $target,
                'user.roles_changed',
                __('admin.audit.summaries.roles_changed'),
                before: ['roles' => $before],
                after: ['roles' => $after],
            );

            $this->notifyAndEmailTargetUser(
                $actor,
                $target,
                'info',
                'notifications.account.role_changed_title',
                'notifications.account.role_changed_message',
                [
                    'role' => Str::headline((string) ($after[0] ?? config('admin.roles.user', 'user'))),
                    'status' => 'role_changed',
                ],
            );

            return true;
        });
    }

    public function unlinkGoogleAccount(User $actor, User $target, int $socialAccountId, string $evidenceType): void
    {
        if (! $actor->isSuperAdmin()) {
            throw new AuthorizationException;
        }

        if (! in_array($evidenceType, self::GOOGLE_UNLINK_EVIDENCE, true)) {
            throw ValidationException::withMessages([
                'evidence_type' => __('admin.users.google_unlink.evidence_required'),
            ]);
        }

        DB::transaction(function () use ($actor, $target, $socialAccountId, $evidenceType): void {
            // Lock order matches Google sign-in (users, then social_accounts).
            User::query()->whereKey($target->getKey())->lockForUpdate()->first(['id']);

            $account = SocialAccount::query()
                ->whereKey($socialAccountId)
                ->where('user_id', $target->getKey())
                ->where('provider', 'google')
                ->lockForUpdate()
                ->first();

            if (! $account instanceof SocialAccount) {
                throw ValidationException::withMessages([
                    'social_account_id' => __('admin.users.google_unlink.not_found'),
                ]);
            }

            $before = $target->socialAccounts()->where('provider', 'google')->count();

            $account->delete();
            $this->devices->revokeAllSessionsForUser($target);

            $this->audit->record(
                $actor,
                $target,
                'user.google_unlinked',
                __('admin.audit.summaries.google_unlinked'),
                before: ['google_links' => $before],
                after: ['google_links' => $before - 1],
                context: [
                    'social_account_id' => $socialAccountId,
                    'provider_id_hash' => hash('sha256', (string) $account->provider_id),
                    'evidence_type' => $evidenceType,
                    'sessions_revoked' => true,
                ],
            );
        });
    }

    public function roleNamesFor(User $user): array
    {
        $roles = $user->relationLoaded('roles')
            ? $user->roles
            : $user->roles()->get();

        return $roles
            ->pluck('name')
            ->map(fn (mixed $name): string => (string) $name)
            ->sort()
            ->values()
            ->all();
    }

    private function roleQueryFor(?User $actor)
    {
        return Role::query()->when(
            ! ($actor && $actor->isSuperAdmin()),
            fn ($query) => $query->where('name', '!=', config('admin.roles.superadmin')),
        );
    }

    /**
     * Record an administrator's decision about one account's e-mail categories.
     *
     * Turning a category off is always allowed — it honours a request that
     * arrived by phone or support. Turning a category back on is the
     * administrator asserting a consent the account holder gave somewhere else,
     * so the row keeps who recorded it and what they acted on; without that the
     * subscription is indistinguishable from one nobody ever agreed to.
     *
     * @param  array<string, bool>  $states  category value => subscribed
     * @return array<string, bool> the states after the write
     */
    public function setEmailPreferences(User $actor, User $target, array $states, ?string $evidence = null): array
    {
        $this->assertCanUpdate($actor, $target);

        $resolver = app(EmailAudienceResolver::class);
        $before = $resolver->states($target);
        $note = trim((string) $evidence);
        $changed = [];

        foreach (EmailNotificationCategory::broadcastable() as $category) {
            $key = $category->value;

            if (! array_key_exists($key, $states)) {
                continue;
            }

            $wanted = (bool) $states[$key];

            // Absent reads as subscribed here too: every bulk category is opt-out, and
            // `states()` is the one writer of that default. `false` made this the only
            // reader that disagreed with `allows()` about an unrecorded category.
            if ($wanted === ($before[$key] ?? true)) {
                continue;
            }

            if ($wanted && $note === '') {
                throw ValidationException::withMessages([
                    'evidence' => __('admin.users.email_preferences.evidence_required'),
                ]);
            }

            // An administrator may always stop mail. Restarting it over the
            // account holder's own refusal is the one direction no evidence
            // note can justify, so it is refused outright rather than logged.
            if ($wanted && $resolver->isSelfUnsubscribed($target, $category)) {
                throw ValidationException::withMessages([
                    'evidence' => __('admin.users.email_preferences.self_unsubscribed', [
                        'category' => $category->label(),
                    ]),
                ]);
            }

            $changed[$key] = $wanted;
        }

        if ($changed === []) {
            return $before;
        }

        return DB::transaction(function () use ($actor, $target, $resolver, $before, $changed, $note): array {
            foreach ($changed as $key => $wanted) {
                $category = EmailNotificationCategory::normalize($key);

                $wanted
                    ? $resolver->subscribe($target, $category, UserEmailPreference::SOURCE_ADMIN, $note ?: null, $actor)
                    : $resolver->unsubscribe($target, $category, UserEmailPreference::SOURCE_ADMIN, $note ?: null, $actor);
            }

            $after = $resolver->states($target);

            $this->audit->record(
                $actor,
                $target,
                'user.email_preferences_updated',
                __('admin.audit.summaries.email_preferences_updated'),
                before: $before,
                after: $after,
            );

            $this->notifyAndEmailTargetUser(
                $actor,
                $target,
                'info',
                'notifications.account.email_preferences_title',
                'notifications.account.email_preferences_message',
                ['status' => 'email_preferences_updated'],
            );

            return $after;
        });
    }

    /**
     * @return array{name: ?string, username: ?string, email: ?string}
     */
    private function identityOf(User $user): array
    {
        return [
            'name' => $user->getAttribute('name'),
            'username' => $user->getAttribute('username'),
            'email' => $user->getAttribute('email'),
        ];
    }

    private function normalizedIdentity(string $field, ?string $value): string
    {
        $value = trim((string) $value);

        return $field === 'email' ? strtolower($value) : $value;
    }

    private function assertCanUpdate(User $actor, User $target): void
    {
        if (! $actor->can('update', $target)) {
            throw new AuthorizationException;
        }
    }

    private function notifyTargetUser(
        User $actor,
        User $target,
        string $type,
        string $titleKey,
        string $messageKey,
        array $params = [],
    ): void {
        if ((int) $actor->getKey() === (int) $target->getKey()) {
            return;
        }

        $locale = $target->preferredLocale();
        $now = now();

        // Resolved here rather than at each call site because this is where the
        // recipient's locale is known, and because params is re-rendered on
        // read (NotificationService::localizedKeyedNotification) and therefore
        // outranks the message column written below: the two must agree.
        //
        // Never the admin's email. The recipient already sees the admin's name
        // and avatar on the sender chip beside this text, so naming them adds
        // nothing they cannot already see, while an email address would hand
        // out a staff identity that is persisted here indefinitely.
        $params['actor'] = $actor->name ?: __('notifications.senders.admin', [], $locale);

        $notification = Notification::query()->create([
            'sender_type' => User::class,
            'sender_id' => $actor->getKey(),
            'type' => $type,
            'title' => __($titleKey, $params, $locale),
            'message' => __($messageKey, $params, $locale),
            'message_key' => $messageKey,
            'params' => $params,
            'created_at' => $now,
        ]);

        NotificationRecipient::query()->create([
            'notification_id' => $notification->getKey(),
            'user_id' => $target->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function notifyAndEmailTargetUser(
        User $actor,
        User $target,
        string $type,
        string $titleKey,
        string $messageKey,
        array $params = [],
    ): void {
        $this->notifyTargetUser($actor, $target, $type, $titleKey, $messageKey, $params);

        if ((int) $actor->getKey() === (int) $target->getKey() || trim((string) $target->email) === '') {
            return;
        }

        $locale = $target->preferredLocale();
        $params['actor'] = $actor->name ?: __('notifications.senders.admin', [], $locale);

        DB::afterCommit(function () use ($actor, $target, $titleKey, $messageKey, $params): void {
            try {
                Mail::to((string) $target->email, (string) ($target->name ?: $target->username))
                    ->locale($target->preferredLocale())
                    ->queue(new AdminAccountStateChangedMail($target, $titleKey, $messageKey, $params));
            } catch (Throwable $e) {
                Log::warning('admin account state mail queue failed', [
                    'actor_user_id' => $actor->getKey(),
                    'target_user_id' => $target->getKey(),
                    'message_key' => $messageKey,
                    'exception' => $e::class,
                ]);
            }
        });
    }

    private function sendPasswordChangedMail(User $actor, User $target): void
    {
        try {
            Mail::to((string) $target->email, (string) ($target->name ?: $target->username))
                ->locale($target->preferredLocale())
                ->send(new AdminPasswordChangedMail($target, $actor));
        } catch (Throwable $e) {
            Log::warning('admin password changed mail send failed', [
                'actor_user_id' => $actor->getKey(),
                'target_user_id' => $target->getKey(),
                ...SafeExternalFailure::context($e),
            ]);
        }
    }
}
