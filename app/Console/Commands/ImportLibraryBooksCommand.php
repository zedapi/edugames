<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Library\LibraryBookImporter;
use App\Services\Media\CdnMediaClient;
use App\Support\CdnUploadPacer;
use Illuminate\Console\Command;

class ImportLibraryBooksCommand extends Command
{
    protected $signature = 'library:import-books
        {--dir=}
        {--sheet=}
        {--limit=}
        {--apply}
        {--continue-on-error}
        {--per-user-per-minute=}
        {--owner=}
        {--production}';

    protected $description = 'Validate a library spreadsheet and, with --apply, create unpublished books. About 2 seconds per file for the readiness poll, plus pacer waits.';

    public function handle(LibraryBookImporter $importer, CdnMediaClient $cdn): int
    {
        // Same guard as `library:import-book-dirs`: a bulk write to production is asked
        // for explicitly, never inherited from whichever environment the shell is in.
        if (app()->environment('production') && ! $this->option('production')) {
            $this->line('production_refused');

            return self::FAILURE;
        }

        if (! $cdn->enabled()) {
            $this->line('cdn_not_configured');

            return self::FAILURE;
        }

        $directory = (string) $this->option('dir');
        $sheet = (string) $this->option('sheet');

        if ($directory === '' || ! is_dir($directory) || $sheet === '' || ! is_file($sheet)) {
            $this->line('sheet_unreadable');

            return self::FAILURE;
        }

        $operator = User::query()->find($this->option('owner'));

        if (! $operator instanceof User) {
            $this->line('owner_missing');

            return self::FAILURE;
        }

        $override = $this->option('per-user-per-minute');
        $importer->usePacer(CdnUploadPacer::fromConfig(
            $override === null || $override === '' ? null : (int) $override,
        ));

        $apply = (bool) $this->option('apply');

        if ($apply) {
            $this->line('readiness_poll about 2 seconds per uploaded file, plus pacer waits');
        }

        $limit = $this->option('limit');
        $result = $importer->import(
            $operator,
            $directory,
            $sheet,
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
