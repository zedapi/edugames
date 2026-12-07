<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Library\LibraryCoverAttacher;
use App\Services\Media\CdnMediaClient;
use App\Support\CdnUploadPacer;
use Illuminate\Console\Command;

class AttachLibraryCoversCommand extends Command
{
    protected $signature = 'library:attach-covers
        {--manifest=}
        {--owner=}
        {--limit=}
        {--apply}
        {--continue-on-error}
        {--per-user-per-minute=}
        {--production}';

    protected $description = 'Attach a prepared cover image to each stored library book a manifest names, for rows the directory import left without one.';

    public function handle(LibraryCoverAttacher $attacher, CdnMediaClient $cdn): int
    {
        if (app()->environment('production') && ! $this->option('production')) {
            $this->line('production_refused');

            return self::FAILURE;
        }

        $operator = User::query()->find($this->option('owner'));

        if (! $operator instanceof User) {
            $this->line('owner_missing');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');

        if ($apply && ! $cdn->enabled()) {
            $this->line('cdn_not_configured');

            return self::FAILURE;
        }

        $override = $this->option('per-user-per-minute');
        $attacher->usePacer(CdnUploadPacer::fromConfig(
            $override === null || $override === '' ? null : (int) $override,
        ));

        if ($apply) {
            config([
                'edugames.media.cdn.poll_ready_attempts' => 90,
                'edugames.media.cdn.poll_ready_sleep_ms' => 2000,
                'support.attachments.scan.timeout' => 300,
            ]);
            $this->line('waiting for the cdn scan, up to 3 minutes per file');
        }

        $limit = $this->option('limit');
        $result = $attacher->attach(
            $operator,
            (string) $this->option('manifest'),
            $apply,
            (bool) $this->option('continue-on-error'),
            $limit === null || $limit === '' ? null : (int) $limit,
        );

        foreach ($result['lines'] as $line) {
            $this->line($line);
        }

        return $result['aborted'] ? self::FAILURE : self::SUCCESS;
    }
}
