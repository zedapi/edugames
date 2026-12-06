<?php

namespace App\Services\Library;

use App\Enums\LibraryBookType;
use App\Exceptions\LibraryRefused;
use App\Exceptions\UnusableMediaException;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\LibraryBook;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Media\CdnMediaRefused;
use App\Support\CdnUploadPacer;
use App\Support\LibrarySupport;
use App\Support\SafeExternalFailure;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class LibraryBookDirectoryImporter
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
    public function import(
        User $operator,
        string $directory,
        bool $apply,
        bool $continueOnError,
        ?int $limit,
        string $accessLevel,
    ): array {
        if ($accessLevel === 'paid' && ! LibrarySupport::paidAccessEnabled()) {
            return ['lines' => ['paid_access_disabled'], 'failed' => 1, 'aborted' => true];
        }

        $folders = $this->folders($directory);

        if ($folders === null) {
            return ['lines' => ['directory_unreadable'], 'failed' => 1, 'aborted' => true];
        }

        $lines = [];
        $failed = 0;
        $createdIds = [];
        $seen = 0;

        foreach ($folders as $folder) {
            if ($limit !== null && $seen >= $limit) {
                break;
            }

            $seen++;
            $id = basename($folder);
            $parsed = $this->parse($folder, $accessLevel);

            if (isset($parsed['reason'])) {
                $failed++;
                $lines[] = 'dir '.$id.' refused '.$parsed['reason'];

                if (! $continueOnError) {
                    return ['lines' => $lines, 'failed' => $failed, 'aborted' => true];
                }

                continue;
            }

            if (! $apply) {
                $lines[] = 'dir '.$id.' valid';

                continue;
            }

            $existing = LibraryBook::withTrashed()
                ->where('language', 'uz')
                ->where('import_reference', $parsed['reference'])
                ->first();

            if ($existing instanceof LibraryBook) {
                $stored = $existing->pdfMedia instanceof MediaAsset ? $existing->pdfMedia->size_bytes : 0;

                if ($stored !== $parsed['bytes']) {
                    $lines[] = 'dir '.$id.' file_changed';
                }

                try {
                    $this->books->update($operator, $existing, $parsed['payload']);
                    $lines[] = 'dir '.$id.' updated';
                } catch (Throwable $exception) {
                    $failed++;
                    $lines[] = 'dir '.$id.' refused '.SafeExternalFailure::label($exception);

                    if (! $continueOnError) {
                        return ['lines' => $lines, 'failed' => $failed, 'aborted' => true];
                    }
                }

                continue;
            }

            $temp = null;
            $coverTemp = null;

            try {
                $this->pace($operator);
                [$upload, $temp] = $this->uploadFrom($parsed['pdf'], basename($parsed['pdf']));
                $cover = null;

                if (is_string($parsed['cover'])) {
                    $this->pace($operator);
                    [$cover, $coverTemp] = $this->uploadFrom($parsed['cover'], basename($parsed['cover']));
                }

                $book = $this->books->create($operator, $parsed['payload'], $upload, $cover);
                $createdIds[] = (int) $book->getKey();
                $lines[] = 'dir '.$id.' created';

                if (! is_string($parsed['cover'])) {
                    $lines[] = 'dir '.$id.' cover_missing';
                }
            } catch (CdnMediaRefused|ValidationException|UnusableMediaException|RuntimeException $exception) {
                $failed++;
                $lines[] = 'dir '.$id.' refused '.SafeExternalFailure::label($exception);

                if (! $continueOnError) {
                    return $this->finish($lines, $failed, true, $createdIds);
                }
            } finally {
                if (is_string($temp)) {
                    @unlink($temp);
                }

                if (is_string($coverTemp)) {
                    @unlink($coverTemp);
                }
            }
        }

        return $this->finish($lines, $failed, false, $createdIds);
    }

    /**
     * @param  list<string>  $lines
     * @param  list<int>  $createdIds
     * @return array{lines: list<string>, failed: int, aborted: bool}
     */
    private function finish(array $lines, int $failed, bool $aborted, array $createdIds): array
    {
        if ($createdIds === []) {
            return ['lines' => $lines, 'failed' => $failed, 'aborted' => $aborted];
        }

        $pending = 0;
        $unreadable = 0;

        foreach ($createdIds as $id) {
            $book = LibraryBook::query()->find($id);

            if (! $book instanceof LibraryBook) {
                continue;
            }

            $book->refresh();

            if ($book->pages_count !== null) {
                continue;
            }

            $status = $this->books->backfillPageCount($book, true);

            if ($status === 'pending') {
                $pending++;
            }

            if ($status === 'unreadable') {
                $unreadable++;
            }
        }

        $lines[] = 'pages_pending='.$pending;
        $lines[] = 'pages_unreadable='.$unreadable;

        return ['lines' => $lines, 'failed' => $failed, 'aborted' => $aborted];
    }

    /**
     * @return list<string>|null
     */
    private function folders(string $directory): ?array
    {
        $root = realpath($directory);

        if ($root === false || ! is_dir($root)) {
            return null;
        }

        $folders = [];

        foreach (scandir($root) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $full = $root.DIRECTORY_SEPARATOR.$name;

            if (is_dir($full)) {
                $folders[] = $full;
            }
        }

        sort($folders);

        return $folders;
    }

    /**
     * @return array{reason: string}|array{reference: string, payload: array<string, mixed>, pdf: string, cover: ?string, bytes: int}
     */
    private function parse(string $folder, string $accessLevel): array
    {
        $metaPath = $folder.DIRECTORY_SEPARATOR.'book.json';
        $decoded = is_file($metaPath) ? json_decode((string) file_get_contents($metaPath), true) : null;

        if (! is_array($decoded)) {
            return ['reason' => 'json'];
        }

        $title = trim((string) ($decoded['titleUz'] ?? ''));

        if ($title === '') {
            return ['reason' => 'title'];
        }

        $type = strtolower(trim((string) ($decoded['bookType'] ?? '')));

        if ($type === 'anthology') {
            $type = 'workbook';
        }

        if (LibraryBookType::tryNormalize($type) === null) {
            return ['reason' => 'book_type '.$type];
        }

        $subjectId = $this->subjectId(is_array($decoded['subject'] ?? null) ? $decoded['subject'] : [], $title);

        if ($subjectId === null) {
            $code = trim((string) (is_array($decoded['subject'] ?? null) ? ($decoded['subject']['code'] ?? '') : ''));

            return ['reason' => 'subject '.$code];
        }

        $grade = $decoded['gradeNumber'] ?? null;
        $gradeIds = [];

        if ($grade !== null && $grade !== '') {
            if (! is_numeric($grade) || (int) $grade < 1) {
                return ['reason' => 'grades '.$grade];
            }

            $row = EducationGrade::query()->where('number', (int) $grade)->first();

            if (! $row instanceof EducationGrade) {
                return ['reason' => 'grades '.$grade];
            }

            $gradeIds[] = (int) $row->getKey();
        }

        $pdfs = $this->pdfs($folder);

        if (count($pdfs) !== 1) {
            return ['reason' => count($pdfs) === 0 ? 'pdf' : 'pdf_many'];
        }

        $head = (string) file_get_contents($pdfs[0], false, null, 0, 5);

        if ($head !== '%PDF-') {
            return ['reason' => 'pdf'];
        }

        $ceiling = max(1, (int) config('edugames.library.pdf_max_kb', 51200)) * 1024;

        if ((int) filesize($pdfs[0]) > $ceiling) {
            return ['reason' => 'file_size'];
        }

        $description = trim((string) ($decoded['descriptionUz'] ?? ''));
        $authors = is_array($decoded['authors'] ?? null) ? $decoded['authors'] : [];
        $isbn = $this->isbn($decoded['isbn'] ?? '');

        if (mb_strlen($isbn) > 20) {
            return ['reason' => 'isbn'];
        }

        return [
            'reference' => basename($folder),
            'pdf' => $pdfs[0],
            'cover' => $this->cover($folder),
            'bytes' => (int) filesize($pdfs[0]),
            'payload' => [
                'title' => $title,
                'language' => 'uz',
                'book_type' => $type,
                'access_level' => $accessLevel,
                'subject_id' => $subjectId,
                'grade_ids' => $gradeIds,
                'authors' => $authors,
                'publisher' => $decoded['publisher'] ?? '',
                'publish_year' => $decoded['publishYear'] ?? '',
                'isbn' => $isbn,
                'description' => $description,
                'sort_order' => 0,
                // The folder's own record of where the file came from. Owner decision
                // 2026-12-06 drops the rights question, not the record: without one of
                // these two columns `publish()` refuses the row outright.
                'source_url' => (string) ($decoded['pdfUrl'] ?? ''),
                'import_reference' => basename($folder),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $subject
     */
    private function subjectId(array $subject, string $title): ?int
    {
        $code = trim((string) ($subject['code'] ?? ''));

        if ($code !== '') {
            $byCode = EducationSubject::query()->where('code', $code)->first()
                ?? EducationSubject::query()->whereRaw('lower(code) = ?', [strtolower($code)])->first();

            if ($byCode instanceof EducationSubject) {
                return (int) $byCode->getKey();
            }
        }

        if (strtoupper($code) === 'OTHER') {
            $fromTitle = $this->subjectFromTitle($title);

            if ($fromTitle !== null) {
                return $fromTitle;
            }
        }

        $name = trim((string) ($subject['nameUz'] ?? ''));

        if ($name === '') {
            return null;
        }

        $byName = EducationSubject::query()->where('name', $name)->get();

        if ($byName->count() !== 1) {
            return null;
        }

        return (int) $byName->first()->getKey();
    }

    private function subjectFromTitle(string $title): ?int
    {
        $foldedTitle = $this->fold($title);
        $best = null;
        $bestLength = 0;
        $tie = false;

        foreach (EducationSubject::query()->get(['id', 'name']) as $row) {
            $name = $this->fold((string) $row->name);

            if ($name === '' || ($foldedTitle !== $name && ! str_starts_with($foldedTitle, $name.' '))) {
                continue;
            }

            $length = mb_strlen($name);

            if ($length > $bestLength) {
                $best = $row;
                $bestLength = $length;
                $tie = false;
            } elseif ($length === $bestLength) {
                $tie = true;
            }
        }

        if (! $best instanceof EducationSubject || $tie) {
            return null;
        }

        return (int) $best->getKey();
    }

    private function fold(string $value): string
    {
        return mb_strtolower(str_replace(["\u{2018}", "\u{2019}", "\u{02BC}", "\u{02BB}", '`', '´'], "'", $value));
    }

    private function isbn(mixed $value): string
    {
        $isbn = trim((string) $value);
        $isbn = preg_replace('/^isbn[\s:]*/iu', '', $isbn) ?? $isbn;

        return preg_replace('/\s+/u', '', $isbn) ?? $isbn;
    }

    /**
     * @return list<string>
     */
    private function pdfs(string $folder): array
    {
        $pdfs = [];

        foreach (scandir($folder) ?: [] as $name) {
            if (str_ends_with(strtolower($name), '.pdf')) {
                $pdfs[] = $folder.DIRECTORY_SEPARATOR.$name;
            }
        }

        sort($pdfs);

        return $pdfs;
    }

    private function cover(string $folder): ?string
    {
        $found = [];

        foreach (scandir($folder) ?: [] as $name) {
            $found[strtolower($name)] = $folder.DIRECTORY_SEPARATOR.$name;
        }

        foreach (['cover.jpg', 'cover.jpeg', 'cover.png', 'cover.webp', 'thumb.jpg', 'thumb.png', 'thumb.webp'] as $name) {
            if (isset($found[$name]) && is_file($found[$name])) {
                return $found[$name];
            }
        }

        $fallback = null;
        $largest = -1;

        foreach (scandir($folder) ?: [] as $name) {
            if (! preg_match('/^thumb_[a-z]+\.(jpe?g|png|webp)$/i', $name)) {
                continue;
            }

            $path = $folder.DIRECTORY_SEPARATOR.$name;
            $bytes = (int) filesize($path);

            if ($bytes > $largest) {
                $largest = $bytes;
                $fallback = $path;
            }
        }

        return $fallback;
    }

    /**
     * @return array{0: UploadedFile, 1: string}
     */
    private function uploadFrom(string $source, string $originalName): array
    {
        $temp = tempnam(sys_get_temp_dir(), 'library-dir-');

        if ($temp === false || ! copy($source, $temp)) {
            throw new LibraryRefused('library_import_file');
        }

        $mime = mime_content_type($temp);

        return [new UploadedFile(
            $temp,
            basename($originalName),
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
