<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Library\LibraryBookDirectoryImporter;
use App\Services\Media\CdnMediaClient;
use App\Support\CdnUploadPacer;
use Illuminate\Console\Command;

class ImportLibraryBookDirectoriesCommand extends Command
{
    protected $signature = 'library:import-book-dirs
        {--dir=}
        {--owner=}
        {--limit=}
        {--apply}
        {--continue-on-error}
        {--per-user-per-minute=}
        {--access=paid}
        {--production}';

    protected $description = 'Read one folder per book, upload its PDF and cover to the CDN, and store an unpublished library row. JSON is not uploaded.';

    public function handle(LibraryBookDirectoryImporter $importer, CdnMediaClient $cdn): int
    {
        if (app()->environment('production') && ! $this->option('production')) {
            $this->line('production_refused');

            return self::FAILURE;
        }

        $access = strtolower(trim((string) $this->option('access')));

        if ($access !== 'paid' && $access !== 'free') {
            $this->line('access_invalid');

            return self::FAILURE;
        }

        $directory = (string) $this->option('dir');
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
        $importer->usePacer(CdnUploadPacer::fromConfig(
            $override === null || $override === '' ? null : (int) $override,
        ));

        if ($apply) {
            config([
                'edugames.media.cdn.poll_ready_attempts' => 90,
                'edugames.media.cdn.poll_ready_sleep_ms' => 2000,
                'support.attachments.scan.timeout' => 300,
            ]);
            $this->line('waiting for the cdn scan, up to 3 minutes per file');
            $this->line('local scan up to 5 minutes per file');
        }

        $limit = $this->option('limit');
        $result = $importer->import(
            $operator,
            $directory,
            $apply,
            (bool) $this->option('continue-on-error'),
            $limit === null || $limit === '' ? null : (int) $limit,
            $access,
        );

        foreach ($result['lines'] as $line) {
            $this->line($line);
        }

        return $result['aborted'] ? self::FAILURE : self::SUCCESS;
    }
}
