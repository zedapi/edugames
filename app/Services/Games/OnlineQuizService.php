<?php

namespace App\Services\Games;

use App\Exceptions\PurgedMediaException;
use App\Models\MediaAsset;
use App\Models\OnlineQuizQuestion;
use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Media\CdnMediaRefused;
use App\Services\Media\ImageUploadService;
use App\Services\Media\MediaUploadService;
use App\Support\BannedAccounts;
use App\Support\Localization;
use App\Support\MediaAssetReferences;
use App\Support\MediaAssetUrl;
use App\Support\MediaIdentifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OnlineQuizService
{
    public const SUBJECTS_PER_PAGE = 24;

    /** Upper bound on the live-host subject picker payload. */
    public const CATALOG_LIMIT = 200;

    private const SUBJECT_CACHE_TTL_SECONDS = 120;

    private const SUBJECT_CACHE_VERSION = 'v3';

    public const DEFAULT_MIN_QUESTIONS = 5;

    private const QUESTION_IMAGE_KIND = 'online-quiz-question-image';

    private const ROOM_THEME_PRESETS = [
        'yellow' => [
            'background_color' => '#F6B90A',
            'accent_color' => '#4A2A00',
            'surface_color' => '#FFF1B8',
        ],
        'spring' => [
            'background_color' => '#A5DFC5',
            'accent_color' => '#1F4A4A',
            'surface_color' => '#FFF4F6',
        ],
        'ocean' => [
            'background_color' => '#118AB2',
            'accent_color' => '#E0FBFC',
            'surface_color' => '#D8F1FF',
        ],
        'berry' => [
            'background_color' => '#C43D7C',
            'accent_color' => '#FFE7A6',
            'surface_color' => '#FFF0F7',
        ],
        'midnight' => [
            'background_color' => '#FF7A59',
            'accent_color' => '#1E293B',
            'surface_color' => '#FFE6DE',
        ],
    ];

    public function __construct(
        private readonly OnlineGameService $onlineGames,
        private readonly MediaUploadService $mediaUploads,
        private readonly ImageUploadService $imageUploads,
        private readonly GameSetQuota $quota,
    ) {}

    public function minQuestions(): int
    {
        $configured = (int) config('games.online_quiz.min_questions', self::DEFAULT_MIN_QUESTIONS);

        return $configured > 0 ? $configured : self::DEFAULT_MIN_QUESTIONS;
    }

    public function defaultTimeLimit(): int
    {
        return 20;
    }

    public function defaultPoints(): int
    {
        return 1000;
    }

    public function themePresets(): array
    {
        return collect(self::ROOM_THEME_PRESETS)
            ->map(fn (array $preset, string $id): array => [
                'id' => $id,
                'background_color' => $preset['background_color'],
                'accent_color' => $preset['accent_color'],
                'surface_color' => $preset['surface_color'],
            ])
            ->values()
            ->all();
    }

    public function normalizeThemeConfig(array $theme = []): array
    {
        $requestedPreset = Str::lower(trim((string) ($theme['preset'] ?? 'yellow')));
        $preset = $requestedPreset === 'custom' || array_key_exists($requestedPreset, self::ROOM_THEME_PRESETS)
            ? $requestedPreset
            : 'yellow';
        $fallback = self::ROOM_THEME_PRESETS[$preset] ?? self::ROOM_THEME_PRESETS['yellow'];

        return [
            'preset' => $preset,
            'background_color' => $this->sanitizeHexColor($theme['background_color'] ?? null, $fallback['background_color']),
            'accent_color' => $this->sanitizeHexColor($theme['accent_color'] ?? null, $fallback['accent_color']),
            'surface_color' => $this->sanitizeHexColor($theme['surface_color'] ?? null, $fallback['surface_color']),
            'use_cover_image' => filter_var($theme['use_cover_image'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    public function avatarOptions(): array
    {
        return ['rocket', 'cat', 'fox', 'owl', 'robot', 'bolt', 'star', 'crown', 'brain', 'book'];
    }

    public function buildSocketToken(Request $request, ?User $user = null): string
    {
        return $this->onlineGames->buildSocketToken(
            $request,
            $user,
            tokenSecret: trim((string) config('edugames.online_quiz.token_secret', '')),
            audience: 'online-quiz',
            claims: ['min_questions' => $this->minQuestions()],
        );
    }

    /**
     * A grant the realtime server minted for one live room. It names a single subject and carries no
     * other capability, and the caller still proves the asset it is asked for belongs to that
     * subject, so a leaked grant reads that room's pictures and nothing else.
     */
    public function roomMediaGrantSubjectId(?string $grant): ?int
    {
        $secret = trim((string) config('edugames.online_quiz.token_secret', ''));
        $raw = trim((string) $grant);

        if ($secret === '' || $raw === '') {
            return null;
        }

        $parts = explode('.', $raw);

        if (count($parts) !== 2 || $parts[0] === '' || preg_match('/^[0-9a-f]{64}$/', $parts[1]) !== 1) {
            return null;
        }

        if (! hash_equals(hash_hmac('sha256', $parts[0], $secret), $parts[1])) {
            return null;
        }

        $json = base64_decode(strtr($parts[0], '-_', '+/'), true);
        $payload = is_string($json) ? json_decode($json, true) : null;

        if (! is_array($payload)) {
            return null;
        }

        $issuedAt = $payload['iat'] ?? null;
        $expiresAt = $payload['exp'] ?? null;
        $subjectId = $payload['subject'] ?? null;

        if (! is_int($issuedAt) || ! is_int($expiresAt) || ! is_int($subjectId) || $subjectId <= 0) {
            return null;
        }

        if (($payload['aud'] ?? null) !== 'online-quiz' || ($payload['purpose'] ?? null) !== 'room-media') {
            return null;
        }

        $now = now()->timestamp;
        $maxTtl = (int) config('edugames.online_quiz.media_grant_ttl_seconds', 10800);

        if ($issuedAt > $now + 60 || $expiresAt <= $now || $expiresAt <= $issuedAt || ($expiresAt - $issuedAt) > $maxTtl) {
            return null;
        }

        return $subjectId;
    }

    public function socketUrl(): string
    {
        $configured = rtrim(trim((string) config('edugames.online_quiz.socket_url', '')), '/');

        if ($configured !== '') {
            return $configured;
        }

        $host = trim((string) config('edugames.online_quiz.host', ''));
        $port = (int) config('edugames.online_quiz.port', 0);

        if ($host === '' || $port <= 0) {
            return '';
        }

        $scheme = trim((string) config('edugames.online_quiz.socket_scheme'))
            ?: (parse_url($this->onlineGames->appUrl(), PHP_URL_SCHEME) ?: 'http');

        $defaultPort = $scheme === 'https' ? 443 : 80;
        $suffix = $port === $defaultPort ? '' : ':'.$port;

        return sprintf('%s://%s%s', $scheme, $host, $suffix);
    }

    public function socketPath(): string
    {
        $path = trim((string) config('edugames.online_quiz.socket_path', '/socket.io-quiz'));

        if ($path === '') {
            return '/socket.io-quiz';
        }

        return str_starts_with($path, '/') ? $path : '/'.$path;
    }

    /**
     * Subjects for one hub panel, paginated so a large catalog is never
     * silently truncated. Both panels render in a single request, so each
     * passes its own page name to keep the two paginators independent.
     */
    public function paginateSubjectsForUser(User $user, array $filters, int $perPage, string $pageName): LengthAwarePaginator
    {
        $query = collect([
            'visibility' => $filters['visibility'] ?? GameContentService::VISIBILITY_PUBLIC,
            'grade' => (int) ($filters['grade'] ?? 0) > 0 ? (string) (int) $filters['grade'] : '',
            'subject' => $filters['subject'] ?? '',
            'language' => $filters['language'] ?? '',
            'q' => $filters['q'] ?? '',
            'status' => $filters['status'] ?? '',
        ])
            ->map(fn (mixed $value): string => is_scalar($value) ? trim((string) $value) : '')
            ->filter(fn (string $value): bool => $value !== '')
            ->all();

        return $this->subjectsQueryForFilters($user, $filters)
            ->paginate(max(1, $perPage), ['*'], $pageName)
            ->appends($query);
    }

    /**
     * @return array<int, array<int, int|string>>
     */
    public function subjectAvailabilityForHub(User $user, string $visibility): array
    {
        if ($visibility === GameContentService::VISIBILITY_PUBLIC) {
            return Cache::remember('online-quiz:hub-subject-availability:public'.app(BannedAccounts::class)->cacheSuffix(), 120, fn (): array => $this->buildSubjectAvailability($user, $visibility));
        }

        return $this->buildSubjectAvailability($user, $visibility);
    }

    /**
     * @return array<int, array<int, int|string>>
     */
    private function buildSubjectAvailability(User $user, string $visibility): array
    {
        $availability = [];

        $this->subjectScopeForHub(OnlineQuizSubject::query(), $user, $visibility)
            ->get(['grade_id', 'subject_id', 'config'])
            ->each(function (OnlineQuizSubject $subject) use (&$availability): void {
                $config = (array) $subject->config;
                $grades = collect([(int) $subject->grade_id])
                    ->merge(array_map('intval', (array) ($config['grade_ids'] ?? [])))
                    ->filter(fn (int $grade): bool => $grade > 0)
                    ->unique();
                $key = $subject->subject_id
                    ? (int) $subject->subject_id
                    : ((($config['subject_selection'] ?? null) === 'other') ? 'other' : null);

                if ($key === null) {
                    return;
                }

                foreach ($grades as $grade) {
                    $availability[$grade][(string) $key] = $key;
                }
            });

        return collect($availability)
            ->map(fn (array $subjects): array => array_values($subjects))
            ->all();
    }

    private function subjectsQueryForFilters(User $user, array $filters = []): Builder
    {
        $visibility = trim((string) ($filters['visibility'] ?? GameContentService::VISIBILITY_PUBLIC));
        $query = $this->subjectQueryForHub($user, $visibility);
        $search = trim((string) ($filters['q'] ?? ''));
        $gradeId = max(0, (int) ($filters['grade'] ?? 0));
        $subjectSelection = trim((string) ($filters['subject'] ?? ''));
        $language = Localization::normalize($filters['language'] ?? null) ?? '';
        $status = trim((string) ($filters['status'] ?? ''));
        $minimumQuestions = $this->minQuestions();

        return $query
            ->when($search !== '', function (Builder $builder) use ($search): void {
                $builder->where(function (Builder $nested) use ($search): void {
                    $nested
                        ->whereRaw("name LIKE ? ESCAPE '!'", [$this->containsPattern($search)])
                        ->orWhereRaw("description LIKE ? ESCAPE '!'", [$this->containsPattern($search)]);
                });
            })
            ->when($gradeId > 0, fn (Builder $builder) => $builder->where(function (Builder $nested) use ($gradeId): void {
                $nested
                    ->where('grade_id', $gradeId)
                    ->orWhereJsonContains('config->grade_ids', $gradeId)
                    ->orWhereJsonContains('config->grade_ids', (string) $gradeId);
            }))
            ->when($gradeId > 0 && $subjectSelection !== '', function (Builder $builder) use ($subjectSelection): void {
                if ($subjectSelection === 'other') {
                    $builder->where(function (Builder $nested): void {
                        $nested
                            ->whereNull('subject_id')
                            ->where('config->subject_selection', 'other');
                    });

                    return;
                }

                if (! ctype_digit($subjectSelection)) {
                    return;
                }

                $builder->where('subject_id', (int) $subjectSelection);
            })
            ->when($language !== '', fn (Builder $builder) => $builder->where('language', $language))
            ->when($status === 'ready', fn (Builder $builder) => $builder->whereHas('questions', self::playableQuestions(...), '>=', $minimumQuestions))
            ->when($status === 'draft', fn (Builder $builder) => $builder->whereHas('questions', self::playableQuestions(...), '<', $minimumQuestions))
            ->when(
                $visibility === GameContentService::VISIBILITY_PUBLIC,
                fn (Builder $builder) => $builder->orderByRaw('CASE WHEN user_id = ? THEN 0 ELSE 1 END', [(int) $user->getKey()])
            )
            ->latest('updated_at');
    }

    private function containsPattern(string $search): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
    }

    /**
     * Subjects a host can run live: their own (never truncated) followed by the
     * most recently updated public ones from other authors, bounded by
     * CATALOG_LIMIT so the picker payload stays sane. `$search` narrows the list
     * server-side, so a subject stays reachable once the public catalog grows
     * past the cap. `meta.truncated` reports when public entries were left out
     * rather than dropping them silently.
     *
     * @return array{data: array<int, array<string, mixed>>, meta: array{limit: int, truncated: bool}}
     */
    public function subjectCatalog(User $user, string $search = ''): array
    {
        $search = trim($search);

        if ($search !== '') {
            return $this->buildSubjectCatalog($user, $search);
        }

        return Cache::remember(
            $this->subjectCacheKey((int) $user->getKey()),
            self::SUBJECT_CACHE_TTL_SECONDS,
            fn (): array => $this->buildSubjectCatalog($user, ''),
        );
    }

    /**
     * @return array{data: array<int, array<string, mixed>>, meta: array{limit: int, truncated: bool}}
     */
    private function buildSubjectCatalog(User $user, string $search): array
    {
        $base = fn (): Builder => OnlineQuizSubject::query()
            ->withCount(self::playableQuestionCount())
            ->when($search !== '', fn (Builder $query) => $query->whereRaw("name LIKE ? ESCAPE '!'", [$this->containsPattern($search)]))
            ->latest('updated_at');

        // The host's own subjects are bounded by one account and must never be
        // pushed out of the picker by the shared public catalog.
        $own = $base()->where('user_id', $user->getKey())->get();

        $publicLimit = max(0, self::CATALOG_LIMIT - $own->count());
        $publicSubjects = $publicLimit > 0
            ? $base()
                ->publiclyVisible()
                ->where('user_id', '!=', $user->getKey())
                ->limit($publicLimit + 1)
                ->get()
            : collect();

        $truncated = $publicSubjects->count() > $publicLimit;

        return [
            'data' => $own
                ->concat($publicSubjects->take($publicLimit))
                ->map(fn (OnlineQuizSubject $subject): array => $this->mapCatalogSubject($subject))
                ->all(),
            'meta' => [
                'limit' => self::CATALOG_LIMIT,
                'truncated' => $truncated,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapCatalogSubject(OnlineQuizSubject $subject): array
    {
        $readiness = $this->readiness($subject, (int) ($subject->playable_questions_count ?? 0));

        return [
            'id' => (int) $subject->getKey(),
            'name' => (string) $subject->name,
            'description' => (string) ($subject->description ?? ''),
            'cover_url' => $subject->cover_url,
            'language' => (string) ($subject->language ?? Localization::defaultLocale()),
            'visibility' => (string) ($subject->visibility ?? GameContentService::VISIBILITY_PRIVATE),
            'question_count' => $readiness['question_count'],
            'minimum' => $readiness['minimum'],
            'can_play' => $readiness['can_play'],
            'updated_at' => optional($subject->updated_at)?->toIso8601String(),
        ];
    }

    public function readiness(OnlineQuizSubject $subject, ?int $questionCount = null): array
    {
        $count = $questionCount ?? self::playableQuestions($subject->questions()->getQuery())->count();
        $minimum = $this->minQuestions();

        return [
            'question_count' => max(0, (int) $count),
            'minimum' => $minimum,
            'can_play' => (int) $count >= $minimum,
        ];
    }

    public function ensureOwnership(User $user, OnlineQuizSubject $subject): void
    {
        abort_unless((int) $subject->user_id === (int) $user->getKey(), 403);
    }

    public function ensureSessionHost(User $user, int $roomId): void
    {
        $room = DB::table('online_quiz_rooms')->where('id', $roomId)->first(['host_user_id']);

        abort_if($room === null, 404);
        abort_unless((int) $room->host_user_id === (int) $user->getKey(), 403);
    }

    public function deleteHostedSession(User $user, int $roomId): void
    {
        DB::transaction(fn () => $this->deleteSessionResults(
            DB::table('online_quiz_rooms')->where('id', $roomId)->where('host_user_id', $user->getKey()),
        ));
    }

    public function createSubject(User $user, array $payload): OnlineQuizSubject
    {
        $subject = DB::transaction(function () use ($user, $payload): OnlineQuizSubject {
            [$subjectId, $configPatch] = $this->resolveSubjectSelection($payload);
            [$gradeId, $configPatch] = $this->resolveGradeSelection($payload, $configPatch);
            $configPatch = $this->resolveThemeConfig($payload, $configPatch);
            $coverMedia = $this->resolveCoverMedia($user, new OnlineQuizSubject, $payload);

            $subject = OnlineQuizSubject::query()->create([
                'user_id' => $user->getKey(),
                'name' => trim((string) $payload['name']),
                'slug' => $this->uniqueSlug($user, trim((string) $payload['name'])),
                'description' => $this->nullableText($payload['description'] ?? null),
                'grade_id' => $gradeId,
                'subject_id' => $subjectId,
                'cover_media_id' => $coverMedia?->getKey(),
                'language' => Localization::normalize($payload['language'] ?? null) ?? Localization::defaultLocale(),
                'visibility' => ($payload['visibility'] ?? null) === GameContentService::VISIBILITY_PUBLIC
                    ? GameContentService::VISIBILITY_PUBLIC
                    : GameContentService::VISIBILITY_PRIVATE,
                'config' => $configPatch,
                'is_active' => true,
            ]);

            $this->syncQuestions($subject, (array) ($payload['questions'] ?? []), $user);

            if ($subject->visibility === GameContentService::VISIBILITY_PUBLIC
                && $subject->questions()->count() < GameContentService::PUBLIC_MIN_ITEMS) {
                $subject->forceFill(['visibility' => GameContentService::VISIBILITY_PRIVATE])->save();
            }

            return $subject;
        });

        $this->flushSubjectCache($user);

        return $subject->fresh(['grade', 'subject', 'coverMedia', 'questions']);
    }

    public function updateSubject(OnlineQuizSubject $subject, array $payload): OnlineQuizSubject
    {
        $userId = (int) $subject->user_id;
        $name = trim((string) $payload['name']);
        $owner = User::query()->findOrFail($userId);
        $previousCover = null;
        $uploadedCover = $this->uploadCover($owner, $payload);

        if ($uploadedCover !== null) {
            $payload['cover_media_uuid'] = $uploadedCover->uuid;
        }

        $write = function () use ($subject, $payload, $userId, $name, $owner, &$previousCover): ?MediaAsset {
            $this->reloadLocked($subject);
            $this->refuseStaleSave($subject, (string) ($payload['revision'] ?? ''));
            [$subjectId, $configPatch] = $this->resolveSubjectSelection($payload, (array) $subject->config);
            [$gradeId, $configPatch] = $this->resolveGradeSelection($payload, $configPatch);
            $configPatch = $this->resolveThemeConfig($payload, $configPatch);
            $previousCover = $subject->coverMedia()->first();
            $coverMedia = $this->resolveCoverMedia($owner, $subject, $payload);

            $subject->fill([
                'name' => $name,
                'slug' => $this->uniqueSlugForSubject($userId, $name, (int) $subject->getKey()),
                'description' => $this->nullableText($payload['description'] ?? null),
                'grade_id' => $gradeId,
                'subject_id' => $subjectId,
                'cover_media_id' => $coverMedia?->getKey(),
                'language' => Localization::normalize($payload['language'] ?? null) ?? Localization::defaultLocale(),
                'visibility' => ($payload['visibility'] ?? null) === GameContentService::VISIBILITY_PUBLIC
                    ? GameContentService::VISIBILITY_PUBLIC
                    : GameContentService::VISIBILITY_PRIVATE,
                'config' => $configPatch,
            ])->save();

            $this->syncQuestions($subject, (array) ($payload['questions'] ?? []), $owner);

            if ($subject->visibility === GameContentService::VISIBILITY_PUBLIC
                && $subject->questions()->count() < GameContentService::PUBLIC_MIN_ITEMS) {
                $subject->forceFill(['visibility' => GameContentService::VISIBILITY_PRIVATE])->save();
            }

            return $coverMedia;
        };

        try {
            $coverMedia = DB::transaction($write);
        } catch (\Throwable $exception) {
            rescue(fn () => $this->deleteMediaAsset($uploadedCover));

            throw $exception;
        }

        if ($previousCover && (! $coverMedia || (int) $previousCover->getKey() !== (int) $coverMedia->getKey())) {
            $this->deleteMediaAsset($previousCover);
        }

        $this->flushSubjectCacheByUserId($userId);

        return $subject->fresh(['grade', 'subject', 'coverMedia', 'questions']);
    }

    public function deleteSubject(OnlineQuizSubject $subject): void
    {
        $userId = (int) $subject->user_id;
        $coverMedia = $subject->coverMedia;
        $questionImages = $subject->questions()
            ->with('imageMedia')
            ->get()
            ->pluck('imageMedia')
            ->filter()
            ->unique(fn (MediaAsset $asset): int => (int) $asset->getKey())
            ->values();

        DB::transaction(function () use ($subject): void {
            OnlineQuizSubject::query()->whereKey($subject->getKey())->lockForUpdate()->first(['id']);

            $this->deleteSessionResults(
                DB::table('online_quiz_rooms')
                    ->where('subject_id', $subject->getKey())
                    ->where(fn (QueryBuilder $rooms) => $rooms
                        ->where('host_user_id', $subject->user_id)
                        ->orWhereNull('host_user_id')),
            );

            OnlineQuizQuestion::query()
                ->where('subject_id', $subject->getKey())
                ->delete();

            DB::table('online_quiz_subject_deletions')->insert([
                'user_id' => $subject->user_id,
                'subject_created_at' => $subject->created_at,
                'created_at' => now(),
            ]);

            $subject->delete();
        });

        $this->deleteMediaAsset($coverMedia);
        $questionImages->each(fn (MediaAsset $asset) => $this->deleteQuestionImageAsset($asset));

        $this->flushSubjectCacheByUserId($userId);
    }

    private function deleteSessionResults(QueryBuilder $rooms): void
    {
        foreach (['online_quiz_answers', 'online_quiz_room_question_stats', 'online_quiz_room_players'] as $table) {
            DB::table($table)->whereIn('room_id', (clone $rooms)->select('id'))->delete();
        }

        $rooms->delete();
    }

    public function saveQuestion(OnlineQuizSubject $subject, array $payload): OnlineQuizQuestion
    {
        $owner = User::query()->findOrFail((int) $subject->user_id);
        $questionId = max(0, (int) ($payload['question_id'] ?? 0));
        $question = $questionId > 0
            ? OnlineQuizQuestion::query()
                ->whereKey($questionId)
                ->where('subject_id', $subject->getKey())
                ->firstOrFail()
            : new OnlineQuizQuestion(['subject_id' => $subject->getKey()]);
        $previousImage = $question->imageMedia;

        $imageMedia = DB::transaction(function () use ($owner, $subject, $question, $payload): ?MediaAsset {
            if (! $question->exists) {
                $this->reserveQuestionPlace($owner, $subject, $question);
            }

            try {
                $imageMedia = $this->resolveQuestionMedia($owner, $question, $payload);
            } catch (PurgedMediaException) {
                throw MediaAssetReferences::gone('image', __('games.builder.question', ['number' => (int) $question->sort_order]));
            }

            $question->fill([
                'image_media_id' => $imageMedia?->getKey(),
                'question_text' => trim((string) $payload['question_text']),
                'option_a' => trim((string) ($payload['option_a'] ?? '')),
                'option_b' => trim((string) ($payload['option_b'] ?? '')),
                'option_c' => trim((string) ($payload['option_c'] ?? '')),
                'option_d' => trim((string) ($payload['option_d'] ?? '')),
                'correct_option' => (int) $payload['correct_option'],
                'time_limit_sec' => (int) $payload['time_limit_sec'],
                'points' => (int) $payload['points'],
            ]);
            $question->save();

            return $imageMedia;
        });

        if ($previousImage && (! $imageMedia || (int) $previousImage->getKey() !== (int) $imageMedia->getKey())) {
            $this->deleteQuestionImageAsset($previousImage);
        }

        $subject->touch();
        $this->flushSubjectCacheByUserId((int) $subject->user_id);

        return $question->fresh(['imageMedia']);
    }

    public function deleteQuestion(OnlineQuizSubject $subject, int $questionId): void
    {
        $question = OnlineQuizQuestion::query()
            ->whereKey($questionId)
            ->where('subject_id', $subject->getKey())
            ->with('imageMedia')
            ->first();

        if (! $question) {
            return;
        }

        $image = $question->imageMedia;
        $question->delete();
        $this->deleteQuestionImageAsset($image);

        $this->resequenceQuestions($subject);
        $subject->touch();
        $this->flushSubjectCacheByUserId((int) $subject->user_id);
    }

    public function updateVisibility(OnlineQuizSubject $subject, string $visibility): OnlineQuizSubject
    {
        $wantsPublic = $visibility !== GameContentService::VISIBILITY_PRIVATE;

        DB::transaction(function () use ($subject, $wantsPublic): void {
            $this->reloadLocked($subject);

            // A quiz may only go public once it has enough questions.
            $allowedPublic = $wantsPublic
                && $subject->questions()->count() >= GameContentService::PUBLIC_MIN_ITEMS;

            $subject->forceFill([
                'visibility' => $allowedPublic
                    ? GameContentService::VISIBILITY_PUBLIC
                    : GameContentService::VISIBILITY_PRIVATE,
            ])->save();
        });

        $this->flushSubjectCacheByUserId((int) $subject->user_id);

        return $subject->refresh();
    }

    public function changeMeta(OnlineQuizSubject $subject, string $name, ?string $description): void
    {
        DB::transaction(function () use ($subject, $name, $description): void {
            $this->reloadLocked($subject);
            $subject->forceFill(['name' => $name, 'description' => $description])->save();
        });

        $this->flushSubjectCacheByUserId((int) $subject->user_id);
    }

    private function reloadLocked(OnlineQuizSubject $subject): void
    {
        $stored = OnlineQuizSubject::query()->whereKey($subject->getKey())->lockForUpdate()->firstOrFail();
        $subject->setRawAttributes($stored->getAttributes(), true)->unsetRelations();
    }

    /**
     * @param  Collection<int, OnlineQuizQuestion>  $questions
     */
    public function revision(OnlineQuizSubject $subject, Collection $questions): string
    {
        $config = (array) $subject->config;
        $theme = $this->normalizeThemeConfig((array) ($config['theme'] ?? []));
        unset($config['grade_ids'], $config['subject_selection'], $config['theme']);

        return hash_hmac(
            'sha256',
            'online-quiz-revision|'.json_encode([
                (string) $subject->name,
                (string) $subject->description,
                $subject->selectedGradeIds(),
                (string) $subject->selectedSubjectId(),
                (int) $subject->cover_media_id,
                (string) $subject->language,
                (string) $subject->visibility,
                $theme,
                $config,
                $questions->sortBy([['sort_order', 'asc'], ['id', 'asc']])->values()->map(fn (OnlineQuizQuestion $question): array => [
                    (string) $question->question_text,
                    (string) $question->option_a,
                    (string) $question->option_b,
                    (string) $question->option_c,
                    (string) $question->option_d,
                    (int) $question->correct_option,
                    (int) $question->time_limit_sec,
                    (int) $question->points,
                    (int) $question->image_media_id,
                ])->all(),
            ], JSON_THROW_ON_ERROR),
            (string) config('app.key'),
        );
    }

    private function refuseStaleSave(OnlineQuizSubject $subject, string $revision): void
    {
        if (hash_equals($this->revision($subject, $subject->questions()->get()), $revision)) {
            return;
        }

        throw ValidationException::withMessages(['revision' => __('online-quiz.manage.changed_title')]);
    }

    public function questionOptions(OnlineQuizQuestion $question): array
    {
        return [
            0 => (string) $question->option_a,
            1 => (string) $question->option_b,
            2 => (string) $question->option_c,
            3 => (string) $question->option_d,
        ];
    }

    private function reserveQuestionPlace(User $owner, OnlineQuizSubject $subject, OnlineQuizQuestion $question): void
    {
        OnlineQuizSubject::query()->whereKey($subject->getKey())->lockForUpdate()->firstOrFail();

        $max = $this->quota->questionLimitReached(
            $owner,
            GameSetQuota::SURFACE_ONLINE_QUIZ,
            (int) $subject->questions()->count(),
        );

        if ($max !== null) {
            throw ValidationException::withMessages([
                'questions' => __('games.errors.question_limit_reached', ['max' => $max]),
            ]);
        }

        $question->sort_order = $this->nextQuestionSortOrder($subject);
    }

    private function nextQuestionSortOrder(OnlineQuizSubject $subject): int
    {
        return (int) OnlineQuizQuestion::query()
            ->where('subject_id', $subject->getKey())
            ->max('sort_order') + 1;
    }

    private function syncQuestions(OnlineQuizSubject $subject, array $rows, ?User $owner = null): void
    {
        $owner ??= User::query()->findOrFail((int) $subject->user_id);
        $existingQuestions = OnlineQuizQuestion::query()
            ->where('subject_id', $subject->getKey())
            ->with('imageMedia')
            ->get()
            ->keyBy(fn (OnlineQuizQuestion $question): int => (int) $question->getKey());

        $retainedQuestionIds = [];
        $orphanedImages = collect();

        collect($rows)
            ->values()
            ->each(function (mixed $row, int $index) use ($owner, $subject, $existingQuestions, &$retainedQuestionIds, $orphanedImages): void {
                $payload = $this->normalizeQuestionPayload(is_array($row) ? $row : []);
                $questionId = max(0, (int) ($payload['question_id'] ?? 0));
                $question = $questionId > 0 ? $existingQuestions->get($questionId) : null;

                if (! $question) {
                    $question = new OnlineQuizQuestion([
                        'subject_id' => $subject->getKey(),
                    ]);
                }
                $previousImage = $question->imageMedia;

                try {
                    $imageMedia = $this->resolveQuestionMedia($owner, $question, $payload);
                } catch (PurgedMediaException) {
                    throw MediaAssetReferences::gone('questions.'.$index.'.image', __('games.builder.question', ['number' => $index + 1]));
                }

                $question->fill([
                    'image_media_id' => $imageMedia?->getKey(),
                    'question_text' => $payload['question_text'],
                    'option_a' => $payload['option_a'],
                    'option_b' => $payload['option_b'],
                    'option_c' => $payload['option_c'],
                    'option_d' => $payload['option_d'],
                    'correct_option' => $payload['correct_option'],
                    'time_limit_sec' => $payload['time_limit_sec'],
                    'points' => $payload['points'],
                    'sort_order' => $index + 1,
                ]);
                $question->save();

                if ($previousImage && (! $imageMedia || (int) $previousImage->getKey() !== (int) $imageMedia->getKey())) {
                    $orphanedImages->push($previousImage);
                }

                $retainedQuestionIds[] = (int) $question->getKey();
            });

        $removedQuestions = OnlineQuizQuestion::query()
            ->where('subject_id', $subject->getKey())
            ->when(
                $retainedQuestionIds !== [],
                fn (Builder $query) => $query->whereNotIn('id', $retainedQuestionIds)
            )
            ->with('imageMedia')
            ->get();

        $removedQuestions->pluck('imageMedia')
            ->filter()
            ->each(fn (MediaAsset $asset) => $orphanedImages->push($asset));

        OnlineQuizQuestion::query()
            ->where('subject_id', $subject->getKey())
            ->when(
                $retainedQuestionIds !== [],
                fn (Builder $query) => $query->whereNotIn('id', $retainedQuestionIds)
            )
            ->delete();

        $orphanedImages
            ->filter()
            ->unique(fn (MediaAsset $asset): int => (int) $asset->getKey())
            ->each(fn (MediaAsset $asset) => $this->deleteQuestionImageAsset($asset));
    }

    private function resequenceQuestions(OnlineQuizSubject $subject): void
    {
        OnlineQuizQuestion::query()
            ->where('subject_id', $subject->getKey())
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->each(function (OnlineQuizQuestion $question, int $index): void {
                $nextSortOrder = $index + 1;

                if ((int) $question->sort_order !== $nextSortOrder) {
                    $question->forceFill([
                        'sort_order' => $nextSortOrder,
                    ])->save();
                }
            });
    }

    private function normalizeQuestionPayload(array $row): array
    {
        return [
            'question_id' => isset($row['question_id']) && (int) $row['question_id'] > 0
                ? (int) $row['question_id']
                : null,
            'existing_media_uuid' => trim((string) ($row['existing_media_uuid'] ?? '')) ?: null,
            'temp_image_uuid' => trim((string) ($row['temp_image_uuid'] ?? '')) ?: null,
            'existing_media_id' => isset($row['existing_media_id']) && (int) $row['existing_media_id'] > 0
                ? (int) $row['existing_media_id']
                : null,
            'temp_image_id' => isset($row['temp_image_id']) && (int) $row['temp_image_id'] > 0
                ? (int) $row['temp_image_id']
                : null,
            'remove_image' => filter_var($row['remove_image'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'question_text' => trim((string) ($row['question_text'] ?? '')),
            'option_a' => trim((string) ($row['option_a'] ?? '')),
            'option_b' => trim((string) ($row['option_b'] ?? '')),
            'option_c' => trim((string) ($row['option_c'] ?? '')),
            'option_d' => trim((string) ($row['option_d'] ?? '')),
            'correct_option' => isset($row['correct_option']) ? (int) $row['correct_option'] : 0,
            'time_limit_sec' => isset($row['time_limit_sec']) ? (int) $row['time_limit_sec'] : $this->defaultTimeLimit(),
            'points' => isset($row['points']) ? (int) $row['points'] : $this->defaultPoints(),
        ];
    }

    private function resolveQuestionMedia(User $owner, ?OnlineQuizQuestion $question, array $data): ?MediaAsset
    {
        $tempImage = MediaIdentifier::fromInput($data, 'temp_image_uuid', 'temp_image_id');
        if ($tempImage !== null) {
            return $this->claimQuestionImageAsset($owner, $tempImage);
        }

        if (filter_var($data['remove_image'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        $existingMedia = MediaIdentifier::fromInput($data, 'existing_media_uuid', 'existing_media_id');
        if ($existingMedia !== null) {
            return $this->useExistingQuestionImage($owner, $existingMedia);
        }

        return $question?->imageMedia;
    }

    private function uniqueSlug(User $user, string $name): string
    {
        return $this->uniqueSlugForSubject((int) $user->getKey(), $name);
    }

    private function uniqueSlugForSubject(int $userId, string $name, int $ignoreId = 0): string
    {
        $baseSlug = Str::slug($name, '-');
        if ($baseSlug === '') {
            $baseSlug = 'online-quiz-'.now()->format('His');
        }

        $slug = $baseSlug;
        $suffix = 2;

        while (OnlineQuizSubject::query()
            ->where('user_id', $userId)
            ->where('slug', $slug)
            ->when($ignoreId > 0, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists()) {
            $slug = $baseSlug.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }

    private function nullableText(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text !== '' ? $text : null;
    }

    private function resolveSubjectSelection(array $data, array $existingConfig = []): array
    {
        $config = $existingConfig;
        $subjectSelection = trim((string) ($data['subject_id'] ?? ''));

        if ($subjectSelection === 'other') {
            $config['subject_selection'] = 'other';

            return [null, $config];
        }

        unset($config['subject_selection']);

        if ($subjectSelection === '' || ! ctype_digit($subjectSelection)) {
            return [null, $config];
        }

        return [(int) $subjectSelection, $config];
    }

    private function resolveGradeSelection(array $data, array $existingConfig = []): array
    {
        $config = $existingConfig;
        $gradeIds = collect((array) ($data['grade_ids'] ?? []))
            ->map(fn ($gradeId): int => (int) $gradeId)
            ->filter(fn (int $gradeId): bool => $gradeId > 0)
            ->unique()
            ->values()
            ->all();

        if ($gradeIds === []) {
            unset($config['grade_ids']);

            return [null, $config];
        }

        $config['grade_ids'] = $gradeIds;

        return [$gradeIds[0], $config];
    }

    private function resolveThemeConfig(array $data, array $existingConfig = []): array
    {
        $config = $existingConfig;
        $config['theme'] = $this->normalizeThemeConfig((array) ($data['theme'] ?? data_get($existingConfig, 'theme', [])));

        return $config;
    }

    private function uploadCover(User $owner, array $data): ?MediaAsset
    {
        $file = $data['cover_image'] ?? null;

        if (! $file instanceof UploadedFile || MediaIdentifier::fromInput($data, 'cover_media_uuid', 'cover_media_id') !== null) {
            return null;
        }

        return $this->refusingCover(fn (): MediaAsset => $this->storeCoverImage($owner, $file, GameContentService::TEMP_COVER_IMAGE_KIND));
    }

    private function resolveCoverMedia(User $owner, OnlineQuizSubject $subject, array $data): ?MediaAsset
    {
        return $this->refusingCover(fn (): ?MediaAsset => $this->resolveCoverMediaClaim($owner, $subject, $data));
    }

    private function refusingCover(\Closure $callback): ?MediaAsset
    {
        try {
            return $callback();
        } catch (PurgedMediaException) {
            throw MediaAssetReferences::gone('cover_image');
        } catch (CdnMediaRefused $exception) {
            throw MediaAssetReferences::unusable('cover_image', null, $exception->reason, $exception->reference());
        } catch (\RuntimeException $exception) {
            if ($exception->getMessage() !== 'cdn_media_upload_failed') {
                throw $exception;
            }

            throw ValidationException::withMessages(['cover_image' => __('uploads.image_upload_failed')]);
        }
    }

    private function resolveCoverMediaClaim(User $owner, OnlineQuizSubject $subject, array $data): ?MediaAsset
    {
        $tempCover = MediaIdentifier::fromInput($data, 'cover_media_uuid', 'cover_media_id');
        if ($tempCover !== null) {
            return $this->claimCoverImageAsset($owner, $tempCover);
        }

        if (($data['cover_image'] ?? null) instanceof UploadedFile) {
            return $this->storeCoverImage($owner, $data['cover_image']);
        }

        if (filter_var($data['remove_cover_image'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        $existingCover = MediaIdentifier::fromInput($data, 'existing_cover_media_uuid', 'existing_cover_media_id');
        if ($existingCover !== null) {
            return $this->useExistingCoverImage($owner, $existingCover);
        }

        return $subject->coverMedia;
    }

    private function claimCoverImageAsset(User $owner, int|string $identifier): ?MediaAsset
    {
        $asset = MediaIdentifier::scope(
            MediaAsset::query()
                ->where('user_id', $owner->getKey())
                ->whereIn('kind', [GameContentService::COVER_IMAGE_KIND, GameContentService::TEMP_COVER_IMAGE_KIND]),
            $identifier,
        )->lockForUpdate()->first();

        if (! $asset) {
            MediaAssetReferences::ensureNotPurged($identifier);

            return null;
        }

        if ($asset->kind !== GameContentService::COVER_IMAGE_KIND) {
            $asset->forceFill([
                'kind' => GameContentService::COVER_IMAGE_KIND,
            ])->save();
        }

        return $this->refuseUnusableCover($asset);
    }

    /**
     * Only a cover the save itself names is refused. A block the CDN applied after the cover was
     * already stored keeps the subject editable, because O-265 OD-2 answers that with the
     * unavailable note rather than a form the owner can no longer submit.
     */
    private function refuseUnusableCover(MediaAsset $asset): MediaAsset
    {
        $unusable = MediaAssetUrl::isCdnBacked($asset)
            ? MediaAssetUrl::cdnTerminalUnusable((array) data_get($asset->metadata, 'cdn'))
            : null;

        if ($unusable !== null || ($asset->metadata['refused'] ?? false) === true) {
            throw MediaAssetReferences::unusable(
                'cover_image',
                null,
                $unusable ?? 'blocked',
                substr((string) data_get($asset->metadata, 'cdn.uuid'), 0, 8) ?: null,
            );
        }

        return $asset;
    }

    private function useExistingCoverImage(User $owner, int|string $identifier): ?MediaAsset
    {
        $asset = MediaIdentifier::scope(
            MediaAsset::query()
                ->where('user_id', $owner->getKey())
                ->where('kind', GameContentService::COVER_IMAGE_KIND),
            $identifier,
        )->sharedLock()->first();

        if (! $asset) {
            MediaAssetReferences::ensureNotPurged($identifier);
        }

        return $asset ? $this->refuseUnusableCover($asset) : null;
    }

    private function claimQuestionImageAsset(User $owner, int|string $identifier): ?MediaAsset
    {
        $asset = MediaIdentifier::scope(
            MediaAsset::query()
                ->where('user_id', $owner->getKey())
                ->whereIn('kind', [self::QUESTION_IMAGE_KIND, GameContentService::TEMP_QUESTION_IMAGE_KIND]),
            $identifier,
        )->lockForUpdate()->first();

        if (! $asset) {
            MediaAssetReferences::ensureNotPurged($identifier);

            return null;
        }

        $unusable = MediaAssetUrl::isCdnBacked($asset)
            ? MediaAssetUrl::cdnTerminalUnusable((array) data_get($asset->metadata, 'cdn'))
            : null;

        if ($unusable !== null || ($asset->metadata['refused'] ?? false) === true) {
            // Dropping it silently saved a question whose picture nobody can see
            throw MediaAssetReferences::unusable(
                'image',
                null,
                $unusable ?? 'blocked',
                substr((string) data_get($asset->metadata, 'cdn.uuid'), 0, 8) ?: null,
            );
        }

        if (! $this->mediaAssetFileExists($asset)) {
            return null;
        }

        if ($asset->kind !== self::QUESTION_IMAGE_KIND) {
            $asset->forceFill([
                'kind' => self::QUESTION_IMAGE_KIND,
                'metadata' => array_merge((array) ($asset->metadata ?? []), [
                    'source' => 'online_quiz',
                ]),
            ])->save();

            // A rollback restores the row's temp path, so the file moves only once the claim has committed.
            DB::afterCommit(fn () => $this->promoteTemporaryQuestionImage($asset));
        }

        return $asset;
    }

    private function useExistingQuestionImage(User $owner, int|string $identifier): ?MediaAsset
    {
        $asset = MediaIdentifier::scope(
            MediaAsset::query()
                ->where('user_id', $owner->getKey())
                ->where('kind', self::QUESTION_IMAGE_KIND),
            $identifier,
        )->sharedLock()->first();

        if (! $asset) {
            MediaAssetReferences::ensureNotPurged($identifier);
        }

        return $asset && $this->mediaAssetFileExists($asset) ? $asset : null;
    }

    private function mediaAssetFileExists(MediaAsset $asset): bool
    {
        if (MediaAssetUrl::isCdnBacked($asset)) {
            return MediaAssetUrl::cdnUuid($asset) !== null
                && ! self::cdnStateIsBlocked($asset, 'cdn.status')
                && ! self::cdnStateIsBlocked($asset, 'cdn.scan_status');
        }

        $disk = (string) ($asset->disk ?: 'local');
        $path = trim((string) $asset->path);

        return $path !== '' && Storage::disk($disk)->exists($path);
    }

    private static function cdnStateIsBlocked(MediaAsset $asset, string $key): bool
    {
        $state = data_get($asset->metadata, $key);

        return is_scalar($state)
            && in_array(strtolower(trim((string) $state)), MediaAssetUrl::BLOCKED_SCAN_STATUSES, true);
    }

    private function promoteTemporaryQuestionImage(MediaAsset $asset): bool
    {
        if (MediaAssetUrl::isCdnBacked($asset)) {
            return true;
        }

        $disk = (string) ($asset->disk ?: 'local');
        $sourcePath = trim((string) $asset->path);

        if ($sourcePath === '' || ! Storage::disk($disk)->exists($sourcePath)) {
            return false;
        }

        $extension = strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION) ?: 'jpg');
        $targetPath = sprintf('games/online-quiz/questions/%s.%s', (string) Str::uuid(), $extension);
        Storage::disk($disk)->makeDirectory(dirname($targetPath));

        if (! Storage::disk($disk)->move($sourcePath, $targetPath)) {
            return false;
        }

        $asset->forceFill([
            'path' => $targetPath,
            'disk' => $disk,
        ])->save();

        return true;
    }

    private function storeCoverImage(
        User $owner,
        UploadedFile $file,
        string $kind = GameContentService::COVER_IMAGE_KIND,
    ): MediaAsset {
        $asset = $this->imageUploads->storeUploadedImage(
            refuseUnusable: true,
            user: $owner,
            file: $file,
            kind: $kind,
            visibility: 'public',
            localStore: function (array $image) use ($owner, $kind): MediaAsset {
                $disk = 'local';
                $path = sprintf('games/online-quiz/covers/%s.%s', (string) Str::uuid(), $image['extension']);

                if (! Storage::disk($disk)->put($path, $image['binary'])) {
                    throw new \RuntimeException('online_quiz_cover_store_failed');
                }

                return MediaAsset::query()->create([
                    'user_id' => $owner->getKey(),
                    'disk' => $disk,
                    'path' => $path,
                    'original_name' => $image['original_name'],
                    'mime_type' => $image['mime_type'],
                    'size_bytes' => $image['size_bytes'],
                    'kind' => $kind,
                    'metadata' => array_merge($image['metadata'], [
                        'source' => 'online_quiz',
                    ]),
                ]);
            },
            metadata: [
                'source' => 'online_quiz',
            ],
        );

        DB::afterRollBack(function () use ($asset): void {
            try {
                $this->mediaUploads->deleteAssetFile($asset);
            } catch (\Throwable $exception) {
                report($exception);
            }
        });

        return $asset;
    }

    private function sanitizeHexColor(mixed $value, string $fallback): string
    {
        $color = Str::upper(trim((string) $value));

        return preg_match('/^#[0-9A-F]{6}$/', $color) === 1
            ? $color
            : Str::upper($fallback);
    }

    private function deleteMediaAsset(?MediaAsset $asset): void
    {
        if (! $asset || ! $asset->exists) {
            return;
        }

        MediaAssetReferences::purge($asset, function (MediaAsset $row): void {
            try {
                $this->mediaUploads->deleteAssetFile($row);
            } catch (\Throwable) {
                // Best-effort file cleanup.
            }
        });
    }

    private function deleteQuestionImageAsset(?MediaAsset $asset): void
    {
        if (! $asset || ! $asset->exists) {
            return;
        }

        DB::afterCommit(fn () => $this->deleteMediaAsset($asset));
    }

    public function flushSubjectCache(User $user): void
    {
        $this->flushSubjectCacheByUserId((int) $user->getKey());
    }

    private function flushSubjectCacheByUserId(int $userId): void
    {
        Cache::forget($this->subjectCacheKey($userId));
    }

    private function subjectCacheKey(int $userId): string
    {
        return sprintf('online-quiz:subjects:user:%d:%s', $userId, self::SUBJECT_CACHE_VERSION).app(BannedAccounts::class)->cacheSuffix();
    }

    private function subjectQueryForHub(User $user, string $visibility): Builder
    {
        $query = OnlineQuizSubject::query()
            ->with([
                'user:id,name,is_verified',
                'grade:id,name,name_ru,number',
                'subject:id,name,name_ru,name_en,name_de,name_es',
                'coverMedia:id,uuid,disk,path,original_name,mime_type,metadata',
            ])
            ->withCount(self::playableQuestionCount());

        return $this->subjectScopeForHub($query, $user, $visibility);
    }

    /**
     * @return array<string, \Closure(Builder<OnlineQuizQuestion>): Builder<OnlineQuizQuestion>>
     */
    public static function playableQuestionCount(): array
    {
        return ['questions as playable_questions_count' => self::playableQuestions(...)];
    }

    /**
     * @param  Builder<OnlineQuizQuestion>  $questions
     * @return Builder<OnlineQuizQuestion>
     */
    private static function playableQuestions(Builder $questions): Builder
    {
        return $questions->playable();
    }

    /**
     * @param  Builder<OnlineQuizSubject>  $query
     * @return Builder<OnlineQuizSubject>
     */
    public function subjectScopeForHub(Builder $query, User $user, string $visibility): Builder
    {
        if ($visibility === GameContentService::VISIBILITY_PUBLIC) {
            return $query->publiclyVisible();
        }

        return $query->where('user_id', $user->getKey());
    }
}
