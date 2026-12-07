<?php

namespace App\Services\Library;

use App\Models\LibraryBook;
use App\Support\SafeExternalFailure;
use RuntimeException;

/**
 * Publishes stored books in bulk. Every row still goes through
 * `LibraryBookManagementService::publish()`, so the provenance and page-count refusals that
 * guard a single publish guard a bulk one too; this only decides which rows are offered.
 */
class LibraryBulkPublisher
{
    public function __construct(
        private readonly LibraryBookManagementService $books,
    ) {}

    /**
     * @return array{lines: list<string>, failed: int, aborted: bool}
     */
    public function publish(bool $apply, bool $continueOnError, ?int $limit): array
    {
        $query = LibraryBook::query()
            ->where('is_active', false)
            ->orderBy('id');

        if ($limit !== null) {
            $query->limit(max(0, $limit));
        }

        $books = $query->get();

        if ($books->isEmpty()) {
            return ['lines' => ['nothing_to_publish'], 'failed' => 0, 'aborted' => false];
        }

        $lines = [];
        $failed = 0;

        foreach ($books as $book) {
            $id = $this->label($book);

            if (! $apply) {
                $lines[] = 'book '.$id.' valid';

                continue;
            }

            try {
                $this->books->publish($book);
                $lines[] = 'book '.$id.' published';
            } catch (RuntimeException $exception) {
                $failed++;
                $lines[] = 'book '.$id.' refused '.SafeExternalFailure::label($exception);

                if (! $continueOnError) {
                    return ['lines' => $lines, 'failed' => $failed, 'aborted' => true];
                }
            }
        }

        return ['lines' => $lines, 'failed' => $failed, 'aborted' => false];
    }

    private function label(LibraryBook $book): string
    {
        $reference = (string) ($book->import_reference ?? '');

        return $reference === '' ? (string) $book->getKey() : $reference;
    }
}
