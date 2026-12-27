<?php

namespace App\Console\Commands;

use App\Services\Live\LiveBroadcastService;
use Illuminate\Console\Command;

class ReconcileLiveSessionsCommand extends Command
{
    protected $signature = 'live:reconcile';

    protected $description = 'Stop live sessions past their end or with the feature off, alert once on a silent supervisor and close sessions it abandoned.';

    public function handle(LiveBroadcastService $broadcast): int
    {
        $counts = $broadcast->reconcile();

        if (array_sum($counts) > 0) {
            $this->info(sprintf(
                'live.reconciled disabled=%d expired=%d alerted=%d lost=%d',
                $counts['disabled'],
                $counts['expired'],
                $counts['alerted'],
                $counts['lost'],
            ));
        }

        return self::SUCCESS;
    }
}
