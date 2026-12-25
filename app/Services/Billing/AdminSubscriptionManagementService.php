<?php

namespace App\Services\Billing;

use App\Enums\SubscriptionStatus;
use App\Jobs\SendPaymentReceiptEmailJob;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Admin\AdminAuditLogService;
use App\Support\Localization;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdminSubscriptionManagementService
{
    public function __construct(
        private readonly AdminAuditLogService $audit,
        private readonly SubscriptionLifecycleMailService $mail,
    ) {}

    public function planOptions(): array
    {
        return Plan::query()
            // The free plan is the one lifetime grant; only FreeSubscriptionService mints it.
            ->where('code', '!=', FreeSubscriptionService::PLAN_CODE)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    public function normalize(array $data): array
    {
        $plan = filled($data['plan_id'] ?? null)
            ? Plan::query()->find((int) $data['plan_id'])
            : null;

        if (! $plan instanceof Plan) {
            throw ValidationException::withMessages([
                'plan_id' => __('validation.required', ['attribute' => __('admin.navigation.plan')]),
            ]);
        }

        $startsAt = $this->parseDate($data['starts_at'] ?? null) ?? $this->defaultStartAt();
        $endsAt = $this->parseDate($data['ends_at'] ?? null) ?? $this->defaultEndsAt($plan, $startsAt);
        $status = filled($data['status'] ?? null)
            ? $this->normalizeStatus($data['status'])
            : SubscriptionStatus::Active->value;
        $cancelAtPeriodEnd = $this->normalizeBoolean($data['cancel_at_period_end'] ?? false);
        $cancelRequestedAt = $this->parseDate($data['cancel_requested_at'] ?? null);
        $cancellationReason = $this->normalizeCancellationReason(
            $data['cancellation_reason'] ?? null,
            'cancellation_reason',
            __('admin.subscriptions.cancellation_reason'),
        );
        $cancelledAt = $status === SubscriptionStatus::Cancelled->value
            ? ($this->parseDate($data['cancelled_at'] ?? null) ?? CarbonImmutable::now()->seconds(0))
            : null;

        if (! in_array($status, SubscriptionStatus::accessGrantingValues(), true)) {
            $cancelAtPeriodEnd = false;
            $cancelRequestedAt = null;
        } elseif ($cancelAtPeriodEnd) {
            $cancelRequestedAt ??= CarbonImmutable::now()->seconds(0);
        } else {
            $cancelRequestedAt = null;
        }

        if ($endsAt->lessThanOrEqualTo($startsAt)) {
            throw ValidationException::withMessages([
                'ends_at' => __('validation.after', ['attribute' => __('admin.fields.ends_at'), 'date' => __('admin.fields.starts_at')]),
            ]);
        }

        $paymentAmountMinor = $this->normalizePaymentAmount(
            $data['payment_amount'] ?? $data['payment_amount_minor'] ?? null
        );

        if ($paymentAmountMinor > (int) $plan->price_minor) {
            throw ValidationException::withMessages([
                'payment_amount' => __('validation.max.numeric', [
                    'attribute' => __('billing.amount'),
                    'max' => Money::major((int) $plan->price_minor),
                ]),
            ]);
        }

        return [
            'plan_id' => (int) $plan->getKey(),
            'status' => $status,
            'source' => $this->normalizeSource($data['source'] ?? null),
            'payment_amount_minor' => $paymentAmountMinor,
            'granted_by_admin_id' => $this->currentActor()?->getKey(),
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'current_period_starts_at' => $startsAt,
            'current_period_ends_at' => $endsAt,
            'cancelled_at' => $cancelledAt,
            'cancel_at_period_end' => $cancelAtPeriodEnd,
            'cancel_requested_at' => $status === SubscriptionStatus::Cancelled->value
                ? ($cancelRequestedAt ?? $cancelledAt)
                : $cancelRequestedAt,
            'cancellation_reason' => $cancellationReason,
        ];
    }

    public function createForUser(User $user, array $data): Subscription
    {
        $actor = $this->currentActor();
        Gate::authorize('createForUser', [Subscription::class, $user]);
        $payload = $this->normalize($data);
        $payload['source'] = 'admin';
        $paymentAmountMinor = (int) ($payload['payment_amount_minor'] ?? 0);
        unset($payload['payment_amount_minor']);
        $plan = Plan::query()->findOrFail((int) $payload['plan_id']);

        return DB::transaction(function () use ($actor, $user, $payload, $plan, $paymentAmountMinor): Subscription {
            $lockedUser = $this->lockUser((int) $user->getKey());
            $payload = $this->stackAfterActiveSubscription($lockedUser, $payload);
            $subscription = $lockedUser->subscriptions()->create($payload);

            if (! $subscription instanceof Subscription) {
                throw new \RuntimeException('Failed to create subscription record.');
            }

            $payment = $this->createRevenueEntry($lockedUser, $plan, $subscription, $payload, $paymentAmountMinor);
            $customerFacingPayment = $this->customerFacingPayment($payment);

            $this->audit->record(
                $actor,
                $lockedUser,
                'subscription.granted',
                __('admin.audit.summaries.subscription_granted'),
                after: [
                    'plan_id' => $payload['plan_id'] ?? null,
                    'status' => $payload['status'] ?? null,
                    'source' => $payload['source'] ?? null,
                    'ends_at' => $payload['ends_at'] ?? null,
                    'payment_id' => $payment?->displayReference(),
                    'payment_amount_minor' => $payment?->amount_minor,
                ],
            );

            $this->notifyTargetUser($actor, $lockedUser, $subscription, $customerFacingPayment);
            DB::afterCommit(fn () => $this->mail->queueGranted($lockedUser, $subscription, $actor, $customerFacingPayment));

            // The document this job mails is an activation confirmation when nothing was paid, so a
            // grant that moved no money has one too. `customerFacingPayment()` answers a money
            // question and stays what the notification and the mail copy key on.
            if ($payment instanceof Payment) {
                SendPaymentReceiptEmailJob::dispatch((int) $payment->getKey())->afterCommit();
            }

            return $subscription->fresh(['plan', 'user']) ?? $subscription;
        });
    }

    private function stackAfterActiveSubscription(User $user, array $payload): array
    {
        if (! in_array(($payload['status'] ?? null), SubscriptionStatus::accessGrantingValues(), true)) {
            return $payload;
        }

        $this->assertNoRenewingProviderSubscription($user);

        $now = CarbonImmutable::now();
        $activeQuery = Subscription::query();
        $activeQuery->getQuery()->lockForUpdate();
        $activeQuery
            ->where('user_id', $user->getKey())
            // A seat row belongs to its licence, so an admin grant never stacks on it.
            ->whereNull('organization_subscription_id')
            ->where(fn ($live) => $live->heldOrQueuedAt($now)
                ->orWhere(fn ($grace) => $grace->whereIn('status', SubscriptionStatus::accessGrantingValues())->inRenewalRetryGrace($now)))
            ->whereHas('plan', fn ($plan) => $plan->where('code', '!=', FreeSubscriptionService::PLAN_CODE))
            ->orderByRaw('COALESCE(current_period_ends_at, ends_at) DESC');
        $active = $activeQuery->first();

        if (! $active) {
            if (CarbonImmutable::instance($payload['current_period_starts_at'])->lessThanOrEqualTo($now)) {
                app(FreeSubscriptionService::class)->standDownGrant($user);
            }

            return $payload;
        }

        $activeEndsAt = $active->effectivePeriodEndsAt();

        if (! $activeEndsAt) {
            return $payload;
        }

        if ($activeEndsAt->lessThan($now)) {
            app(PaymentEventRecorder::class)->record(
                PaymentEvent::RENEWAL_PERIOD_REANCHORED,
                PaymentEvent::SEVERITY_WARNING,
                subscription: $active,
                context: ['from_end' => $activeEndsAt->toDateTimeString(), 'to' => $now->toDateTimeString(), 'reason' => 'grant_over_retry_grace'],
            );
            $active->forceFill(['current_period_ends_at' => $now, 'ends_at' => $now, 'auto_renew_failures' => 0])->save();
            $activeEndsAt = $now;
        }

        $periodStartsAt = CarbonImmutable::instance($payload['current_period_starts_at']);
        $periodEndsAt = CarbonImmutable::instance($payload['current_period_ends_at']);
        $durationInSeconds = max(1, (int) $periodStartsAt->diffInSeconds($periodEndsAt, true));
        $stackedStartsAt = CarbonImmutable::instance($activeEndsAt);
        $stackedEndsAt = $stackedStartsAt->addSeconds($durationInSeconds);

        return array_merge($payload, [
            'starts_at' => $stackedStartsAt,
            'ends_at' => $stackedEndsAt,
            'current_period_starts_at' => $stackedStartsAt,
            'current_period_ends_at' => $stackedEndsAt,
        ]);
    }

    private function assertNoRenewingProviderSubscription(User $user): void
    {
        $renewing = Subscription::query()
            ->renewingWithProvider()
            ->where('user_id', $user->getKey())
            ->whereIn('status', SubscriptionStatus::accessGrantingValues())
            ->exists();

        if ($renewing) {
            throw ValidationException::withMessages([
                'plan_id' => __('admin.subscriptions.errors.provider_renewing'),
            ]);
        }
    }

    /**
     * G6: an organization seat is owned by its licence. Editing or cancelling it here
     * would desynchronize the seat from the licence that pays for it.
     */
    private function assertNotOrganizationSeat(Subscription $subscription): void
    {
        if ($subscription->organization_subscription_id === null) {
            return;
        }

        throw ValidationException::withMessages([
            'status' => __('organization.errors.seat_managed_by_licence'),
        ]);
    }

    /**
     * The merchant of record owns `status`, `cancel_at_period_end`, the period dates and
     * the variant behind `plan_id` for a provider-managed subscription, and
     * {@see \App\Services\Billing\Webhooks\LemonSqueezyWebhookService::applyProviderStatus()}
     * is the single writer that keeps `auto_renew` and `cancel_at_period_end` agreeing.
     * Editing the row here would revoke access while the card keeps being charged and
     * would reopen the ARCH-31 double-charge guard in
     * {@see \App\Services\Billing\CheckoutService::assertNoProviderManagedSubscription()},
     * which only refuses a second checkout while the row still reads access-granting.
     */
    private function assertNotProviderManaged(Subscription $subscription): void
    {
        if (! $subscription->isProviderManaged()) {
            return;
        }

        throw ValidationException::withMessages([
            'status' => __('admin.subscriptions.errors.provider_managed'),
        ]);
    }

    public function update(Subscription $subscription, array $data): Subscription
    {
        $actor = $this->currentActor();
        Gate::authorize('update', $subscription);
        $this->assertNotOrganizationSeat($subscription);
        $this->assertNotProviderManaged($subscription);
        $payload = $this->normalize($data);
        unset($payload['granted_by_admin_id'], $payload['source'], $payload['payment_amount_minor']);

        return DB::transaction(function () use ($actor, $subscription, $payload): Subscription {
            $lockedUser = $this->lockUser((int) $subscription->user_id);
            $lockedSubscription = $this->lockSubscription(
                (int) $subscription->getKey(),
                (int) $lockedUser->getKey(),
            );

            // Every terminal status revokes access, so testing only `cancelled` let
            // `expired` and `refunded` retire a live subscription through the form,
            // without the reason, notification and revocation audit the action records.
            $target = SubscriptionStatus::normalize($payload['status'] ?? null);

            if ($lockedSubscription->grantsAccess() && ! $target->grantsAccess()) {
                throw ValidationException::withMessages([
                    'status' => __('admin.subscriptions.errors.revoke_via_action'),
                ]);
            }

            // The lifetime allowance is keyed on this row's anchors, so a form save must
            // never move them: a rewritten anchor opens a second bucket at zero used.
            if ($lockedSubscription->source === FreeSubscriptionService::SOURCE) {
                $payload['starts_at'] = $lockedSubscription->starts_at;
                $payload['current_period_starts_at'] = $lockedSubscription->current_period_starts_at;
            }

            $before = [
                'plan_id' => $lockedSubscription->plan_id,
                'status' => $lockedSubscription->statusValue(),
                'source' => $lockedSubscription->source,
                'ends_at' => $lockedSubscription->current_period_ends_at ?? $lockedSubscription->ends_at,
                'granted_by_admin_id' => $lockedSubscription->granted_by_admin_id,
                'cancel_at_period_end' => $lockedSubscription->cancel_at_period_end,
                'cancel_requested_at' => $lockedSubscription->cancel_requested_at,
                'cancellation_reason' => $lockedSubscription->cancellation_reason,
                'renewal_amount_minor' => $lockedSubscription->renewal_amount_minor,
                'auto_renew' => $lockedSubscription->auto_renew,
            ];

            // The frozen renewal amount belongs to the plan it was fixed for, so an administrator
            // moving the row to another plan must not leave a saved card charging the old plan's
            // price. Clearing it rather than re-fixing it: the panel is not a purchase and nobody
            // agreed to a new amount here, and `chargeRenewal()` refuses an absent amount instead
            // of charging one the buyer never saw.
            // Auto-renew falls with it. Leaving the flag standing over a cleared amount is the
            // state the buyer reads as "Auto-renew on" while every nightly charge refuses; the
            // invariant is that the flag implies an amount and a card, and one writer keeps it.
            if (array_key_exists('plan_id', $payload)
                && (int) $payload['plan_id'] !== (int) $before['plan_id']
                && $lockedSubscription->renewal_amount_minor !== null) {
                $payload['renewal_amount_minor'] = null;
                $payload['auto_renew'] = false;
            }

            $previousEndsAt = $lockedSubscription->effectivePeriodEndsAt();
            $lockedSubscription->fill($payload);
            $lockedSubscription->save();
            $queueMoved = SubscriptionQueue::reflow($lockedSubscription, $previousEndsAt, $lockedSubscription->effectivePeriodEndsAt());

            // O-118: the panel is not a purchase, so the amount is cleared rather than re-quoted —
            // and the buyer is told, because otherwise they read "auto-renew on" until the plan lapses
            // and cannot switch it back on without a payment they were never asked for.
            if (($payload['auto_renew'] ?? null) === false && (bool) $before['auto_renew']) {
                $this->notifyAutoRenewStopped($actor, $lockedUser, $lockedSubscription);
            }

            $this->audit->record(
                $actor,
                $lockedUser,
                'subscription.updated',
                __('admin.audit.summaries.subscription_updated'),
                before: $before,
                after: [
                    'plan_id' => $payload['plan_id'] ?? null,
                    'status' => $payload['status'] ?? null,
                    'source' => $lockedSubscription->source,
                    'ends_at' => $payload['ends_at'] ?? null,
                    'cancel_at_period_end' => $payload['cancel_at_period_end'] ?? false,
                    'cancel_requested_at' => $payload['cancel_requested_at'] ?? null,
                    'cancellation_reason' => $payload['cancellation_reason'] ?? null,
                    'renewal_amount_minor' => $lockedSubscription->renewal_amount_minor,
                    'auto_renew' => $lockedSubscription->auto_renew,
                ],
                context: $queueMoved === [] ? [] : ['queue_moved' => $queueMoved],
            );

            return $lockedSubscription->fresh(['plan', 'user']) ?? $lockedSubscription;
        });
    }

    public function isAdminGrant(Subscription $subscription): bool
    {
        if ($subscription->granted_by_admin_id !== null) {
            return true;
        }

        return Payment::query()
            ->where('note', $this->adminGrantPaymentNote($subscription))
            ->whereHas('provider', fn ($query) => $query->where('code', 'admin_grant'))
            ->exists();
    }

    public function revokeAdminGrant(Subscription $subscription, string $reason): Subscription
    {
        return $this->cancelImmediately($subscription, $reason);
    }

    public function cancelImmediately(Subscription $subscription, string $reason): Subscription
    {
        $actor = $this->currentActor();
        Gate::authorize('cancel', $subscription);
        $this->assertNotOrganizationSeat($subscription);
        $reason = $this->requireCancellationReason($reason);

        return DB::transaction(function () use ($actor, $subscription, $reason): Subscription {
            $lockedUser = $this->lockUser((int) $subscription->user_id);
            $lockedSubscription = $this->lockSubscription(
                (int) $subscription->getKey(),
                (int) $lockedUser->getKey(),
            );

            Gate::authorize('cancel', $lockedSubscription);

            if ($lockedSubscription->hasStatus(SubscriptionStatus::Cancelled)) {
                return $lockedSubscription->fresh(['plan', 'user']) ?? $lockedSubscription;
            }

            if (! $lockedSubscription->grantsAccess() || ! $this->isAdminGrant($lockedSubscription)) {
                throw ValidationException::withMessages([
                    'reason' => __('admin.subscriptions.errors.admin_grant_only'),
                ]);
            }

            $this->assertRevocable($lockedUser, $lockedSubscription);

            if ($this->hasLaterProviderPayment($lockedSubscription)) {
                throw ValidationException::withMessages([
                    'reason' => __('admin.subscriptions.errors.provider_payment_attached'),
                ]);
            }

            $payment = $this->adminGrantPayment($lockedSubscription);
            $cancelledAt = CarbonImmutable::now()->seconds(0);
            $before = [
                'subscription_id' => $lockedSubscription->getKey(),
                'status' => $lockedSubscription->statusValue(),
                'cancelled_at' => $lockedSubscription->cancelled_at,
                'ends_at' => $lockedSubscription->current_period_ends_at ?? $lockedSubscription->ends_at,
                'cancel_at_period_end' => $lockedSubscription->cancel_at_period_end,
                'cancel_requested_at' => $lockedSubscription->cancel_requested_at,
                'cancellation_reason' => $lockedSubscription->cancellation_reason,
            ];

            $lockedSubscription->forceFill([
                'status' => SubscriptionStatus::Cancelled->value,
                'cancelled_at' => $cancelledAt,
                'cancel_at_period_end' => false,
                'cancel_requested_at' => $cancelledAt,
                'cancellation_reason' => $reason,
            ])->save();

            $queueMoved = SubscriptionQueue::rowEnded(
                $lockedSubscription,
                $lockedSubscription->current_period_starts_at,
                $lockedSubscription->effectivePeriodEndsAt(),
            );

            $this->audit->record(
                $actor,
                $lockedUser,
                'subscription.revoked',
                __('admin.audit.summaries.subscription_revoked'),
                before: $before,
                after: [
                    'subscription_id' => $lockedSubscription->getKey(),
                    'status' => SubscriptionStatus::Cancelled->value,
                    'cancelled_at' => $cancelledAt,
                    'ends_at' => $lockedSubscription->current_period_ends_at ?? $lockedSubscription->ends_at,
                    'cancel_at_period_end' => false,
                    'cancel_requested_at' => $cancelledAt,
                    'cancellation_reason' => $reason,
                ],
                context: [
                    'reason' => $reason,
                    'payment_id' => $payment?->displayReference(),
                    'mode' => 'immediate',
                    'queue_moved' => $queueMoved,
                ],
            );

            $this->notifySubscriptionRevoked($actor, $lockedUser, $lockedSubscription);
            DB::afterCommit(fn () => $this->mail->queueRevoked($lockedUser, $lockedSubscription, $actor));

            return $lockedSubscription->fresh(['plan', 'user']) ?? $lockedSubscription;
        });
    }

    public function cancelAtPeriodEnd(Subscription $subscription, string $reason): Subscription
    {
        $actor = $this->currentActor();
        Gate::authorize('cancel', $subscription);
        $this->assertNotOrganizationSeat($subscription);
        $reason = $this->requireCancellationReason($reason);

        return DB::transaction(function () use ($actor, $subscription, $reason): Subscription {
            $lockedUser = $this->lockUser((int) $subscription->user_id);
            $lockedSubscription = $this->lockSubscription(
                (int) $subscription->getKey(),
                (int) $lockedUser->getKey(),
            );

            Gate::authorize('cancel', $lockedSubscription);

            if ($lockedSubscription->hasStatus(SubscriptionStatus::Cancelled) || $lockedSubscription->cancel_at_period_end) {
                return $lockedSubscription->fresh(['plan', 'user']) ?? $lockedSubscription;
            }

            if (! $lockedSubscription->grantsAccess() || ! $this->isAdminGrant($lockedSubscription)) {
                throw ValidationException::withMessages([
                    'reason' => __('admin.subscriptions.errors.admin_grant_only'),
                ]);
            }

            $this->assertRevocable($lockedUser, $lockedSubscription);

            if ($this->hasLaterProviderPayment($lockedSubscription)) {
                throw ValidationException::withMessages([
                    'reason' => __('admin.subscriptions.errors.provider_payment_attached'),
                ]);
            }

            $requestedAt = CarbonImmutable::now()->seconds(0);
            $before = [
                'subscription_id' => $lockedSubscription->getKey(),
                'status' => $lockedSubscription->statusValue(),
                'cancel_at_period_end' => $lockedSubscription->cancel_at_period_end,
                'cancel_requested_at' => $lockedSubscription->cancel_requested_at,
                'cancellation_reason' => $lockedSubscription->cancellation_reason,
                'ends_at' => $lockedSubscription->current_period_ends_at ?? $lockedSubscription->ends_at,
            ];

            $lockedSubscription->forceFill([
                'cancel_at_period_end' => true,
                'cancel_requested_at' => $requestedAt,
                'cancellation_reason' => $reason,
            ])->save();

            $this->audit->record(
                $actor,
                $lockedUser,
                'subscription.cancellation_scheduled',
                __('admin.audit.summaries.subscription_cancellation_scheduled'),
                before: $before,
                after: [
                    'subscription_id' => $lockedSubscription->getKey(),
                    'status' => $lockedSubscription->statusValue(),
                    'cancel_at_period_end' => true,
                    'cancel_requested_at' => $requestedAt,
                    'cancellation_reason' => $reason,
                    'ends_at' => $lockedSubscription->current_period_ends_at ?? $lockedSubscription->ends_at,
                ],
                context: [
                    'reason' => $reason,
                    'mode' => 'period_end',
                ],
            );

            return $lockedSubscription->fresh(['plan', 'user']) ?? $lockedSubscription;
        });
    }

    private function assertRevocable(User $user, Subscription $subscription): void
    {
        $now = CarbonImmutable::now();
        $latestQuery = Subscription::query();
        $latestQuery->getQuery()->lockForUpdate();
        $latest = $latestQuery
            ->where('user_id', $user->getKey())
            ->heldOrQueuedAt($now)
            ->orderByRaw('COALESCE(current_period_ends_at, ends_at) DESC')
            ->first();
        $granting = Subscription::query()
            ->where('user_id', $user->getKey())
            ->grantingAt($now)
            ->outranksFreeAt($now)
            ->orderByDesc('ends_at')
            ->orderByDesc('id')
            ->first();

        if ($latest?->is($subscription) || $granting?->is($subscription)) {
            return;
        }

        throw ValidationException::withMessages([
            'reason' => __('admin.subscriptions.errors.latest_grant_only'),
        ]);
    }

    public function defaultStartAt(): CarbonImmutable
    {
        return CarbonImmutable::now()->seconds(0);
    }

    private function lockUser(int $userId): User
    {
        $query = User::query()->whereKey($userId);
        $query->getQuery()->lockForUpdate();

        return $query->firstOrFail();
    }

    private function lockSubscription(int $subscriptionId, int $userId): Subscription
    {
        $query = Subscription::query()
            ->whereKey($subscriptionId)
            ->where('user_id', $userId);
        $query->getQuery()->lockForUpdate();

        return $query->firstOrFail();
    }

    public function defaultEndsAtForPlanId(int|string|null $planId, mixed $startsAt = null): CarbonImmutable
    {
        $plan = filled($planId)
            ? Plan::query()->find((int) $planId)
            : null;

        return $this->defaultEndsAt($plan, $startsAt);
    }

    public function defaultEndsAt(?Plan $plan, mixed $startsAt = null): CarbonImmutable
    {
        $start = $this->parseDate($startsAt) ?? $this->defaultStartAt();
        $durationDays = $this->durationDaysForPlan($plan);

        return $start->addDays($durationDays);
    }

    private function durationDaysForPlan(?Plan $plan): int
    {
        $code = strtolower(trim((string) $plan?->code));

        return match ($code) {
            'plus', 'gift' => 30,
            'premium' => 90,
            'vip' => 365,
            default => max(30, (int) (($plan?->duration_months ?: 1) * 30)),
        };
    }

    private function currentActor(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }

    private function parseDate(mixed $value): ?CarbonImmutable
    {
        if (! filled($value)) {
            return null;
        }

        return CarbonImmutable::parse($value)->seconds(0);
    }

    private function normalizeStatus(mixed $status): string
    {
        return SubscriptionStatus::normalize($status)->value;
    }

    private function normalizeSource(mixed $source): string
    {
        $normalized = strtolower(trim((string) $source));

        // 'free' is deliberately absent: it marks the one lifetime grant and
        // FreeSubscriptionService::grant() is its only writer. 'referral' is present only so
        // an admin edit of a referral-granted row preserves it: rewritten to 'admin', the row
        // stops being the tail ReferralRewardService extends, and the next milestone opens a
        // second subscription — a second usage bucket, so a free monthly quota with it.
        return in_array($normalized, ['admin', 'payment', 'gift', 'referral'], true)
            ? $normalized
            : 'admin';
    }

    private function normalizeBoolean(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    private function normalizePaymentAmount(mixed $amount): int
    {
        return Money::toMinor($amount);
    }

    private function normalizeCancellationReason(
        mixed $reason,
        string $field = 'cancellation_reason',
        ?string $attribute = null,
    ): ?string {
        $normalized = trim((string) $reason);

        if ($normalized === '') {
            return null;
        }

        if (mb_strlen($normalized) > 500) {
            throw ValidationException::withMessages([
                $field => __('validation.max.string', [
                    'attribute' => $attribute ?: __('admin.subscriptions.cancellation_reason'),
                    'max' => 500,
                ]),
            ]);
        }

        return $normalized;
    }

    private function requireCancellationReason(mixed $reason): string
    {
        $normalized = $this->normalizeCancellationReason(
            $reason,
            'reason',
            __('admin.subscriptions.revoke_reason'),
        );

        if ($normalized !== null) {
            return $normalized;
        }

        throw ValidationException::withMessages([
            'reason' => __('validation.required', ['attribute' => __('admin.subscriptions.revoke_reason')]),
        ]);
    }

    private function createRevenueEntry(
        User $user,
        Plan $plan,
        Subscription $subscription,
        array $payload,
        int $paymentAmountMinor,
    ): ?Payment {
        if (! $this->shouldCreateRevenueEntry($payload)) {
            return null;
        }

        $note = $this->adminGrantPaymentNote($subscription);
        $existing = Payment::query()
            ->where('note', $note)
            ->first();

        if ($existing instanceof Payment) {
            return $existing;
        }

        $provider = PaymentProvider::query()->firstOrCreate(
            ['code' => 'admin_grant'],
            [
                'name' => 'Admin Grant',
                'is_active' => false,
            ],
        );

        $payment = Payment::query()->create([
            'public_id' => $this->uniquePaymentPublicId(),
            'user_id' => $user->getKey(),
            'plan_id' => $plan->getKey(),
            'subscription_id' => $subscription->getKey(),
            'provider_id' => $provider->getKey(),
            'amount_minor' => max(0, $paymentAmountMinor),
            'currency' => $plan->currency ?: 'UZS',
            'status' => 'paid',
            'is_synthetic' => $paymentAmountMinor <= 0,
            'note' => $note,
        ]);

        if ($subscription->created_at !== null) {
            $payment->forceFill([
                'paid_at' => $subscription->created_at,
                'created_at' => $subscription->created_at,
                'updated_at' => $subscription->created_at,
            ])->saveQuietly();
        }

        return $payment;
    }

    private function shouldCreateRevenueEntry(array $payload): bool
    {
        return ($payload['status'] ?? null) === SubscriptionStatus::Active->value
            && in_array(($payload['source'] ?? null), ['admin', 'payment'], true);
    }

    private function customerFacingPayment(?Payment $payment): ?Payment
    {
        if (! $payment instanceof Payment) {
            return null;
        }

        if ($payment->isSynthetic() || (int) $payment->amount_minor <= 0) {
            return null;
        }

        return $payment;
    }

    private function notifyTargetUser(?User $actor, User $target, Subscription $subscription, ?Payment $payment = null): void
    {
        $locale = $target->preferredLocale();
        $planName = trim((string) ($subscription->plan?->name ?: $subscription->plan?->code ?: __('billing.unknown_plan', [], $locale)));
        $expiresAt = $subscription->current_period_ends_at ?? $subscription->ends_at;
        $now = now();
        $startsAt = $subscription->current_period_starts_at;
        $queued = $startsAt !== null && $startsAt->isFuture();
        $params = $this->subscriptionNotificationParams($actor, $locale, $planName, $expiresAt, $payment, $target) + [
            'subscription_id' => $subscription->getKey(),
            'payment_id' => $payment?->displayReference(),
            'start' => $startsAt?->format('d.m.Y'),
            'thanks' => __('notifications.common.thanks_service', [], $locale),
        ];
        $messageKey = $this->subscriptionGrantedMessageKey($payment, $queued);
        $message = __($messageKey, $params, $locale);

        $notification = Notification::query()->create([
            'sender_type' => $actor instanceof User ? User::class : Notification::SENDER_TYPE_SYSTEM,
            'sender_id' => $actor?->getKey(),
            'type' => 'success',
            'title' => __('notifications.billing.subscription_granted_title', ['plan' => $planName], $locale),
            'message' => $message,
            'message_key' => $messageKey,
            'params' => $params,
            'link' => Localization::appAbsoluteUrl(Localization::path('/payments', $locale)),
            'created_at' => $now,
        ]);

        NotificationRecipient::query()->create([
            'notification_id' => $notification->getKey(),
            'user_id' => $target->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * An administrator moved the subscription to another plan, which clears the amount its renewal
     * was fixed at, so the saved card cannot be charged again without a new agreement (O-118).
     */
    private function notifyAutoRenewStopped(?User $actor, User $target, Subscription $subscription): void
    {
        $locale = $target->preferredLocale();
        $planName = trim((string) ($subscription->plan?->name ?: $subscription->plan?->code ?: __('billing.unknown_plan', [], $locale)));
        $now = now();
        $params = $this->subscriptionNotificationParams($actor, $locale, $planName);

        $notification = Notification::query()->create([
            'sender_type' => $actor instanceof User ? User::class : Notification::SENDER_TYPE_SYSTEM,
            'sender_id' => $actor?->getKey(),
            'type' => 'warning',
            'title' => __('notifications.billing.subscription_auto_renew_stopped_title', [], $locale),
            'message' => __('notifications.billing.subscription_auto_renew_stopped_message', $params, $locale),
            'message_key' => 'notifications.billing.subscription_auto_renew_stopped_message',
            'params' => $params + ['subscription_id' => $subscription->getKey()],
            'link' => Localization::appAbsoluteUrl(Localization::path('/payments', $locale)),
            'created_at' => $now,
        ]);

        NotificationRecipient::query()->create([
            'notification_id' => $notification->getKey(),
            'user_id' => $target->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function notifySubscriptionRevoked(?User $actor, User $target, Subscription $subscription): void
    {
        $locale = $target->preferredLocale();
        $planName = trim((string) ($subscription->plan?->name ?: $subscription->plan?->code ?: __('billing.unknown_plan', [], $locale)));
        $now = now();
        $params = $this->subscriptionNotificationParams($actor, $locale, $planName);

        $notification = Notification::query()->create([
            'sender_type' => $actor instanceof User ? User::class : Notification::SENDER_TYPE_SYSTEM,
            'sender_id' => $actor?->getKey(),
            'type' => 'warning',
            'title' => __('notifications.billing.subscription_revoked_title', [], $locale),
            'message' => __('notifications.billing.subscription_revoked_message', $params, $locale),
            'message_key' => 'notifications.billing.subscription_revoked_message',
            'params' => $params + ['subscription_id' => $subscription->getKey()],
            'link' => Localization::appAbsoluteUrl(Localization::path('/pricing', $locale)),
            'created_at' => $now,
        ]);

        NotificationRecipient::query()->create([
            'notification_id' => $notification->getKey(),
            'user_id' => $target->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function uniquePaymentPublicId(): string
    {
        do {
            $publicId = (string) Str::ulid();
        } while (Payment::query()->where('public_id', $publicId)->exists());

        return $publicId;
    }

    private function adminGrantPaymentNote(Subscription $subscription): string
    {
        return 'admin-grant:subscription:'.$subscription->getKey();
    }

    private function adminGrantPayment(Subscription $subscription): ?Payment
    {
        return Payment::query()
            ->where('note', $this->adminGrantPaymentNote($subscription))
            ->whereHas('provider', fn ($query) => $query->where('code', 'admin_grant'))
            ->first();
    }

    private function hasLaterProviderPayment(Subscription $subscription): bool
    {
        if (! $subscription->created_at) {
            return true;
        }

        return Payment::query()
            ->where('user_id', $subscription->user_id)
            ->where('status', 'paid')
            ->where('created_at', '>=', $subscription->created_at)
            ->whereDoesntHave('provider', fn ($providerQuery) => $providerQuery->where('code', 'admin_grant'))
            ->exists();
    }

    /**
     * The label the :actor placeholder renders to, for every notification this
     * service writes.
     *
     * Never the admin's email: the recipient already sees the admin's name and
     * avatar on the sender chip, so the address adds nothing they cannot see
     * and would persist a staff identity in notifications.params.
     *
     * The label is resolved in the recipient's locale and stored in params, so
     * it is frozen at write time while the rest of the sentence re-renders on
     * read. That is accepted: it only applies to the actor-less system path,
     * where the alternative is a sentence with no subject at all.
     */
    private function actorLabel(?User $actor, string $locale): string
    {
        if (! $actor instanceof User) {
            return __('notifications.senders.system', [], $locale);
        }

        return $actor->name ?: __('notifications.senders.admin', [], $locale);
    }

    /**
     * One params array per notification, shared by the rendered message and the
     * stored params. They must not be built twice: params is re-rendered on
     * read and outranks the message column, so a fallback applied to only one
     * of them is silently discarded.
     *
     * @return array<string, mixed>
     */
    private function subscriptionNotificationParams(
        ?User $actor,
        string $locale,
        string $planName,
        ?CarbonInterface $expiresAt = null,
        ?Payment $payment = null,
        ?User $target = null,
    ): array {
        return [
            'actor' => $this->actorLabel($actor, $locale),
            'name' => trim((string) ($target?->name ?: $target?->username ?: '')),
            'plan' => $planName,
            'date' => $expiresAt?->format('d.m.Y') ?: '-',
            'amount' => $payment?->amount_minor
                ? Money::fromMinor((int) $payment->amount_minor, (string) $payment->currency)
                : null,
            'currency_code' => $payment instanceof Payment
                ? (strtoupper(trim((string) $payment->currency)) ?: 'UZS')
                : null,
            'currency' => $payment instanceof Payment
                ? Money::currencyLabel((string) $payment->currency, $locale)
                : null,
            'support_url' => Localization::appAbsoluteUrl(Localization::path('/support', $locale)),
        ];
    }

    private function subscriptionGrantedMessageKey(?Payment $payment = null, bool $queued = false): string
    {
        return match (true) {
            $payment instanceof Payment && $queued => 'notifications.billing.subscription_granted_payment_queued_message',
            $payment instanceof Payment => 'notifications.billing.subscription_granted_payment_message',
            $queued => 'notifications.billing.subscription_granted_queued_message',
            default => 'notifications.billing.subscription_granted_message',
        };
    }
}
