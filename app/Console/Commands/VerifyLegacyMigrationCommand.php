<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RendersLegacyMigrationReport;
use App\Support\LegacyMigrationVerifier;
use Illuminate\Console\Command;
use Throwable;

/**
 * Reconciles an applied legacy migration against the dump it came from.
 *
 * The dump is re-exported from a live site, so its counts move; this reads the file in
 * hand rather than a baseline written down last week. Read-only.
 */
class VerifyLegacyMigrationCommand extends Command
{
    use RendersLegacyMigrationReport;

    protected $signature = 'legacy:verify-migration
        {source? : SQL dump path; defaults to tmp/edugames.sql}
        {--coverage : Show the dump-versus-database counts as well as the invariants}';

    protected $description = 'Reconcile the imported data against the legacy SQL dump and report every broken invariant.';

    public function handle(): int
    {
        try {
            $source = $this->argument('source');
            $verifier = LegacyMigrationVerifier::make(is_string($source) ? $source : null);
            $report = $verifier->verify();
        } catch (Throwable $exception) {
            report($exception);
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        return $this->renderLegacyMigrationReport($report, (bool) $this->option('coverage'));
    }
}
