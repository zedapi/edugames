<?php

namespace App\Services\Billing;

use App\Enums\SubscriptionStatus;
use App\Jobs\CancelProviderSubscription;
use App\Models\Subscription;
use App\Services\Billing\Providers\LemonSqueezyClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

class ProviderCancellationService
{
    private const RETRY_AFTER_HOURS = 24;

    private const STATE_READ_TIMEOUT = 5;

    private const ENDED_PROVIDER_STATES = ['cancelled', 'expired'];

    public function __construct(private readonly LemonSqueezyClient $client) {}

    /**
     * @return array<int, int>
     */
    public function request(int $userId): array
    {
        $rows = $this->live(Subscription::query()->where('user_id', $userId))
            ->where(fn (Builder $flag): Builder => $flag->where('cancel_at_period_end', false)
                ->orWhereNull('cancel_at_period_end'))
            ->lockForUpdate()
            ->get();

        foreach ($rows as $row) {
            $this->markRequested($row);
            $this->dispatchAfterCommit((int) $row->getKey());
        }

        return $rows->modelKeys();
    }

    public function requestFor(Subscription $row): void
    {
        $this->markRequested($row);
        $this->dispatchAfterCommit((int) $row->getKey());
    }

    public function postponeRetry(int $subscriptionId): void
    {
        $this->pending(Subscription::query()->whereKey($subscriptionId))
            ->update(['provider_cancel_requested_at' => now()]);
    }

    public function cancel(Subscription $row): bool
    {
        if ($row->provider_cancel_confirmed_at !== null) {
            return true;
        }

        if (! $row->cancel_at_period_end && ! $this->stopAtProvider($row)) {
            return false;
        }

        $row->refresh();
        $row->forceFill([
            'provider_cancel_confirmed_at' => now(),
            'cancel_at_period_end' => true,
            'auto_renew' => false,
            'cancel_requested_at' => $row->cancel_requested_at ?? now(),
        ])->save();

        return true;
    }

    public function stopAtProvider(Subscription $row): bool
    {
        $client = $this->client->forStore($row->store_key);
        $key = (string) $row->provider_subscription_id;

        return $client->cancelSubscription($key)['ok'] || $this->endedAtProvider($client, $key);
    }

    public function isRequestOpen(Subscription $row): bool
    {
        return $row->provider_cancel_requested_at !== null && $row->provider_cancel_confirmed_at === null;
    }

    public function cancelNow(Subscription $row): bool
    {
        $this->markRequested($row);

        return $this->cancel($row);
    }

    public function isCancellable(Subscription $row): bool
    {
        $suspended = $row->hasStatus(SubscriptionStatus::Expired)
            && $row->cancellation_reason === Subscription::PROVIDER_SUSPENDED_REASON;

        return $row->isProviderManaged()
            && ! $row->isOrganizationSeat()
            && ! $row->cancel_at_period_end
            && ($suspended
                || $row->isProviderHeld()
                || $this->refundAwaitsCancellation($row)
                || ! SubscriptionStatus::normalize($row->status)->isTerminal());
    }

    private function refundAwaitsCancellation(Subscription $row): bool
    {
        return $row->hasStatus(SubscriptionStatus::Refunded)
            && $this->isRequestOpen($row);
    }

    private function endedAtProvider(LemonSqueezyClient $client, string $providerSubscriptionId): bool
    {
        $state = $client->subscriptionState($providerSubscriptionId, self::STATE_READ_TIMEOUT);

        return $state['ok']
            && in_array(strtolower(trim((string) $state['attributes']['status'])), self::ENDED_PROVIDER_STATES, true);
    }

    /**
     * @param  Builder<Subscription>  $query
     * @return Builder<Subscription>
     */
    public function pending(Builder $query): Builder
    {
        return $this->live($query)
            ->whereNotNull('provider_cancel_requested_at')
            ->whereNull('provider_cancel_confirmed_at');
    }

    public function retryOverdue(): int
    {
        $count = 0;

        $this->pending(Subscription::query())
            ->where('provider_cancel_requested_at', '<=', now()->subHours(self::RETRY_AFTER_HOURS))
            ->select('id')
            ->lazyById()
            ->each(function (Subscription $row) use (&$count): void {
                CancelProviderSubscription::dispatch((int) $row->getKey());
                $count++;
            });

        return $count;
    }

    private function dispatchAfterCommit(int $subscriptionId): void
    {
        DB::afterCommit(function () use ($subscriptionId): void {
            try {
                CancelProviderSubscription::dispatch($subscriptionId);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    private function markRequested(Subscription $row): void
    {
        $row->forceFill([
            'provider_cancel_requested_at' => now(),
            'provider_cancel_confirmed_at' => null,
        ])->save();
    }

    /**
     * @param  Builder<Subscription>  $query
     * @return Builder<Subscription>
     */
    private function live(Builder $query): Builder
    {
        return $query->providerManaged()
            ->whereNull('organization_subscription_id')
            ->where(fn (Builder $state): Builder => $state
                ->whereNotIn('status', SubscriptionStatus::terminalValues())
                ->orWhere(fn (Builder $suspended): Builder => $suspended
                    ->where('status', SubscriptionStatus::Expired->value)
                    ->where('cancellation_reason', Subscription::PROVIDER_SUSPENDED_REASON))
                ->orWhere(fn (Builder $refunded): Builder => $refunded
                    ->where('status', SubscriptionStatus::Refunded->value)
                    ->whereNotNull('provider_cancel_requested_at')
                    ->whereNull('provider_cancel_confirmed_at'))
                ->orWhereIn('cancellation_reason', Subscription::PROVIDER_HELD_REASONS));
    }
}
