<?php

namespace App\Console\Commands;

use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use Illuminate\Console\Command;

class EnsureFreeSubscriptionsCommand extends Command
{
    protected $signature = 'subscriptions:ensure-free
        {--apply : Persist the change (without this flag the command only previews)}';

    protected $description = 'Grant the free plan to every eligible user without an active subscription. Idempotent and re-runnable.';

    public function handle(FreeSubscriptionService $freeSubscriptions): int
    {
        // Candidates only: FreeSubscriptionService applies the eligibility rule,
        // so a user whose most recent period was already free is skipped.
        $query = User::query()
            ->whereNotIn('id', Subscription::query()->grantingAt(now())->select('user_id'))
            ->orderBy('id');

        $count = (clone $query)->count();

        if ($count === 0) {
            $this->info('All users already have an access-granting subscription.');

            return self::SUCCESS;
        }

        if (! $this->option('apply')) {
            $this->warn("DRY RUN — {$count} user(s) have no active subscription; eligible ones would be moved to the free plan.");
            $this->line('Re-run with <info>--apply</info> to persist.');

            return self::SUCCESS;
        }

        $ensured = 0;

        $query->chunkById(200, function ($users) use ($freeSubscriptions, &$ensured): void {
            foreach ($users as $user) {
                if ($freeSubscriptions->ensure($user) !== null) {
                    $ensured++;
                }
            }
        });

        $this->info("Attached the free plan to {$ensured} user(s).");

        return self::SUCCESS;
    }
}
