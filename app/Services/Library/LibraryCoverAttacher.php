<?php

namespace App\Services\Library;

use App\Exceptions\LibraryRefused;
use App\Exceptions\UnusableMediaException;
use App\Models\LibraryBook;
use App\Models\User;
use App\Services\Media\CdnMediaRefused;
use App\Support\CdnUploadPacer;
use App\Support\SafeExternalFailure;
use App\Support\UploadPolicy;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Attaches a cover to a book that is already stored. The directory importer has no page-1
 * render fallback, so a folder carrying no cover produced a row with `cover_media_id` null;
 * the PDFs those rows were built from no longer exist locally, which rules out a re-import.
 * This reads a manifest of prepared images and sends each one through the same service the
 * panel uses, so a cover arrives private on the CDN like any other library asset.
 */
class LibraryCoverAttacher
{
    private ?CdnUploadPacer $pacer = null;

    public function __construct(
        private readonly LibraryBookManagementService $books,
    ) {}

    public function usePacer(CdnUploadPacer $pacer): self
    {
        $this->pacer = $pacer;

        return $this;
    }

    /**
     * @return array{lines: list<string>, failed: int, aborted: bool}
     */
    public function attach(
        User $operator,
        string $manifestPath,
        bool $apply,
        bool $continueOnError,
        ?int $limit,
    ): array {
        $items = $this->items($manifestPath);

        if ($items === null) {
            return ['lines' => ['manifest_unreadable'], 'failed' => 1, 'aborted' => true];
        }

        $lines = [];
        $failed = 0;
        $seen = 0;

        foreach ($items as $item) {
            if ($limit !== null && $seen >= $limit) {
                break;
            }

            $seen++;
            $reference = is_array($item) && is_string($item['dir'] ?? null) ? trim($item['dir']) : '';
            $source = is_array($item) && is_string($item['cover_file'] ?? null) ? $item['cover_file'] : '';
            $id = $reference === '' ? 'item '.$seen : $reference;

            $reason = $this->refusal($reference, $source);

            if ($reason !== null) {
                $failed++;
                $lines[] = 'book '.$id.' refused '.$reason;

                if (! $continueOnError) {
                    return ['lines' => $lines, 'failed' => $failed, 'aborted' => true];
                }

                continue;
            }

            $matches = LibraryBook::withTrashed()
                ->where('import_reference', $reference)
                ->get();

            if ($matches->count() !== 1) {
                $failed++;
                $lines[] = 'book '.$id.' refused '.($matches->isEmpty() ? 'reference_missing' : 'reference_ambiguous');

                if (! $continueOnError) {
                    return ['lines' => $lines, 'failed' => $failed, 'aborted' => true];
                }

                continue;
            }

            $book = $matches->first();

            if ($book->cover_media_id !== null) {
                $lines[] = 'book '.$id.' cover_present';

                continue;
            }

            if (! $apply) {
                $lines[] = 'book '.$id.' valid';

                continue;
            }

            $temp = null;

            try {
                $this->pace($operator);
                [$cover, $temp] = $this->uploadFrom($source);
                $this->books->update($operator, $book, [], null, $cover);
                $lines[] = 'book '.$id.' attached';
            } catch (CdnMediaRefused|ValidationException|UnusableMediaException|RuntimeException $exception) {
                $failed++;
                $lines[] = 'book '.$id.' refused '.SafeExternalFailure::label($exception);

                if (! $continueOnError) {
                    return ['lines' => $lines, 'failed' => $failed, 'aborted' => true];
                }
            } finally {
                if (is_string($temp)) {
                    @unlink($temp);
                }
            }
        }

        return ['lines' => $lines, 'failed' => $failed, 'aborted' => false];
    }

    /**
     * @return list<mixed>|null
     */
    private function items(string $manifestPath): ?array
    {
        if ($manifestPath === '' || ! is_file($manifestPath) || ! is_readable($manifestPath)) {
            return null;
        }

        $raw = file_get_contents($manifestPath);

        if (! is_string($raw)) {
            return null;
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        $items = is_array($decoded) ? ($decoded['items'] ?? null) : null;

        return is_array($items) ? array_values($items) : null;
    }

    private function refusal(string $reference, string $source): ?string
    {
        if ($reference === '') {
            return 'reference_empty';
        }

        if ($source === '' || ! is_file($source) || ! is_readable($source)) {
            return 'cover_unreadable';
        }

        $size = filesize($source);

        if ($size === false || $size <= 0) {
            return 'cover_unreadable';
        }

        if ($size > UploadPolicy::configuredImageMaxKb() * 1024) {
            return 'cover_too_large';
        }

        $mime = mime_content_type($source);

        if (! is_string($mime) || ! str_starts_with($mime, 'image/')) {
            return 'cover_not_an_image';
        }

        return null;
    }

    /**
     * @return array{0: UploadedFile, 1: string}
     */
    private function uploadFrom(string $source): array
    {
        $temp = tempnam(sys_get_temp_dir(), 'library-cover-');

        if ($temp === false || ! copy($source, $temp)) {
            throw new LibraryRefused('library_import_file');
        }

        $mime = mime_content_type($temp);

        return [new UploadedFile(
            $temp,
            basename($source),
            is_string($mime) ? $mime : 'application/octet-stream',
            UPLOAD_ERR_OK,
            true,
        ), $temp];
    }

    private function pace(User $operator): void
    {
        $this->pacer?->await((int) $operator->getKey());
    }
}
