<?php

namespace App\Console\Commands;

use App\Services\Media\CdnStateReconciler;
use Illuminate\Console\Command;

class ReconcileCdnStateCommand extends Command
{
    protected $signature = 'media:reconcile-cdn-state
        {--limit=200 : Rows to examine in this run}
        {--apply : Fetch the CDN state and rewrite the stale rows instead of only reporting them}';

    protected $description = 'Report (or refresh with --apply) media assets whose stored CDN state is not terminal.';

    public function handle(CdnStateReconciler $reconciler): int
    {
        $apply = (bool) $this->option('apply');
        $report = $reconciler->run((int) $this->option('limit'), $apply);

        if ($report['stopped_reason'] === 'cdn_disabled') {
            $this->info('cdn.media.reconcile cdn_disabled');

            return self::SUCCESS;
        }

        if (! $apply) {
            $this->info(sprintf(
                'cdn.media.reconcile_preview selected=%d by_status=%s ids=%s',
                $report['selected'],
                json_encode($report['by_status']),
                implode(',', $report['ids']),
            ));

            return self::SUCCESS;
        }

        $this->info(sprintf(
            'cdn.media.reconcile selected=%d updated=%d still_pending=%d skipped=%d missing=%d invalid=%d errors=%d stopped=%s',
            $report['selected'],
            $report['updated'],
            $report['still_pending'],
            $report['skipped'],
            $report['missing'],
            $report['invalid'],
            $report['errors'],
            $report['stopped_reason'] ?? 'none',
        ));

        return in_array($report['stopped_reason'], [null, 'budget'], true) ? self::SUCCESS : self::FAILURE;
    }
}
