<?php

namespace App\Console\Commands;

use App\Models\LibraryBook;
use App\Models\User;
use App\Services\Library\LibraryBookManagementService;
use App\Support\LibrarySupport;
use App\Support\SafeExternalFailure;
use Illuminate\Console\Command;
use Throwable;

class BackfillLibraryProvenanceCommand extends Command
{
    protected $signature = 'library:backfill-provenance {--dir=} {--owner=} {--limit=} {--apply}';

    protected $description = 'Write the source URL each imported book.json still records.';

    public function handle(LibraryBookManagementService $books): int
    {
        if (! LibrarySupport::isReady()) {
            $this->components->warn('Library tables are absent; nothing to backfill.');

            return self::SUCCESS;
        }

        $directory = rtrim((string) $this->option('dir'), DIRECTORY_SEPARATOR);

        if ($directory === '' || ! is_dir($directory)) {
            $this->components->error('Pass --dir with the folder that holds one directory per book.');

            return self::FAILURE;
        }

        $operator = User::query()->find($this->option('owner'));

        if (! $operator instanceof User) {
            $this->line('owner_missing');

            return self::FAILURE;
        }

        $query = LibraryBook::query()
            ->whereNotNull('import_reference')
            ->where(function ($builder): void {
                $builder->whereNull('source_url')->orWhere('source_url', '');
            })
            ->where(function ($builder): void {
                $builder->whereNull('rights_note')->orWhere('rights_note', '');
            })
            ->orderBy('id');

        $limit = $this->option('limit');

        if (is_numeric($limit) && (int) $limit > 0) {
            $query->limit((int) $limit);
        }

        $apply = (bool) $this->option('apply');
        $counts = ['updated' => 0, 'would_update' => 0, 'no_folder' => 0, 'no_url' => 0, 'refused' => 0];

        foreach ($query->get() as $book) {
            $reference = (string) $book->import_reference;
            $path = $directory.DIRECTORY_SEPARATOR.$reference.DIRECTORY_SEPARATOR.'book.json';

            if (! is_file($path)) {
                $counts['no_folder']++;
                $this->line('book '.$reference.' no_folder');

                continue;
            }

            $decoded = json_decode((string) file_get_contents($path), true);
            $url = is_array($decoded) ? trim((string) ($decoded['pdfUrl'] ?? '')) : '';

            if ($url === '') {
                $counts['no_url']++;
                $this->line('book '.$reference.' no_url');

                continue;
            }

            if (! $apply) {
                $counts['would_update']++;
                $this->line('book '.$reference.' would_update');

                continue;
            }

            try {
                $books->update($operator, $book, ['source_url' => $url]);
            } catch (Throwable $exception) {
                $counts['refused']++;
                $this->line('book '.$reference.' refused '.SafeExternalFailure::label($exception));

                continue;
            }

            if (trim((string) $book->fresh()->source_url) === '') {
                $counts['refused']++;
                $this->line('book '.$reference.' refused source_url_rejected');

                continue;
            }

            $counts['updated']++;
            $this->line('book '.$reference.' updated');
        }

        $this->components->info(
            'provenance backfill: '.collect($counts)
                ->map(fn (int $value, string $key): string => $key.'='.$value)
                ->implode(' ')
        );

        return self::SUCCESS;
    }
}
