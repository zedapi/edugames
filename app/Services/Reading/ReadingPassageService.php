<?php

namespace App\Services\Reading;

use App\Jobs\DeleteSpeechRecording;
use App\Models\EducationGrade;
use App\Models\MediaAsset;
use App\Models\ReadingPassage;
use App\Models\ReadingProbe;
use App\Models\ReadingProbeTranscript;
use App\Models\User;
use App\Services\Media\ImageUploadService;
use App\Services\Media\MediaUploadService;
use App\Support\MediaAssetReferences;
use App\Support\UploadPolicy;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class ReadingPassageService
{
    public const COVER_IMAGE_KIND = 'reading-passage-cover';

    public const SCOPE_PUBLIC = 'public';

    public const SCOPE_MINE = 'me';

    public const CORRECTION_MINUTES = 30;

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
        $grade = $this->resolveGrade($data);

        return DB::transaction(function () use ($owner, $data, $body, $language, $grade): ReadingPassage {
            $cover = $owner instanceof User ? $this->storeCover($owner, $data['cover_image'] ?? null) : null;

            return ReadingPassage::query()->create([
                'public_id' => (string) Str::uuid(),
                'user_id' => $owner?->getKey(),
                'title' => trim((string) ($data['title'] ?? '')),
                'language' => $language,
                'grade_label' => $this->gradeLabelFor($grade, $data['grade_label'] ?? null),
                'grade_id' => $grade?->getKey(),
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
        $grade = $this->resolveGrade($data);
        $this->refuseStaleSave(ReadingPassage::query()->whereKey($passage->getKey())->firstOrFail(), $data);
        $previousCover = null;
        $cover = $this->storeCover($owner, $data['cover_image'] ?? null);

        $write = function () use ($passage, $data, $body, $language, $grade, $cover, &$previousCover): void {
            $this->reloadLocked($passage);
            $this->refuseStaleSave($passage, $data);
            $previousCover = $passage->coverMedia;
            $removeCover = filter_var($data['remove_cover_image'] ?? false, FILTER_VALIDATE_BOOLEAN);

            $passage->fill([
                'title' => trim((string) ($data['title'] ?? '')),
                'language' => $language,
                // A write that names no grade at all leaves the stored label alone: the form
                // always submits the picker, so only a partial write reaches this branch, and
                // a free-text label no grade resolves is the teacher's own and is not theirs
                // to lose to an unrelated edit.
                'grade_label' => array_key_exists('grade_id', $data) || array_key_exists('grade_label', $data)
                    ? $this->gradeLabelFor($grade, $data['grade_label'] ?? null)
                    : $passage->grade_label,
                'grade_id' => $grade?->getKey(),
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
        };

        try {
            DB::transaction($write);
        } catch (Throwable $exception) {
            $this->discardCover($cover);

            throw $exception;
        }

        if ((int) $previousCover?->getKey() !== (int) $passage->cover_media_id) {
            $this->discardCover($previousCover);
        }

        return $passage->fresh(['coverMedia']) ?? $passage;
    }

    private function reloadLocked(ReadingPassage $passage): void
    {
        $stored = ReadingPassage::query()->whereKey($passage->getKey())->lockForUpdate()->firstOrFail();
        $passage->setRawAttributes($stored->getAttributes(), true)->unsetRelations();
    }

    public function revision(ReadingPassage $passage): string
    {
        return hash_hmac(
            'sha256',
            'reading-passage-revision|'.json_encode([
                (string) $passage->title,
                (string) $passage->body,
                (string) $passage->language,
                (int) $passage->grade_id,
                (string) $passage->grade_label,
                (bool) $passage->syllable_split,
                (string) $passage->visibility,
                (int) $passage->cover_media_id,
            ], JSON_THROW_ON_ERROR),
            (string) config('app.key'),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function refuseStaleSave(ReadingPassage $passage, array $data): void
    {
        if (hash_equals($this->revision($passage), (string) ($data['revision'] ?? ''))) {
            return;
        }

        throw ValidationException::withMessages([
            'revision' => __('games.changed.passage'),
            ...(($data['cover_image'] ?? null) instanceof UploadedFile ? ['cover_image' => __('games.changed.picture')] : []),
        ]);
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
            fn ($builder) => $builder->publiclyVisible(),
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
        // The card prints the author and the verified badge, and
        // Model::preventLazyLoading is on outside production, so the owner and the
        // profile are loaded with the page rather than discovered per card.
        $query = $this->scoped($user, $scope)
            ->with(['coverMedia', 'grade', 'owner:id,name,is_verified', 'owner.profile:id,user_id,display_name'])
            ->latest('created_at');

        if (is_string($language) && $language !== '' && array_key_exists($language, (array) config('content_languages', []))) {
            $query->where('language', $language);
        }

        if (is_string($grade) && trim($grade) !== '') {
            $number = trim($grade);

            // A numeric value is a grade row id, as it is on the nine hubs sharing the
            // picker: one meaning, so a link copied between them resolves to the grade it
            // names. A bookmarked link still carries the free-text label this filter used
            // before the grade vocabulary landed, so both forms resolve.
            if (ctype_digit($number)) {
                $query->where('grade_id', $this->boundGradeKey((int) $number) ?? 0);
            } else {
                $query->where('grade_label', $number);
            }
        }

        if (is_string($search) && trim($search) !== '') {
            $term = '%'.str_replace(['%', '_'], ['\%', '\_'], trim($search)).'%';
            $query->where('title', 'like', $term);
        }

        return $query->paginate($perPage)->withQueryString();
    }

    /**
     * The grades the rendered tab actually holds, as the hub filter's options: the value
     * is the grade number the public `grade` parameter carries, never the row id.
     *
     * @return list<array{id: string, name: string}>
     */
    public function gradeOptions(
        ?User $user,
        ?string $language = null,
        string $scope = self::SCOPE_PUBLIC,
        ?string $locale = null,
        ?string $applied = null,
    ): array {
        // Scoped to the tab being rendered, so the lookup reads one side of the table
        // instead of an OR across both.
        $query = $this->scoped($user, $scope)->whereNotNull('grade_id');

        if (is_string($language) && $language !== '' && array_key_exists($language, (array) config('content_languages', []))) {
            $query->where('language', $language);
        }

        $gradeIds = $query->distinct()->pluck('grade_id')->map(static fn ($id): int => (int) $id)->all();

        // An applied grade the new language does not hold stays in the list, or the
        // picker would read "All grades" while the hidden input still filters by it.
        if (is_string($applied) && ctype_digit($applied)) {
            $appliedKey = $this->boundGradeKey((int) $applied);

            if ($appliedKey !== null) {
                $gradeIds[] = $appliedKey;
            }
        }

        if ($gradeIds === []) {
            return [];
        }

        return EducationGrade::query()
            ->whereIn('id', $gradeIds)
            ->whereNotNull('number')
            ->orderBy('number')
            ->get()
            ->map(static fn (EducationGrade $grade): array => [
                'id' => (string) $grade->getKey(),
                'name' => $grade->localizedName($locale),
            ])
            ->all();
    }

    /**
     * Every grade a passage may be filed under: the twelve rows of the bound vocabulary,
     * `0-sinf` included (O-409).
     *
     * @return list<array{id: int, number: int, name: string}>
     */
    public function gradeVocabulary(?string $locale = null): array
    {
        return EducationGrade::query()
            ->whereNotNull('number')
            ->orderBy('number')
            ->get()
            ->map(static fn (EducationGrade $grade): array => [
                'id' => (int) $grade->getKey(),
                'number' => (int) $grade->number,
                'name' => $grade->localizedName($locale),
            ])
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

    public function deleteProbe(User $user, string $publicId): void
    {
        $probe = ReadingProbe::query()
            ->where('public_id', $publicId)
            ->where('user_id', $user->getKey())
            ->firstOrFail();
        $requestId = $this->requestId($probe->speech_request_id);

        $probe->delete();

        if ($requestId === null || ! DeleteSpeechRecording::configured()) {
            return;
        }

        try {
            DeleteSpeechRecording::dispatch($requestId);
        } catch (Throwable $exception) {
            Log::error('speech.record_delete_not_completed', [
                'request_id' => $requestId,
                'exception' => $exception::class,
            ]);
        }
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
        string $markingMode = ReadingProbeSession::MODE_TAP,
        ?string $transcript = null,
        ?string $speechRequestId = null,
    ): ReadingProbe {
        $reader = trim((string) $readerName);
        $mode = ReadingProbeSession::mode($markingMode);

        $probe = ReadingProbe::query()->create([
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
            'marking_mode' => $mode,
            'speech_request_id' => $mode === ReadingProbeSession::MODE_READ_ALOUD
                ? $this->requestId($speechRequestId)
                : null,
            'started_at' => now()->setTimestamp($startedAtTimestamp),
            'submitted_at' => now(),
        ]);

        $this->storeTranscript($probe, $mode, $transcript);

        return $probe;
    }

    /**
     * The service mints uuid4().hex, lowercase, which is the shape the form request also
     * enforces. A value of any other shape joins to no archived recording, so it is treated
     * as absent and the stored mode falls back to tap rather than carrying a
     * plausible-looking key nothing can resolve.
     */
    private function requestId(?string $requestId): ?string
    {
        $value = trim((string) $requestId);

        return preg_match('/^[0-9a-f]{32}$/', $value) === 1 ? $value : null;
    }

    public function isProbeCorrectable(ReadingProbe $probe): bool
    {
        return $probe->submitted_at->greaterThanOrEqualTo(now()->subMinutes(self::CORRECTION_MINUTES));
    }

    /**
     * Only what the marks decide is rewritten: the time, the start, the reader and the
     * mode stay the facts the reading itself produced.
     *
     * @param  array<string, mixed>  $score
     */
    public function correctProbe(ReadingProbe $probe, array $score): void
    {
        $probe->fill([
            'marks' => $score['marks'],
            'words_read' => $score['words_read'],
            'errors_count' => $score['errors_count'],
            'correct_count' => $score['correct_count'],
            'wcpm' => $score['wcpm'],
            'accuracy' => $score['accuracy'],
        ]);

        // Every column, changed or not: a save of the changed ones only would leave the
        // counts of another correction made at the same moment beside these marks. The start
        // is written as it was: a host may move an unnamed first timestamp to now.
        $probe->newQuery()->whereKey($probe->getKey())->update(Arr::only($probe->getAttributes(), [
            'marks', 'words_read', 'errors_count', 'correct_count', 'wcpm', 'accuracy', 'started_at',
        ]));
        $probe->syncOriginal();
    }

    /**
     * The score is already committed. A transcript that cannot be written is logged
     * without its text and costs the reading nothing.
     */
    private function storeTranscript(ReadingProbe $probe, string $mode, ?string $transcript): void
    {
        $text = trim((string) $transcript);

        if ($mode !== ReadingProbeSession::MODE_READ_ALOUD || $text === '') {
            return;
        }

        try {
            ReadingProbeTranscript::query()->create([
                'reading_probe_id' => $probe->getKey(),
                'text' => $text,
            ]);
        } catch (Throwable $exception) {
            // Never getMessage(): QueryException::formatMessage() interpolates the bindings
            // into the message, so a failed insert would write the whole transcript into a
            // log the prune cannot reach.
            Log::warning('reading.transcript_write_failed', [
                'probe_id' => $probe->getKey(),
                'exception' => $exception::class,
                'code' => $exception->getCode(),
            ]);
        }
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

    private function discardCover(?MediaAsset $asset): void
    {
        if ($asset === null) {
            return;
        }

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

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveGrade(array $data): ?EducationGrade
    {
        $gradeId = $data['grade_id'] ?? null;

        if (is_numeric($gradeId) && (int) $gradeId > 0) {
            return EducationGrade::query()->find((int) $gradeId);
        }

        $label = is_string($data['grade_label'] ?? null) ? trim((string) $data['grade_label']) : '';

        if ($label === '' || preg_match('/\d+/', $label, $match) !== 1) {
            return null;
        }

        return $this->gradeByNumber((int) $match[0]);
    }

    private function boundGradeKey(int $key): ?int
    {
        $grade = EducationGrade::query()
            ->where('id', $key)
            ->whereNotNull('number')
            ->first();

        return $grade instanceof EducationGrade ? (int) $grade->getKey() : null;
    }

    private function gradeByNumber(int $number): ?EducationGrade
    {
        if ($number < 0 || $number > 11) {
            return null;
        }

        return EducationGrade::query()->where('number', $number)->orderBy('id')->first();
    }

    private function gradeLabelFor(?EducationGrade $grade, mixed $value): ?string
    {
        if ($grade instanceof EducationGrade) {
            return mb_substr((string) $grade->name, 0, 32);
        }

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
