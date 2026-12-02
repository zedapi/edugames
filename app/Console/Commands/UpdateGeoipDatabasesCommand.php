<?php

namespace App\Console\Commands;

use App\Services\Geoip\GeoipDatabaseUpdater;
use App\Support\SafeExternalFailure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class UpdateGeoipDatabasesCommand extends Command
{
    protected $signature = 'geoip:update {--edition=* : Limit the run to specific MaxMind edition ids} {--force : Download even when the local copy is already current}';

    protected $description = 'Download the latest MaxMind GeoLite2 databases into the configured GeoIP paths.';

    public function handle(GeoipDatabaseUpdater $updater): int
    {
        if (! $updater->isConfigured()) {
            $this->error('MAXMIND_ACCOUNT_ID and MAXMIND_LICENSE_KEY are not configured.');

            return self::FAILURE;
        }

        $available = $updater->editions();
        $requested = array_values(array_filter(array_map('trim', (array) $this->option('edition'))));
        $unknown = array_diff($requested, array_keys($available));

        if ($unknown !== []) {
            $this->error('Unknown edition(s): '.implode(', ', $unknown).'.');

            return self::FAILURE;
        }

        $editions = $requested !== [] ? $requested : array_keys($available);
        $failed = 0;

        foreach ($editions as $edition) {
            try {
                $result = $updater->update($edition, (bool) $this->option('force'));

                $this->line(sprintf(
                    '%s: %s (%s, build %s)',
                    $edition,
                    $result['status'],
                    $this->formatBytes((int) $result['bytes']),
                    $result['build_epoch'] ? date('Y-m-d', (int) $result['build_epoch']) : 'unknown',
                ));
            } catch (Throwable $exception) {
                $failed++;
                $this->error($edition.': '.SafeExternalFailure::label($exception));
                Log::error('geoip.database.update_failed', [
                    'edition' => $edition,
                    ...SafeExternalFailure::context($exception),
                ]);
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function formatBytes(int $bytes): string
    {
        return $bytes > 0 ? number_format($bytes / 1048576, 1).' MB' : 'missing';
    }
}
