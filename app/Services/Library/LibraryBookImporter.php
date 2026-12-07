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
use App\Services\Media\CdnMediaClient;
use App\Services\Media\CdnMediaRefused;
use App\Support\CdnUploadPacer;
use App\Support\SafeExternalFailure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class LibraryBookImporter
{
    private const HEADERS = [
        'file',
        'title',
        'language',
        'book_type',
        'subject',
        'grades',
        'authors',
        'publisher',
        'publish_year',
        'isbn',
        'access_level',
        'source_url',
        'rights_note',
        'sort_order',
    ];

    private ?CdnUploadPacer $pacer = null;

    public function __construct(
        private readonly LibraryBookManagementService $books,
        private readonly CdnMediaClient $cdn,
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
        string $sheet,
        bool $apply,
        bool $continueOnError,
        ?int $limit,
    ): array {
        $parsed = $this->parseSheet($sheet);

        if (isset($parsed['missing'])) {
            return [
                'lines' => ['missing_column '.$parsed['missing']],
                'failed' => 1,
                'aborted' => true,
            ];
        }

        $lines = $parsed['unknown'];
        $failed = 0;
        $aborted = false;
        $createdIds = [];
        $seen = 0;

        foreach ($parsed['rows'] as $row) {
            if ($limit !== null && $seen >= $limit) {
                break;
            }

            $seen++;
            $number = $row['number'];
            $reason = $this->refusal($directory, $row['cells']);

            if ($reason !== null) {
                $failed++;
                $lines[] = 'row '.$number.' refused '.$reason;

                if (! $continueOnError && $apply) {
                    $aborted = true;

                    break;
                }

                continue;
            }

            if (! $apply) {
                $lines[] = 'row '.$number.' valid';

                continue;
            }

            $cells = $row['cells'];
            $existing = LibraryBook::withTrashed()
                ->where('language', strtolower(trim($cells['language'])))
                ->where('import_reference', $cells['file'])
                ->first();

            if ($existing instanceof LibraryBook) {
                $path = $this->filePath($directory, $cells['file']);
                $size = $path !== null ? (int) filesize($path) : 0;
                $media = $existing->pdfMedia;
                $stored = $media instanceof MediaAsset ? $media->size_bytes : 0;

                if ($path !== null && $stored !== $size) {
                    $lines[] = 'row '.$number.' file_changed';
                }

                try {
                    $this->books->update($operator, $existing, $this->payload($cells));
                    $lines[] = 'row '.$number.' updated';
                } catch (Throwable $exception) {
                    $failed++;
                    $lines[] = 'row '.$number.' refused '.SafeExternalFailure::label($exception);
                }

                continue;
            }

            $this->pace($operator);
            $temp = null;
            $coverTemp = null;

            try {
                [$upload, $temp] = $this->uploadFrom($this->filePath($directory, $cells['file']), $cells['file']);
                $cover = $this->optionalCover($directory, $cells);
                $coverTemp = $cover['temp'];
                $book = $this->books->create(
                    $operator,
                    $this->payload($cells),
                    $upload,
                    $cover['file'],
                );
                $createdIds[] = (int) $book->getKey();
                $lines[] = 'row '.$number.' created';

                if ($cover['file'] === null) {
                    $rendered = $this->renderCover($operator, $book->fresh());

                    if (! $rendered) {
                        $lines[] = 'row '.$number.' cover_skipped';
                    }
                }
            } catch (CdnMediaRefused|ValidationException|UnusableMediaException|RuntimeException $exception) {
                $failed++;
                $lines[] = 'row '.$number.' refused '.SafeExternalFailure::label($exception);

                if (! $continueOnError) {
                    $aborted = true;

                    break;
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

        if ($apply && $createdIds !== []) {
            $pending = 0;
            $unreadable = 0;
            $ready = 0;

            foreach ($createdIds as $id) {
                $book = LibraryBook::query()->find($id);

                if (! $book instanceof LibraryBook) {
                    continue;
                }

                if ($book->pages_count === null) {
                    $status = $this->books->backfillPageCount($book->fresh(), true);
                    $book = $book->fresh();

                    if ($status === 'pending') {
                        $pending++;
                    }

                    if ($status === 'unreadable') {
                        $unreadable++;
                    }
                }

                if ($book instanceof LibraryBook && $book->pages_count !== null && ($book->source_url || $book->rights_note)) {
                    $ready++;
                }
            }

            $lines[] = 'pages_pending='.$pending;
            $lines[] = 'pages_unreadable='.$unreadable;
            $lines[] = 'ready_to_publish='.$ready;
        }

        return ['lines' => $lines, 'failed' => $failed, 'aborted' => $aborted];
    }

    /**
     * @return array{missing?: string, unknown: list<string>, rows: list<array{number: int, cells: array<string, string>}>}
     */
    private function parseSheet(string $sheet): array
    {
        $handle = fopen($sheet, 'rb');

        if ($handle === false) {
            return ['missing' => 'sheet', 'unknown' => [], 'rows' => []];
        }

        $header = fgetcsv($handle);

        if (! is_array($header)) {
            fclose($handle);

            return ['missing' => 'file', 'unknown' => [], 'rows' => []];
        }

        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]) ?? (string) $header[0];
        $names = array_map(static fn (mixed $name): string => trim((string) $name), $header);

        foreach (self::HEADERS as $required) {
            if (! in_array($required, $names, true)) {
                fclose($handle);

                return ['missing' => $required, 'unknown' => [], 'rows' => []];
            }
        }

        $unknown = [];

        foreach ($names as $name) {
            if ($name !== '' && $name !== 'cover' && ! in_array($name, self::HEADERS, true)) {
                $unknown[] = 'unknown_column '.$name;
            }
        }

        $rows = [];
        $number = 1;

        while (($data = fgetcsv($handle)) !== false) {
            $number++;

            if ($data === [null]) {
                continue;
            }

            $cells = [];

            foreach ($names as $index => $name) {
                if ($name === '') {
                    continue;
                }

                $cells[$name] = trim((string) ($data[$index] ?? ''));
            }

            $rows[] = ['number' => $number, 'cells' => $cells];
        }

        fclose($handle);

        return ['unknown' => $unknown, 'rows' => $rows];
    }

    /**
     * @param  array<string, string>  $cells
     */
    private function refusal(string $directory, array $cells): ?string
    {
        $path = $this->filePath($directory, $cells['file'] ?? '');

        if ($path === null) {
            return 'file';
        }

        $ceiling = max(1, (int) config('edugames.library.pdf_max_kb', 51200)) * 1024;

        if ((int) filesize($path) > $ceiling) {
            return 'file_size';
        }

        $mime = mime_content_type($path);
        $head = (string) file_get_contents($path, false, null, 0, 5);

        if ($head !== '%PDF-' && ! in_array($mime, ['application/pdf', 'application/x-pdf'], true)) {
            return 'file';
        }

        if (trim($cells['title'] ?? '') === '') {
            return 'title';
        }

        $language = strtolower(trim($cells['language'] ?? ''));

        if ($language === '' || ! in_array($language, array_keys((array) config('content_languages', [])), true)) {
            return 'language';
        }

        if (LibraryBookType::tryNormalize($cells['book_type'] ?? '') === null) {
            return 'book_type';
        }

        $access = trim($cells['access_level'] ?? '');

        if ($access !== 'free' && $access !== 'paid') {
            return 'access_level';
        }

        if (trim($cells['source_url'] ?? '') === '' && trim($cells['rights_note'] ?? '') === '') {
            return 'provenance';
        }

        if (trim($cells['cover'] ?? '') !== '' && $this->filePath($directory, $cells['cover']) === null) {
            return 'cover';
        }

        if ($this->subjectId($cells['subject'] ?? '') === null) {
            return 'subject '.trim((string) ($cells['subject'] ?? ''));
        }

        foreach ($this->gradeTokens($cells['grades'] ?? '') as $token) {
            if (EducationGrade::query()->where('number', (int) $token)->doesntExist() || ! ctype_digit($token)) {
                return 'grades '.$token;
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $cells
     * @return array<string, mixed>
     */
    private function payload(array $cells): array
    {
        return [
            'title' => trim($cells['title']),
            'language' => strtolower(trim($cells['language'])),
            'book_type' => LibraryBookType::tryNormalize($cells['book_type'])->value,
            'access_level' => trim($cells['access_level']),
            'subject_id' => $this->subjectId($cells['subject'] ?? ''),
            'grade_ids' => $this->gradeIds($cells['grades'] ?? ''),
            'authors' => $cells['authors'] ?? '',
            'publisher' => $cells['publisher'] ?? '',
            'publish_year' => $cells['publish_year'] ?? '',
            'isbn' => $cells['isbn'] ?? '',
            'source_url' => $cells['source_url'] ?? '',
            'rights_note' => $cells['rights_note'] ?? '',
            'sort_order' => $cells['sort_order'] ?? '0',
            'import_reference' => $cells['file'],
        ];
    }

    private function subjectId(string $value): ?int
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        $bySlug = EducationSubject::query()->where('slug', $value)->first();

        if ($bySlug instanceof EducationSubject) {
            return (int) $bySlug->getKey();
        }

        $byName = EducationSubject::query()->where('name', $value)->get();

        if ($byName->count() !== 1) {
            return null;
        }

        return (int) $byName->first()->getKey();
    }

    /**
     * @return list<string>
     */
    private function gradeTokens(string $grades): array
    {
        if (trim($grades) === '') {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (string $token): string => trim($token),
            explode(',', $grades),
        ), static fn (string $token): bool => $token !== ''));
    }

    /**
     * @return list<int>
     */
    private function gradeIds(string $grades): array
    {
        $ids = [];

        foreach ($this->gradeTokens($grades) as $token) {
            $grade = EducationGrade::query()->where('number', (int) $token)->first();

            if ($grade instanceof EducationGrade) {
                $ids[] = (int) $grade->getKey();
            }
        }

        return $ids;
    }

    private function filePath(string $directory, string $name): ?string
    {
        $name = trim($name);

        if ($name === '' || str_contains($name, '..') || str_starts_with($name, '/')) {
            return null;
        }

        $root = realpath($directory);
        $full = realpath($directory.DIRECTORY_SEPARATOR.$name);

        if ($root === false || $full === false || ! is_file($full)) {
            return null;
        }

        if ($full !== $root && ! str_starts_with($full, $root.DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $full;
    }

    /**
     * @return array{0: UploadedFile, 1: string}
     */
    private function uploadFrom(string $source, string $originalName): array
    {
        $temp = tempnam(sys_get_temp_dir(), 'library-import-');

        if ($temp === false || ! copy($source, $temp)) {
            throw new LibraryRefused('library_import_file');
        }

        $mime = mime_content_type($temp);

        return [new UploadedFile(
            $temp,
            basename($originalName),
            is_string($mime) ? $mime : 'application/pdf',
            UPLOAD_ERR_OK,
            true,
        ), $temp];
    }

    /**
     * @param  array<string, string>  $cells
     * @return array{file: ?UploadedFile, temp: ?string}
     */
    private function optionalCover(string $directory, array $cells): array
    {
        $name = trim($cells['cover'] ?? '');

        if ($name === '') {
            return ['file' => null, 'temp' => null];
        }

        $path = $this->filePath($directory, $name);

        if ($path === null) {
            return ['file' => null, 'temp' => null];
        }

        [$file, $temp] = $this->uploadFrom($path, $name);

        return ['file' => $file, 'temp' => $temp];
    }

    private function renderCover(User $operator, LibraryBook $book): bool
    {
        $asset = $book->pdfMedia;

        if ($asset === null) {
            return false;
        }

        try {
            $mint = $this->cdn->signedUrl($asset, $operator, 600, 300, 'pages');
        } catch (Throwable) {
            return false;
        }

        if (! is_string($mint) || $mint === '') {
            return false;
        }

        $page = $this->firstPageUrl($mint);

        if ($page === null) {
            return false;
        }

        try {
            $response = Http::timeout(20)->get($page);
        } catch (Throwable) {
            return false;
        }

        if (! $response->successful()) {
            return false;
        }

        $binary = $response->body();

        if ($binary === '') {
            return false;
        }

        $temp = tempnam(sys_get_temp_dir(), 'library-cover-');

        if ($temp === false) {
            return false;
        }

        try {
            file_put_contents($temp, $binary);
            $upload = new UploadedFile($temp, 'page-1.webp', 'image/webp', UPLOAD_ERR_OK, true);
            $this->books->update($operator, $book, [], null, $upload);
        } catch (Throwable) {
            return false;
        } finally {
            @unlink($temp);
        }

        return true;
    }

    private function firstPageUrl(string $mint): ?string
    {
        $query = (string) parse_url($mint, PHP_URL_QUERY);

        if ($query === '' || ! str_contains($query, 'sc=pages')) {
            return null;
        }

        $base = substr($mint, 0, -(strlen($query) + 1));

        return $base.'/p/1.webp?'.$query;
    }

    private function pace(User $operator): void
    {
        $pacer = $this->pacer ??= $this->cdn->enabled()
            ? CdnUploadPacer::fromConfig()
            : new CdnUploadPacer(0);

        $pacer->await((int) $operator->getKey());
    }
}
