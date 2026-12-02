<?php

namespace App\Console\Commands;

use App\Enums\SubscriptionStatus;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Admin\AdminAuditLogService;
use App\Services\Billing\FreeSubscriptionService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ReleaseGrantsQueuedBehindFreeCommand extends Command
{
    protected $signature = 'subscriptions:release-grants-queued-behind-free
        {--apply : Start the grants now (without this flag the command only lists them)}
        {--subscription=* : Only these subscription ids; a listed row starts even when its start is not the free window\'s end}';

    protected $description = 'Start every not-yet-started paid row queued at the end of the free window (or each listed row), keeping its stored end. Idempotent.';

    /** @var list<int> */
    private array $listed = [];

    public function handle(FreeSubscriptionService $freeSubscriptions, AdminAuditLogService $audit): int
    {
        $values = array_map('strval', (array) $this->option('subscription'));
        $invalid = array_values(array_filter($values, fn (string $value): bool => preg_match('/^[1-9][0-9]*$/', $value) !== 1));

        if ($invalid !== []) {
            $this->error('Not a subscription id: '.implode(', ', $invalid).'. Nothing was released.');

            return self::FAILURE;
        }

        $this->listed = array_values(array_unique(array_map('intval', $values)));
        $now = CarbonImmutable::now();
        $candidates = $this->candidates($now)->get()
            ->filter(fn (Subscription $row): bool => $this->releasable($row, $now))
            ->values();
        $released = 0;

        if ($candidates->isEmpty()) {
            $this->reportSkipped([], $now);
            $this->info('No grant is queued behind a free window.');

            return self::SUCCESS;
        }

        $this->table(
            ['subscription', 'user', 'plan', 'starts', 'ends', 'free row'],
            $candidates->map(fn (Subscription $row): array => [
                $row->getKey(),
                $row->user_id,
                $row->plan?->code,
                $row->current_period_starts_at?->toDateTimeString(),
                $row->effectivePeriodEndsAt()?->toDateTimeString(),
                $this->liveFreeRow($row, $now)?->getKey(),
            ])->all(),
        );

        if (! $this->option('apply')) {
            $this->reportSkipped($candidates->modelKeys(), $now);
            $this->warn("DRY RUN — {$candidates->count()} grant(s) would start now. Re-run with --apply to persist.");

            return self::SUCCESS;
        }

        $startedIds = [];

        foreach ($candidates as $candidate) {
            $started = DB::transaction(function () use ($candidate, $freeSubscriptions, $audit): bool {
                $now = CarbonImmutable::now();
                $userQuery = User::query()->whereKey($candidate->user_id);
                $userQuery->getQuery()->lockForUpdate();
                $user = $userQuery->firstOrFail();
                $rowQuery = $this->candidates($now)->whereKey($candidate->getKey());
                $rowQuery->getQuery()->lockForUpdate();
                $row = $rowQuery->first();

                if (! $row instanceof Subscription || ! $this->releasable($row, $now)) {
                    return false;
                }

                $before = [
                    'subscription_id' => $row->getKey(),
                    'starts_at' => $row->starts_at,
                    'current_period_starts_at' => $row->current_period_starts_at,
                    'ends_at' => $row->effectivePeriodEndsAt(),
                ];

                $row->forceFill(['starts_at' => $now, 'current_period_starts_at' => $now])->save();
                $freeSubscriptions->standDownGrant($user);

                $audit->record(
                    null,
                    $user,
                    'subscription.updated',
                    __('admin.audit.summaries.subscription_updated'),
                    before: $before,
                    after: [
                        'subscription_id' => $row->getKey(),
                        'starts_at' => $now,
                        'current_period_starts_at' => $now,
                        'ends_at' => $row->effectivePeriodEndsAt(),
                    ],
                    context: ['command' => 'subscriptions:release-grants-queued-behind-free'],
                );

                return true;
            });

            if ($started) {
                $released++;
                $startedIds[] = (int) $candidate->getKey();
            }
        }

        $this->reportSkipped($startedIds, $now);
        $this->info("Started {$released} grant(s) queued behind a free window.");

        return self::SUCCESS;
    }

    /**
     * @return Builder<Subscription>
     */
    private function candidates(CarbonImmutable $now): Builder
    {
        return Subscription::query()
            ->with('plan:id,code')
            ->inLocalQueue()
            ->heldOrQueuedAt($now)
            ->when($this->listed !== [], fn (Builder $only): Builder => $only->whereKey($this->listed))
            ->where('current_period_starts_at', '>', $now)
            ->whereNotExists(fn ($earlier) => $earlier->selectRaw('1')
                ->from('subscriptions as earlier')
                ->join('plans as earlier_plan', 'earlier_plan.id', '=', 'earlier.plan_id')
                ->whereColumn('earlier.user_id', 'subscriptions.user_id')
                ->whereColumn('earlier.id', '!=', 'subscriptions.id')
                ->whereNull('earlier.organization_subscription_id')
                ->where('earlier_plan.code', '!=', FreeSubscriptionService::PLAN_CODE)
                ->whereIn('earlier.status', SubscriptionStatus::accessGrantingValues())
                ->whereRaw('COALESCE(earlier.current_period_ends_at, earlier.ends_at) >= ?', [$now])
                ->where(fn ($before) => $before->whereNull('earlier.current_period_starts_at')
                    ->orWhereColumn('earlier.current_period_starts_at', '<', 'subscriptions.current_period_starts_at')))
            ->orderBy('current_period_starts_at')
            ->orderBy('id');
    }

    private function releasable(Subscription $row, CarbonImmutable $now): bool
    {
        $free = $this->liveFreeRow($row, $now);

        if (! $free instanceof Subscription) {
            return false;
        }

        if ($this->listed !== []) {
            return true;
        }

        $freeEnd = $free->effectivePeriodEndsAt();

        return $freeEnd !== null && $row->current_period_starts_at?->getTimestamp() === $freeEnd->getTimestamp();
    }

    /**
     * @param  array<int, int>  $handled
     */
    private function reportSkipped(array $handled, CarbonImmutable $now): void
    {
        foreach (array_diff($this->listed, $handled) as $id) {
            $row = Subscription::query()->find($id);
            $reason = match (true) {
                ! $row instanceof Subscription => 'no such subscription',
                ! $this->candidates($now)->whereKey($id)->exists() => 'it is not a not-yet-started paid row with only a free window before it',
                ! $this->liveFreeRow($row, $now) instanceof Subscription => 'its user has no live free window',
                default => 'it changed while the command ran',
            };
            $this->warn("Subscription {$id} was not released: {$reason}.");
        }
    }

    private function liveFreeRow(Subscription $row, CarbonImmutable $now): ?Subscription
    {
        return Subscription::query()
            ->where('user_id', $row->user_id)
            ->whereNull('organization_subscription_id')
            ->grantingAt($now)
            ->whereHas('plan', fn (Builder $plan): Builder => $plan->where('code', FreeSubscriptionService::PLAN_CODE))
            ->orderByDesc('id')
            ->first();
    }
}
