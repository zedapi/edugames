<?php

namespace App\Services\Reading;

use App\Models\MediaAsset;
use App\Models\ReadingPassage;
use App\Models\ReadingProbe;
use App\Models\User;
use App\Services\Media\ImageUploadService;
use App\Services\Media\MediaUploadService;
use App\Support\MediaAssetReferences;
use App\Support\UploadPolicy;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ReadingPassageService
{
    public const COVER_IMAGE_KIND = 'reading-passage-cover';

    public const SCOPE_PUBLIC = 'public';

    public const SCOPE_MINE = 'me';

    public function __construct(
        private readonly ImageUploadService $imageUploads,
        private readonly MediaUploadService $mediaUploads,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(?User $owner, array $data): ReadingPassage
    {
        $body = ReadingPassageText::normalize((string) ($data['body'] ?? ''));
        $language = $this->language($data['language'] ?? null);

        return DB::transaction(function () use ($owner, $data, $body, $language): ReadingPassage {
            $cover = $owner instanceof User ? $this->storeCover($owner, $data['cover_image'] ?? null) : null;

            return ReadingPassage::query()->create([
                'public_id' => (string) Str::uuid(),
                'user_id' => $owner?->getKey(),
                'title' => trim((string) ($data['title'] ?? '')),
                'language' => $language,
                'grade_label' => $this->gradeLabel($data['grade_label'] ?? null),
                'body' => $body,
                'syllable_split' => $this->syllableSplit($data['syllable_split'] ?? null, $language),
                'word_count' => ReadingPassageText::wordCount($body),
                'visibility' => $this->visibility($data['visibility'] ?? null),
                'source' => ($data['source'] ?? null) === ReadingPassage::SOURCE_AI
                    ? ReadingPassage::SOURCE_AI
                    : ReadingPassage::SOURCE_MANUAL,
                'cover_media_id' => $cover?->getKey(),
                'ai_material_attempt_id' => $data['ai_material_attempt_id'] ?? null,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(ReadingPassage $passage, User $owner, array $data): ReadingPassage
    {
        $body = ReadingPassageText::normalize((string) ($data['body'] ?? ''));
        $language = $this->language($data['language'] ?? null);

        return DB::transaction(function () use ($passage, $owner, $data, $body, $language): ReadingPassage {
            $previousCover = $passage->coverMedia;
            $cover = $this->storeCover($owner, $data['cover_image'] ?? null);
            $removeCover = filter_var($data['remove_cover_image'] ?? false, FILTER_VALIDATE_BOOLEAN);

            $passage->fill([
                'title' => trim((string) ($data['title'] ?? '')),
                'language' => $language,
                'grade_label' => $this->gradeLabel($data['grade_label'] ?? null),
                'body' => $body,
                'syllable_split' => $this->syllableSplit($data['syllable_split'] ?? null, $language),
                'word_count' => ReadingPassageText::wordCount($body),
                'visibility' => $this->visibility($data['visibility'] ?? null),
            ]);

            if ($cover instanceof MediaAsset) {
                $passage->cover_media_id = $cover->getKey();
            } elseif ($removeCover) {
                $passage->cover_media_id = null;
            }

            $passage->save();

            if ($previousCover instanceof MediaAsset
                && (int) $previousCover->getKey() !== (int) ($passage->cover_media_id ?? 0)) {
                $this->discardCover($previousCover);
            }

            return $passage->fresh(['coverMedia']) ?? $passage;
        });
    }

    public function delete(ReadingPassage $passage): void
    {
        $passage->delete();
    }

    /**
     * The one definition of what each hub tab lists.
     *
     * @return \Illuminate\Database\Eloquent\Builder<ReadingPassage>
     */
    private function scoped(?User $user, string $scope)
    {
        $mine = $scope === self::SCOPE_MINE && $user instanceof User;

        return ReadingPassage::query()->when(
            $mine,
            fn ($builder) => $builder->where('user_id', $user->getKey()),
            fn ($builder) => $builder->where('visibility', ReadingPassage::VISIBILITY_PUBLIC),
        );
    }

    /**
     * @return LengthAwarePaginator<int, ReadingPassage>
     */
    public function catalogue(
        ?User $user,
        ?string $language,
        ?string $search,
        ?string $grade = null,
        int $perPage = 24,
        string $scope = self::SCOPE_PUBLIC,
    ): LengthAwarePaginator {
        $query = $this->scoped($user, $scope)
            ->with('coverMedia')
            ->latest('created_at');

        if (is_string($language) && $language !== '' && array_key_exists($language, (array) config('content_languages', []))) {
            $query->where('language', $language);
        }

        if (is_string($grade) && trim($grade) !== '') {
            $query->where('grade_label', trim($grade));
        }

        if (is_string($search) && trim($search) !== '') {
            $term = '%'.str_replace(['%', '_'], ['\%', '\_'], trim($search)).'%';
            $query->where('title', 'like', $term);
        }

        return $query->paginate($perPage)->withQueryString();
    }

    /**
     * @return list<string>
     */
    public function gradeLabels(?User $user, string $scope = self::SCOPE_PUBLIC): array
    {
        // Scoped to the tab being rendered, so the lookup reads one side of the table
        // instead of an OR across both.
        return $this->scoped($user, $scope)
            ->whereNotNull('grade_label')
            ->distinct()
            ->orderBy('grade_label')
            ->pluck('grade_label')
            ->map(static fn ($label): string => (string) $label)
            ->all();
    }

    /**
     * @return LengthAwarePaginator<int, ReadingProbe>
     */
    public function history(User $user, int $perPage = 20): LengthAwarePaginator
    {
        return ReadingProbe::query()
            ->with('passage')
            ->where('user_id', $user->getKey())
            ->latest('submitted_at')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * @param  array{marks: list<array{index: int, state: string, label: string|null}>, words_read: int, errors_count: int, correct_count: int, elapsed_seconds: int, wcpm: int, accuracy: int}  $score
     */
    public function storeProbe(
        ReadingPassage $passage,
        User $user,
        array $score,
        int $startedAtTimestamp,
        ?string $readerName = null,
    ): ReadingProbe {
        $reader = trim((string) $readerName);

        return ReadingProbe::query()->create([
            'reader_name' => $reader === '' ? null : mb_substr($reader, 0, 80),
            'public_id' => (string) Str::uuid(),
            'reading_passage_id' => $passage->getKey(),
            'user_id' => $user->getKey(),
            'words_read' => $score['words_read'],
            'errors_count' => $score['errors_count'],
            'correct_count' => $score['correct_count'],
            'elapsed_seconds' => $score['elapsed_seconds'],
            'wcpm' => $score['wcpm'],
            'accuracy' => $score['accuracy'],
            'marks' => $score['marks'],
            'started_at' => now()->setTimestamp($startedAtTimestamp),
            'submitted_at' => now(),
        ]);
    }

    public function cardImageUrl(ReadingPassage $passage, string $locale): string
    {
        return $this->coverUrl($passage, $locale) ?? self::catalogImageUrl();
    }

    public static function catalogImageUrl(): string
    {
        return asset((string) config('games.catalog.speed_reading.image', 'images/games/speed-reading.webp'));
    }

    public function coverUrl(ReadingPassage $passage, string $locale): ?string
    {
        if ($passage->cover_media_id === null) {
            return null;
        }

        try {
            return route('games.speed-reading.cover-image', [
                'locale' => $locale,
                'passage' => $passage->public_id,
            ], false);
        } catch (\Throwable) {
            return null;
        }
    }

    private function storeCover(User $owner, mixed $file): ?MediaAsset
    {
        if (! $file instanceof UploadedFile) {
            return null;
        }

        return $this->discardOnRollBack($this->imageUploads->storeUploadedImage(
            refuseUnusable: true,
            user: $owner,
            file: $file,
            kind: self::COVER_IMAGE_KIND,
            visibility: 'public',
            localStore: function (array $image) use ($owner): MediaAsset {
                $path = sprintf('reading/covers/%s.%s', (string) Str::uuid(), $image['extension']);

                if (! Storage::disk('local')->put($path, $image['binary'])) {
                    throw new \RuntimeException('Reading passage cover upload failed.');
                }

                return MediaAsset::query()->create([
                    'user_id' => $owner->getKey(),
                    'disk' => 'local',
                    'path' => $path,
                    'original_name' => $image['original_name'],
                    'mime_type' => $image['mime_type'],
                    'size_bytes' => $image['size_bytes'],
                    'kind' => self::COVER_IMAGE_KIND,
                    'metadata' => $image['metadata'],
                ]);
            },
        ));
    }

    private function discardOnRollBack(MediaAsset $asset): MediaAsset
    {
        DB::afterRollBack(function () use ($asset): void {
            try {
                $this->mediaUploads->deleteAssetFile($asset);
            } catch (\Throwable $exception) {
                report($exception);
            }
        });

        return $asset;
    }

    private function discardCover(MediaAsset $asset): void
    {
        try {
            MediaAssetReferences::purge($asset, fn (MediaAsset $row) => $this->mediaUploads->deleteAssetFile($row));
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    private function visibility(mixed $value): string
    {
        return $value === ReadingPassage::VISIBILITY_PUBLIC
            ? ReadingPassage::VISIBILITY_PUBLIC
            : ReadingPassage::VISIBILITY_PRIVATE;
    }

    private function syllableSplit(mixed $value, string $language): bool
    {
        return UzbekSyllableSplitter::supports($language)
            && filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    private function language(mixed $value): string
    {
        $language = is_string($value) ? trim($value) : '';

        return array_key_exists($language, (array) config('content_languages', []))
            ? $language
            : (string) config('app.locale', 'uz');
    }

    private function gradeLabel(mixed $value): ?string
    {
        $label = is_string($value) ? trim($value) : '';

        return $label === '' ? null : mb_substr($label, 0, 32);
    }

    /**
     * @return array<int, mixed>
     */
    public static function coverImageRules(): array
    {
        return UploadPolicy::imageRules(
            maxKb: (int) config('games.cover.max_kb', UploadPolicy::DEFAULT_IMAGE_MAX_KB),
            mimetypes: (array) config('games.cover.mimetypes', []),
            maxWidth: (int) config('games.cover.max_width', 4096),
            maxHeight: (int) config('games.cover.max_height', 4096),
        );
    }
}
