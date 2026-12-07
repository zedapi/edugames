<?php

namespace App\Console\Commands;

use App\Services\Library\LibraryBulkPublisher;
use Illuminate\Console\Command;

class PublishLibraryBooksCommand extends Command
{
    protected $signature = 'library:publish-books
        {--limit=}
        {--apply}
        {--continue-on-error}
        {--production}';

    protected $description = 'Publish every stored library book that is not published yet, through the same guards a single publish uses.';

    public function handle(LibraryBulkPublisher $publisher): int
    {
        if (app()->environment('production') && ! $this->option('production')) {
            $this->line('production_refused');

            return self::FAILURE;
        }

        $limit = $this->option('limit');
        $result = $publisher->publish(
            (bool) $this->option('apply'),
            (bool) $this->option('continue-on-error'),
            $limit === null || $limit === '' ? null : (int) $limit,
        );

        foreach ($result['lines'] as $line) {
            $this->line($line);
        }

        return $result['aborted'] ? self::FAILURE : self::SUCCESS;
    }
}
