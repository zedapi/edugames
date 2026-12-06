<?php

namespace App\Console\Commands;

use App\Models\LibraryBook;
use App\Services\Library\LibraryBookManagementService;
use App\Support\LibrarySupport;
use Illuminate\Console\Command;

class BackfillLibraryPagesCommand extends Command
{
    protected $signature = 'library:backfill-pages {--limit=} {--apply}';

    protected $description = 'Write library page counts the CDN projection has since reported.';

    public function handle(LibraryBookManagementService $books): int
    {
        if (! LibrarySupport::isReady()) {
            $this->components->warn('Library tables are absent; nothing to backfill.');

            return self::SUCCESS;
        }

        $query = LibraryBook::query()
            ->whereNull('pages_count')
            ->whereNotNull('pdf_media_id')
            ->orderBy('id');

        $limit = $this->option('limit');

        if (is_numeric($limit) && (int) $limit > 0) {
            $query->limit((int) $limit);
        }

        $apply = (bool) $this->option('apply');
        $gap = (int) max(1, (int) ceil(60 / max(1, (int) config('edugames.media.cdn.uploads_per_minute', 30))));
        $counts = ['updated' => 0, 'pending' => 0, 'unreadable' => 0, 'would_update' => 0];
        $refreshed = false;

        foreach ($query->get() as $book) {
            if ($books->needsPageCountRefresh($book)) {
                if ($refreshed) {
                    sleep($gap);
                }

                $refreshed = true;
            }

            $outcome = $books->backfillPageCount($book, $apply);
            $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
        }

        $this->line('updated='.$counts['updated']);
        $this->line('pending='.$counts['pending']);
        $this->line('unreadable='.$counts['unreadable']);
        $this->line('would_update='.$counts['would_update']);

        return self::SUCCESS;
    }
}
