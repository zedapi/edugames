<?php

namespace App\Services\Games;

use App\Exceptions\PurgedMediaException;
use App\Exceptions\UnusableMediaException;
use App\Models\ContentItem;
use App\Models\ContentItemOption;
use App\Models\ContentSet;
use App\Models\GameBuilderDraft;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Games\Support\ContentHasher;
use App\Services\Media\CdnMediaRefused;
use App\Services\Media\ImageUploadService;
use App\Services\Media\MediaUploadService;
use App\Support\GameBackground;
use App\Support\GroupPicture;
use App\Support\Localization;
use App\Support\MediaAssetReferences;
use App\Support\MediaAssetUrl;
use App\Support\MediaIdentifier;
use App\Support\OpenLessons;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class GameContentService
{
    public const SET_TYPE = 'game_questions';

    public const GAME_TUG_OF_WAR = 'tug_of_war';

    public const GAME_BARABAN = 'baraban';

    public const GAME_MATCH_PAIRS = 'match_pairs';

    public const GAME_GROUPING = 'grouping';

    public const GAME_JEOPARDY = 'jeopardy';

    public const GAME_TICKETS = 'tickets';

    public const GAME_TRUE_FALSE = 'true_false';

    public const GAME_ODD_ONE_OUT = 'odd_one_out';

    public const ITEM_TEST = 'test';

    public const ODD_ONE_OUT_BOARDS = [
        'easy' => ['slug' => 'odd-one-out-easy', 'level' => 1],
        'medium' => ['slug' => 'odd-one-out-medium', 'level' => 2],
        'hard' => ['slug' => 'odd-one-out-hard', 'level' => 3],
    ];

    public const ITEM_TRUE_FALSE = 'true_false';

    public const ITEM_OPEN = 'open';

    public const ITEM_MATCH_PAIR = 'match_pair';

    public const ITEM_GROUPING_GROUP = 'grouping_group';

    public const ITEM_GROUPING_ELEMENT = 'grouping_element';

    public const ITEM_JEOPARDY = 'jeopardy';

    public const ITEM_TICKETS = 'tickets';

    public const VISIBILITY_PRIVATE = 'private';

    public const VISIBILITY_PUBLIC = 'public';

    /**
     * Minimum number of questions/items a set must contain before it may be
     * published publicly. Below this it stays private regardless of request.
     */
    public const PUBLIC_MIN_ITEMS = 10;

    /**
     * The tug-of-war client renders at most four answer buttons, so the served
     * payload is capped to the same number (correct options are always kept).
     */
    public const TUG_MAX_OPTIONS = 4;

    private const TYPED_OPTION_LETTER_PATTERN = '/^\s*([A-FАБВГДЕ])\s*[).:]\s*(?=\S)/iu';

    private const LETTER_REFERENCE_PATTERN = '/^\s*[A-DАВС]\s*\)?\s*(?:va|hám|және|and|и|ve|,)\s*[A-DАВС]\b\s*\)?(?:\s*,\s*[A-DSАВС]\b)?\s*(?:ham\b\s*)?(?:(?:javob|juwap|жауап|variant|ответ|to.{0,3}g.{0,3}ri|toĝri|tugri).*)?\.?\s*$/iu';

    private const LETTER_REFERENCE_PAIR_PATTERN = '/^\s*(?:[A-D]\s*\)\s*)?(?:both\s+[A-D]\s+and\s+[A-D]|[A-D1-4]\s*(?:-|va|ham|hám|and)\s*[A-D1-4]\s*(?:-\s*)?(?:javob|juwap|variant).*|[A-D]\s+(?:javob|juwap|variant).*)$/iu';

    private const LETTER_LIST_REFERENCE_PATTERN = '/^\s*(?:[A-FАБВГДЕ]\s*\)\s*)?(?:(?:both|ikkala|оба)\s+)?[A-FАБВГДЕ](?:(?:\s*[,\/&]\s*(?:(?:va|and|or|и|или|und|oder|y|o)\s+)?|\s+(?:va|hamda|yoki|ham|hám|and|or|и|или|und|oder|y|o|ve|жана|және)\s+)[A-FАБВГДЕ])+(?![\p{L}\p{N}])(?:(?=.{1,40}$).*?(?:correct|true|right|верн|правильн|richtig|to.{0,3}g.{0,3}ri|toĝri|tugri|javob|variant|ответ|answer|option|жауап).*)?\.?\s*$/iu';

    private const BRACKETED_LETTER_PATTERN = '/^\s*\p{L}\s*\)\s*\S/u';

    private const BARE_LETTER_PATTERN = '/^\s*([A-FАБВГДЕ])\s*[).]?\s*$/iu';

    private const ABOVE_OPTION_PATTERN = '/yuqorida|above|вышепереч|перечисленн|жоғарыда|joqarıda|yukarıda|юқорида|вышеуказ|obengenannt|oben genannt|anteriores|^\s*(?:barcha|hamma)\s+javob|^\s*(?:barchasi|hammasi)\s+t|^\s*все\s+(?:ответы|варианты|верно|правильно)|^\s*(?:all|none) of (?:them|these|this|those)\b/iu';

    public const QUESTION_IMAGE_KIND = 'content-question-image';

    public const TEMP_QUESTION_IMAGE_KIND = 'content-question-image-temp';

    public const COVER_IMAGE_KIND = 'content-set-cover';

    public const TEMP_COVER_IMAGE_KIND = 'content-set-cover-temp';

    private const EDITED_BOARD_KEYS = ['board_rows', 'point_step', 'categories', 'ground'];

    private const EDITED_ANSWER_KEYS = [
        'correct_option', 'correct', 'accepted_answers',
        'left', 'right',
        'key', 'color', 'picture', 'group_key', 'alt',
        'category', 'points', 'content_type', 'caption', 'answer',
        'ticket',
    ];

    public function __construct(
        private readonly GameHubCacheService $hubCache,
        private readonly MediaUploadService $mediaUploads,
        private readonly ImageUploadService $imageUploads,
        private readonly ContentHasher $hasher,
        private readonly TugOfWarDemoCatalog $demoCatalog,
        private readonly BarabanAnswerGrader $barabanGrader,
        private readonly GameSessionState $sessionState,
    ) {}

    public function create(User $owner, array $data, array $questionFiles = [], ?callable $beforeCommit = null): ContentSet
    {
        $gameKey = $this->normalizeGameKey($data['game_key'] ?? null);
        [$subjectId, $configPatch] = $this->resolveSubjectSelection($data);
        [$gradeId, $configPatch] = $this->resolveGradeSelection($data, $configPatch);
        $configPatch = $this->mergeJeopardyBoardConfig($gameKey, $data, $configPatch);
        $configPatch = $this->mergeGroupingGround($gameKey, $data, $configPatch);
        $this->settleNamedMedia($owner, $data);

        $set = DB::transaction(function () use ($owner, $data, $questionFiles, $gameKey, $subjectId, $gradeId, $configPatch, $beforeCommit): ContentSet {
            $gameKey = $this->normalizeGameKey($data['game_key'] ?? null);
            $coverMedia = $this->resolveCoverMedia($owner, new ContentSet, $data);

            $set = ContentSet::query()->create([
                'public_id' => (string) Str::ulid(),
                'uuid' => (string) Str::uuid(),
                'owner_id' => $owner->getKey(),
                'grade_id' => $gradeId,
                'subject_id' => $subjectId,
                'topic_id' => null,
                'type' => self::SET_TYPE,
                'title' => trim((string) $data['title']),
                'slug' => null,
                'description' => trim((string) ($data['description'] ?? '')) ?: null,
                'cover_media_id' => $coverMedia?->getKey(),
                'language' => Localization::normalize($data['language'] ?? null) ?? Localization::defaultLocale(),
                'visibility' => $data['visibility'] === self::VISIBILITY_PUBLIC ? self::VISIBILITY_PUBLIC : self::VISIBILITY_PRIVATE,
                'status' => 'published',
                'config' => [
                    'question_min' => (int) config('games.questions.min', 1),
                    'question_max' => (int) config('games.questions.max', 100),
                    'game_key' => $gameKey,
                    'supported_games' => [$gameKey],
                    ...$configPatch,
                ],
                'items_count' => 0,
                'plays_count' => 0,
            ]);

            if ($gameKey === self::GAME_JEOPARDY) {
                $this->syncJeopardyQuestions(
                    $owner,
                    $set,
                    array_values($data['questions'] ?? []),
                    $questionFiles,
                );
            } elseif ($gameKey === self::GAME_MATCH_PAIRS) {
                $this->syncMatchPairs(
                    $owner,
                    $set,
                    array_values($data['questions'] ?? []),
                );
            } elseif ($gameKey === self::GAME_GROUPING) {
                $this->syncGrouping(
                    $owner,
                    $set,
                    array_values($data['groups'] ?? []),
                    array_values($data['questions'] ?? []),
                );
            } elseif ($gameKey === self::GAME_TICKETS) {
                $this->syncTicketsQuestions(
                    $owner,
                    $set,
                    array_values($data['questions'] ?? []),
                    $questionFiles,
                );
            } else {
                $questions = array_values($data['questions'] ?? []);

                foreach ($questions as $index => $question) {
                    $this->refusingPurgedMedia(
                        'questions.'.$index.'.image',
                        fn (): string => $this->contentQuestionTitle($questions, $index),
                        fn (): ContentItem => $this->createQuestion($owner, $set, $question, $questionFiles[$index]['image'] ?? null, $index, $gameKey),
                    );
                }
            }

            $itemsCount = $gameKey === self::GAME_GROUPING
                ? $set->items()->where('type', self::ITEM_GROUPING_ELEMENT)->count()
                : $set->items()->count();

            $set->forceFill([
                'items_count' => $itemsCount,
                'visibility' => $this->visibilityForItemCount((string) $set->visibility, $itemsCount, $gameKey),
            ])->save();

            if ($beforeCommit !== null) {
                $beforeCommit($set);
            }

            return $set->fresh(['grade', 'subject', 'coverMedia', 'items.options']);
        });

        $this->hubCache->invalidateForMutation(
            $gameKey,
            (int) $set->owner_id,
            (string) $set->visibility,
        );
        $this->invalidateOnlineGameCaches((int) $set->owner_id, (int) $set->getKey());

        return $set;
    }

    public function update(User $owner, ContentSet $set, array $data, array $questionFiles = [], ?callable $beforeCommit = null, ?callable $beforeWrite = null, ?string $revision = ''): ContentSet
    {
        $previousVisibility = '';
        $gameKey = $this->normalizeGameKey($data['game_key'] ?? data_get($set->config, 'game_key'));
        $this->settleNamedMedia($owner, $data);
        $uploadedCover = $this->uploadCover($owner, $data);

        if ($uploadedCover !== null) {
            $data['cover_media_uuid'] = $uploadedCover->uuid;
        }

        $write = function () use ($owner, $set, $data, $questionFiles, $gameKey, $beforeCommit, $beforeWrite, $revision, $uploadedCover, &$previousVisibility): ContentSet {
            $this->reloadLocked($set);

            if ($revision !== null) {
                $this->refuseStaleSave($set, $revision, $uploadedCover !== null);
            }

            $previousVisibility = (string) $set->visibility;

            [$subjectId, $configPatch] = $this->resolveSubjectSelection($data, (array) $set->config);
            [$gradeId, $configPatch] = $this->resolveGradeSelection($data, $configPatch);
            $configPatch = $this->mergeJeopardyBoardConfig($gameKey, $data, $configPatch);
            $configPatch = $this->mergeGroupingGround($gameKey, $data, $configPatch);

            if ($beforeWrite !== null) {
                $beforeWrite($set);
            }

            $coverMedia = $this->resolveCoverMedia($owner, $set, $data);
            $previousCover = $set->coverMedia;

            $set->forceFill([
                'grade_id' => $gradeId,
                'subject_id' => $subjectId,
                'title' => trim((string) $data['title']),
                'description' => trim((string) ($data['description'] ?? '')) ?: null,
                'cover_media_id' => $coverMedia?->getKey(),
                'language' => Localization::normalize($data['language'] ?? null) ?? Localization::defaultLocale(),
                'visibility' => $data['visibility'] === self::VISIBILITY_PUBLIC ? self::VISIBILITY_PUBLIC : self::VISIBILITY_PRIVATE,
                'config' => [
                    ...$configPatch,
                    'game_key' => $gameKey,
                    'supported_games' => [$gameKey],
                ],
            ])->save();

            if ($previousCover && (! $coverMedia || (int) $previousCover->getKey() !== (int) $coverMedia->getKey())) {
                $this->deleteMediaAsset($previousCover);
            }

            $existingItems = $set->items()
                ->with(['options.media', 'media'])
                ->get()
                ->keyBy(fn (ContentItem $item): string => (string) $item->getKey());

            if ($gameKey === self::GAME_JEOPARDY) {
                $this->syncJeopardyQuestions(
                    $owner,
                    $set,
                    array_values($data['questions'] ?? []),
                    $questionFiles,
                    $existingItems,
                );
            } elseif ($gameKey === self::GAME_MATCH_PAIRS) {
                $this->syncMatchPairs(
                    $owner,
                    $set,
                    array_values($data['questions'] ?? []),
                    $existingItems,
                );
            } elseif ($gameKey === self::GAME_GROUPING) {
                $this->syncGrouping(
                    $owner,
                    $set,
                    array_values($data['groups'] ?? []),
                    array_values($data['questions'] ?? []),
                    $existingItems,
                );
            } elseif ($gameKey === self::GAME_TICKETS) {
                $this->syncTicketsQuestions(
                    $owner,
                    $set,
                    array_values($data['questions'] ?? []),
                    $questionFiles,
                    $existingItems,
                );
            } else {
                $retainedItemIds = [];

                $questions = array_values($data['questions'] ?? []);

                foreach ($questions as $index => $question) {
                    $questionId = isset($question['id']) ? (string) $question['id'] : '';
                    $existingItem = $questionId !== '' ? $existingItems->get($questionId) : null;

                    $item = $this->refusingPurgedMedia(
                        'questions.'.$index.'.image',
                        fn (): string => $this->contentQuestionTitle($questions, $index),
                        fn (): ContentItem => $this->upsertQuestion(
                            $owner,
                            $set,
                            $question,
                            $questionFiles[$index]['image'] ?? null,
                            $index,
                            $existingItem,
                            $gameKey,
                        ),
                    );

                    $retainedItemIds[] = (int) $item->getKey();
                }

                $itemsToDelete = $set->items()
                    ->with(['options.media', 'media'])
                    ->when($retainedItemIds !== [], fn ($query) => $query->whereNotIn('id', $retainedItemIds))
                    ->get();

                foreach ($itemsToDelete as $item) {
                    if ($gameKey === self::GAME_ODD_ONE_OUT) {
                        foreach ($item->options as $option) {
                            $this->deleteMediaAsset($option->media);
                        }
                    }

                    MediaAsset::forgetQuestionImageReference(...$item->options->pluck('media_id')->all());
                    $item->options()->delete();
                    $this->deleteMediaAsset($item->media);
                    $item->delete();
                }
            }

            $itemsCount = $gameKey === self::GAME_GROUPING
                ? $set->items()->where('type', self::ITEM_GROUPING_ELEMENT)->count()
                : $set->items()->count();

            $set->forceFill([
                'items_count' => $itemsCount,
                'visibility' => $this->visibilityForItemCount((string) $set->visibility, $itemsCount, $gameKey),
            ])->save();

            if ($beforeCommit !== null) {
                $beforeCommit($set);
            }

            return $set->fresh(['grade', 'subject', 'coverMedia', 'items.options']);
        };

        try {
            $updated = DB::transaction($write);
        } catch (\Throwable $exception) {
            rescue(fn () => $this->deleteMediaAsset($uploadedCover));

            throw $exception;
        }

        $this->hubCache->invalidateForMutation(
            $gameKey,
            (int) $updated->owner_id,
            (string) $updated->visibility,
            previousVisibility: $previousVisibility,
        );
        $this->invalidateOnlineGameCaches((int) $updated->owner_id, (int) $updated->getKey());

        return $updated;
    }

    public function changeVisibility(ContentSet $set, string $visibility): void
    {
        $previousVisibility = '';

        DB::transaction(function () use ($set, $visibility, &$previousVisibility): void {
            $this->reloadLocked($set);
            $previousVisibility = (string) $set->visibility;
            $set->forceFill([
                'visibility' => $this->visibilityForItemCount($visibility, (int) $set->items_count, (string) data_get($set->config, 'game_key')),
            ])->save();
        });

        $this->hubCache->invalidateForMutation(
            $this->normalizeGameKey((string) data_get($set->config, 'game_key')),
            (int) $set->owner_id,
            (string) $set->visibility,
            previousVisibility: $previousVisibility,
        );
        $this->invalidateOnlineGameCaches((int) $set->owner_id, (int) $set->getKey());
    }

    public function changeMeta(ContentSet $set, string $title, string $description): void
    {
        DB::transaction(function () use ($set, $title, $description): void {
            $this->reloadLocked($set);
            $set->forceFill(['title' => $title, 'description' => $description])->save();
        });
    }

    /**
     * @param  Collection<int, ContentItem>  $items
     */
    public function revision(ContentSet $set, Collection $items): string
    {
        $config = (array) $set->config;
        $inOrder = [['sort_order', 'asc'], ['id', 'asc']];

        return hash_hmac(
            'sha256',
            'content-set-revision|'.json_encode([
                (string) $set->title,
                (string) $set->description,
                $set->selectedGradeIds(),
                (string) $set->gradeOtherLabel(),
                $set->subject_id ? (int) $set->subject_id : (string) ($config['subject_fallback'] ?? ''),
                (int) $set->cover_media_id,
                (string) $set->language,
                (string) $set->visibility,
                $this->comparable(Arr::only($config, self::EDITED_BOARD_KEYS)),
                $items->sortBy($inOrder)->values()->map(fn (ContentItem $item): array => [
                    (string) $item->type,
                    (string) $item->prompt,
                    (int) $item->media_id,
                    $this->comparable(Arr::only((array) $item->answer_payload, self::EDITED_ANSWER_KEYS)),
                    $item->options->sortBy($inOrder)->values()->map(fn (ContentItemOption $option): array => [
                        (string) $option->text,
                        (bool) $option->is_correct,
                        (int) $option->media_id,
                    ])->all(),
                ])->all(),
            ], JSON_THROW_ON_ERROR),
            (string) config('app.key'),
        );
    }

    private function refuseStaleSave(ContentSet $set, string $revision, bool $losesCover): void
    {
        if (hash_equals($this->revision($set, $set->items()->with('options')->get()), $revision)) {
            return;
        }

        throw ValidationException::withMessages([
            'revision' => __('games.changed.set'),
            ...($losesCover ? ['cover_image' => __('games.changed.picture')] : []),
        ]);
    }

    private function comparable(mixed $value): mixed
    {
        if (! is_array($value)) {
            return is_bool($value) ? (string) (int) $value : (string) $value;
        }

        $value = array_map($this->comparable(...), $value);

        if (array_is_list($value)) {
            return $value;
        }

        ksort($value);

        return array_filter($value, static fn (mixed $entry): bool => $entry !== '' && $entry !== []);
    }

    /**
     * Takes the row lock, so it is called inside a transaction and before anything else there.
     */
    private function reloadLocked(ContentSet $set): void
    {
        $stored = ContentSet::withTrashed()->whereKey($set->getKey())->lockForUpdate()->firstOrFail();
        $set->setRawAttributes($stored->getAttributes(), true)->unsetRelations();
    }

    /**
     * A set may only be public once it holds at least the game's own floor
     * (publicMinItems()); otherwise the requested public visibility is
     * downgraded to private. This is the authoritative gate for every save path.
     */
    public function visibilityForItemCount(string $visibility, int $itemsCount, string $gameKey): string
    {
        if ($visibility === self::VISIBILITY_PUBLIC && $itemsCount < $this->publicMinItems($gameKey)) {
            return self::VISIBILITY_PRIVATE;
        }

        return $visibility;
    }

    public function publicMinItems(string $gameKey): int
    {
        $configured = (int) config('games.'.$this->normalizeGameKey($gameKey).'.public_min_items', self::PUBLIC_MIN_ITEMS);

        return max(1, $configured);
    }

    /**
     * @return array{categories: array<int, string>, revision: string|null}
     */
    public function renameJeopardyCategory(User $owner, ContentSet $set, string $oldName, string $newName, string $revision = ''): array
    {
        if (! $this->canManage($owner, $set) || ! $this->supportsGame($set, self::GAME_JEOPARDY)) {
            throw ValidationException::withMessages([
                'category' => __('jeopardy.validation.category_invalid'),
            ]);
        }

        $oldName = $this->normalizeJeopardyCategoryName($oldName);
        $newName = $this->normalizeJeopardyCategoryName($newName);

        if ($oldName === '' || $newName === '') {
            throw ValidationException::withMessages([
                'new_name' => __('jeopardy.builder.labels.category_required'),
            ]);
        }

        $openedFromStored = false;
        $updated = DB::transaction(function () use ($set, $oldName, $newName, $revision, &$openedFromStored): ContentSet {
            /** @var ContentSet $lockedSet */
            $lockedSet = ContentSet::query()
                ->whereKey($set->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $lockedSet->loadMissing('items.options');
            $openedFromStored = hash_equals($this->revision($lockedSet, $lockedSet->items), $revision);

            $categories = collect($this->jeopardyCategories($lockedSet))
                ->map(fn ($value): string => $this->normalizeJeopardyCategoryName($value))
                ->filter()
                ->values();

            $oldKey = mb_strtolower($oldName, 'UTF-8');
            $newKey = mb_strtolower($newName, 'UTF-8');
            $found = false;

            if ($categories->contains(fn (string $category): bool => mb_strtolower($category, 'UTF-8') !== $oldKey && mb_strtolower($category, 'UTF-8') === $newKey)) {
                throw ValidationException::withMessages([
                    'new_name' => __('jeopardy.validation.category_unique'),
                ]);
            }

            $nextCategories = $categories
                ->map(function (string $category) use ($oldKey, $newName, &$found): string {
                    if (mb_strtolower($category, 'UTF-8') === $oldKey) {
                        $found = true;

                        return $newName;
                    }

                    return $category;
                })
                ->values()
                ->all();

            if (! $found) {
                throw ValidationException::withMessages([
                    'old_name' => __('jeopardy.validation.category_invalid'),
                ]);
            }

            $config = (array) $lockedSet->config;
            $config['categories'] = $nextCategories;

            $lockedSet->forceFill([
                'config' => $config,
            ])->save();

            foreach ($lockedSet->items as $item) {
                if ($item->type !== self::ITEM_JEOPARDY) {
                    continue;
                }

                $payload = is_array($item->answer_payload) ? $item->answer_payload : [];
                $category = $this->normalizeJeopardyCategoryName((string) ($payload['category'] ?? ''));

                if (mb_strtolower($category, 'UTF-8') !== $oldKey) {
                    continue;
                }

                $payload['category'] = $newName;
                $item->forceFill([
                    'answer_payload' => $payload,
                ])->save();
            }

            return $lockedSet->fresh(['grade', 'subject', 'coverMedia', 'items.options']);
        });

        $this->hubCache->invalidateForSet($updated, self::GAME_JEOPARDY);
        $this->invalidateOnlineGameCaches((int) $updated->owner_id, (int) $updated->getKey());

        return [
            'categories' => $this->jeopardyCategories($updated),
            'revision' => $openedFromStored ? $this->revision($updated, $updated->items) : null,
        ];
    }

    public function delete(ContentSet $set): bool
    {
        $ownerId = (int) $set->owner_id;
        $visibility = (string) $set->visibility;
        $gameKey = $this->normalizeGameKey(data_get($set->config, 'game_key'));
        $deleted = (bool) $set->delete();

        if ($deleted) {
            $this->hubCache->invalidateForMutation(
                $gameKey,
                $ownerId,
                $visibility,
                $ownerId,
                $visibility,
            );
            $this->invalidateOnlineGameCaches($ownerId, (int) $set->getKey());
        }

        return $deleted;
    }

    /**
     * The single flush path for the online-game caches. Every writer of
     * content_sets.visibility must call it: a set demoted to private otherwise
     * keeps backing a public room until the 2-minute TTL expires.
     */
    public function invalidateOnlineGameCaches(int $ownerId, ?int $contentSetId = null): void
    {
        if ($ownerId <= 0) {
            return;
        }

        foreach ([false, true] as $publicRoom) {
            Cache::forget(OnlineGameService::catalogCacheKey($ownerId, $publicRoom));

            if ($contentSetId && $contentSetId > 0) {
                Cache::forget(OnlineGameService::questionBundleCacheKey($contentSetId, $ownerId, $publicRoom));
            }
        }
    }

    public function canManage(?User $user, ContentSet $set): bool
    {
        if (! $user) {
            return false;
        }

        if ($set->type !== self::SET_TYPE || $set->trashed()) {
            return false;
        }

        return (int) $set->owner_id === (int) $user->getKey();
    }

    /**
     * Correct answers on the teacher-facing show page: only the set owner, except
     * that content admins keep the key on non-public sets. A public set is shared
     * with students, so staff must open it as the owner account to see the toggle;
     * JSON play payloads are unchanged.
     */
    public function canSeeAnswers(?User $viewer, ContentSet $set): bool
    {
        if (! $viewer) {
            return false;
        }

        if ($this->canManage($viewer, $set)) {
            return true;
        }

        if ($set->visibility === self::VISIBILITY_PUBLIC) {
            return false;
        }

        return $viewer->hasAdminPermission(config('admin.permissions.content_manage'))
            || $viewer->hasAdminPermission(config('admin.permissions.games_manage'));
    }

    /**
     * @return list<array{option: ContentItemOption, text: string}>
     */
    public function setPageOptions(ContentItem $item): array
    {
        $entries = $item->options
            ->sortBy([['sort_order', 'asc'], ['id', 'asc']])
            ->values()
            ->toBase()
            ->map(fn (ContentItemOption $option): array => ['option' => $option, 'text' => (string) $option->text]);

        if ($this->normalizeQuestionType((string) $item->type) !== self::ITEM_TEST) {
            return $entries->all();
        }

        $display = $this->withoutTypedOptionLetters($entries);

        if ($display->filter(fn (array $entry): bool => preg_match(self::BRACKETED_LETTER_PATTERN, $entry['text']) === 1)->count() >= 2
            || $display->contains(fn (array $entry): bool => preg_match(self::LETTER_REFERENCE_PATTERN, $entry['text']) === 1
                || preg_match(self::LETTER_REFERENCE_PAIR_PATTERN, $entry['text']) === 1
                || preg_match(self::LETTER_LIST_REFERENCE_PATTERN, $entry['text']) === 1)) {
            return $entries->all();
        }

        $bare = $display->map(fn (array $entry): string => preg_match(self::BARE_LETTER_PATTERN, $entry['text'], $match) === 1
            ? mb_strtoupper($match[1])
            : '');

        if ($bare->count() >= 2 && ! $bare->containsStrict('') && $bare->uniqueStrict()->count() === $bare->count()) {
            return $display
                ->sortBy(fn (array $entry, int $position): string => $bare[$position])
                ->values()
                ->all();
        }

        [$above, $others] = $display->partition(
            fn (array $entry): bool => preg_match(self::ABOVE_OPTION_PATTERN, $entry['text']) === 1,
        );

        return $others
            ->sortBy(fn (array $entry, int $position): string => hash_hmac(
                'sha256',
                'set-option-order|'.$item->getKey().'|'.$position,
                (string) config('app.key'),
            ))
            ->concat($above)
            ->values()
            ->all();
    }

    /**
     * @param  \Illuminate\Support\Collection<int, array{option: ContentItemOption, text: string}>  $entries
     * @return \Illuminate\Support\Collection<int, array{option: ContentItemOption, text: string}>
     */
    private function withoutTypedOptionLetters(\Illuminate\Support\Collection $entries): \Illuminate\Support\Collection
    {
        $letters = $entries
            ->map(fn (array $entry): string => preg_match(self::TYPED_OPTION_LETTER_PATTERN, $entry['text'], $match) === 1 ? mb_strtoupper($match[1]) : '')
            ->sort()
            ->values()
            ->all();
        $count = count($letters);

        if ($letters !== array_slice(['A', 'B', 'C', 'D', 'E', 'F'], 0, $count)
            && $letters !== array_slice(['А', 'Б', 'В', 'Г', 'Д', 'Е'], 0, $count)) {
            return $entries;
        }

        return $entries->map(fn (array $entry): array => [
            'option' => $entry['option'],
            'text' => (string) preg_replace(self::TYPED_OPTION_LETTER_PATTERN, '', $entry['text']),
        ]);
    }

    public function canView(?User $viewer, ContentSet $set): bool
    {
        if ($set->type !== self::SET_TYPE || $set->status !== 'published' || $set->trashed()) {
            return false;
        }

        if ($set->isPubliclyVisible()) {
            return true;
        }

        return $viewer
            && (
                (int) $set->owner_id === (int) $viewer->getKey()
                || $viewer->hasAdminPermission(config('admin.permissions.content_manage'))
                || $viewer->hasAdminPermission(config('admin.permissions.games_manage'))
            );
    }

    /**
     * The one canView() refusal the visitor can act on: the set is intact and
     * simply has not been published, so the refusal may name that cause.
     */
    public function awaitingPublication(ContentSet $set): bool
    {
        return $set->type === self::SET_TYPE
            && $set->status === 'published'
            && ! $set->trashed()
            && ! $set->isPubliclyVisible();
    }

    public function lessonContinues(Request $request, ContentSet $set): bool
    {
        return $set->type === self::SET_TYPE
            && $set->status === 'published'
            && ! $set->trashed()
            && OpenLessons::continues($request, $set);
    }

    public function supportsGame(ContentSet $set, string $gameKey): bool
    {
        $normalized = $this->normalizeGameKey($gameKey);
        $primary = data_get($set->config, 'game_key');
        $supported = collect((array) data_get($set->config, 'supported_games', []))
            ->map(fn ($value): string => $this->normalizeGameKey((string) $value))
            ->filter()
            ->values();

        if ($primary === null && $supported->isEmpty()) {
            return $normalized === self::GAME_TUG_OF_WAR;
        }

        return $this->normalizeGameKey((string) $primary) === $normalized
            || $supported->contains($normalized);
    }

    public function tugOfWarQuestions(ContentSet $set): array
    {
        $set->loadMissing([
            'items.options' => fn ($query) => $query->orderBy('sort_order'),
            'items.media',
        ]);

        return $set->items
            ->sortBy('sort_order')
            ->map(fn (ContentItem $item): ?array => $this->presentTugQuestion($item, $set))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Statements for the standalone true/false play screen. Produces the
     * legacy YesOrNo shape: {type: text|image, content, caption, answer:bool}.
     *
     * @return list<array<string, mixed>>
     */
    public function trueFalseQuestions(ContentSet $set, ?string $locale = null): array
    {
        $set->loadMissing(['items.media']);

        return $set->items
            ->sortBy('sort_order')
            ->map(fn (ContentItem $item): ?array => $this->presentTrueFalseQuestion($item, $set, $locale))
            ->filter()
            ->values()
            ->all();
    }

    public function resetTrueFalsePass(ContentSet $set, Session $session): void
    {
        $this->sessionState->forget($session, $this->trueFalseAttemptKey($set));
    }

    /**
     * Grading a boolean is only safe if it cannot be repeated: two calls with
     * both values would reveal the answer without playing. One attempt per
     * statement per pass makes the endpoint no more informative than the game
     * itself. The pass resets once every statement has been answered, so a
     * replay works without a fresh page load.
     *
     * Returns null when the statement was already answered in this pass.
     */
    /**
     * @param  array<int, bool>|null  $projectedKey
     */
    public function gradeTrueFalseAttempt(ContentSet $set, Session $session, int $questionId, bool $answer, ?array $projectedKey = null): ?bool
    {
        $key = $this->trueFalseAttemptKey($set);

        return $this->sessionState->exclusively($session, $key, function () use ($set, $session, $key, $questionId, $answer, $projectedKey): ?bool {
            $answered = array_map('intval', (array) ($this->sessionState->get($session, $key) ?? []));

            if (in_array($questionId, $answered, true)) {
                return null;
            }

            $correct = $projectedKey !== null
                ? array_key_exists($questionId, $projectedKey) && $projectedKey[$questionId] === $answer
                : $this->trueFalseAnswerIsCorrect($set, $questionId, $answer);
            $answered[] = $questionId;

            $total = $projectedKey !== null
                ? count($projectedKey)
                : $set->items()->where('type', self::ITEM_TRUE_FALSE)->count();

            if ($total > 0 && count($answered) >= $total) {
                $this->sessionState->forget($session, $key);
            } else {
                $this->sessionState->put($session, $key, $answered, $this->sessionState->sessionLifetimeSeconds());
            }

            return $correct;
        });
    }

    private function trueFalseAttemptKey(ContentSet $set): string
    {
        return 'true-false:'.$set->getKey().':answered';
    }

    /**
     * A true/false answer has only two possible values, so a digest shipped to
     * the browser would be brute-forced in two hashes. Grading therefore stays
     * on the server and the statement payload never carries the answer.
     */
    public function trueFalseAnswerIsCorrect(ContentSet $set, int $questionId, bool $answer): bool
    {
        $item = $set->items()
            ->whereKey($questionId)
            ->where('type', self::ITEM_TRUE_FALSE)
            ->first();

        if (! $item) {
            return false;
        }

        $payload = is_array($item->answer_payload) ? $item->answer_payload : [];

        if (($payload['kind'] ?? null) !== 'boolean') {
            return false;
        }

        return (bool) ($payload['correct'] ?? false) === $answer;
    }

    /**
     * @param  list<int>|null  $onlyIds
     * @return list<array<string, mixed>>
     */
    public function oddOneOutQuestions(ContentSet $set, ?string $locale = null, ?array $onlyIds = null): array
    {
        $set->loadMissing([
            'items.options' => fn ($query) => $query->orderBy('sort_order'),
            'items.options.media',
            'items.media',
        ]);

        $items = $set->items->filter(fn (ContentItem $item): bool => $this->oddOneOutItemIsPlayable($item));

        if ($onlyIds !== null) {
            $items = $items
                ->filter(fn (ContentItem $item): bool => in_array((int) $item->getKey(), $onlyIds, true))
                ->sortBy(fn (ContentItem $item): int => (int) array_search((int) $item->getKey(), $onlyIds, true));
        } else {
            $items = $items->shuffle()->take((int) config('games.odd_one_out.round_questions', 10));
        }

        return $items
            ->map(fn (ContentItem $item): array => $this->presentOddOneOutQuestion($item, $set, $locale))
            ->values()
            ->all();
    }

    /**
     * @return list<int>|null
     */
    public function openOddOneOutPassIds(ContentSet $set, Session $session): ?array
    {
        $pass = (array) ($this->sessionState->get($session, $this->oddOneOutAttemptKey($set)) ?? []);

        $served = array_map('intval', (array) ($pass['served'] ?? []));
        $answered = count((array) ($pass['answers'] ?? []));

        if ($answered === 0 || $answered >= count($served) || ($pass['submitted'] ?? false) === true) {
            return null;
        }

        return $served;
    }

    /**
     * @param  list<int>  $servedQuestionIds
     */
    public function resetOddOneOutPass(ContentSet $set, Session $session, array $servedQuestionIds = []): void
    {
        $key = $this->oddOneOutAttemptKey($set);

        if ($servedQuestionIds === []) {
            $this->sessionState->forget($session, $key);

            return;
        }

        $this->sessionState->put($session, $key, [
            'served' => array_map('intval', $servedQuestionIds),
            'opened_at' => microtime(true),
            'answers' => [],
        ], $this->sessionState->sessionLifetimeSeconds());
    }

    /**
     * @return array{correct: bool, correct_option_id: int, duration?: int}|null
     */
    public function gradeOddOneOutAttempt(ContentSet $set, Session $session, int $questionId, int $optionId): ?array
    {
        $key = $this->oddOneOutAttemptKey($set);

        return $this->sessionState->exclusively($session, $key, function () use ($set, $session, $key, $questionId, $optionId): ?array {
            $pass = (array) ($this->sessionState->get($session, $key) ?? []);
            $served = array_map('intval', (array) ($pass['served'] ?? []));
            $answers = (array) ($pass['answers'] ?? []);

            $item = in_array($questionId, $served, true)
                ? $set->items()->with('options')->whereKey($questionId)->first()
                : null;

            if (! $item instanceof ContentItem || ! $this->oddOneOutItemIsPlayable($item)) {
                throw ValidationException::withMessages([
                    'question_id' => __('validation.exists', ['attribute' => 'question id']),
                ]);
            }

            $chosen = $item->options->firstWhere('id', $optionId);

            if (! $chosen instanceof ContentItemOption) {
                throw ValidationException::withMessages([
                    'option_id' => __('validation.exists', ['attribute' => 'option id']),
                ]);
            }

            if (array_key_exists($questionId, $answers)) {
                return null;
            }

            $correctOptionId = (int) $item->options->firstWhere('is_correct', true)->getKey();
            $correct = (int) $chosen->getKey() === $correctOptionId;

            $answers[$questionId] = [
                'option_id' => $optionId,
                'correct' => $correct,
                'at' => microtime(true),
            ];

            $pass['answers'] = $answers;
            $this->sessionState->put($session, $key, $pass, $this->sessionState->sessionLifetimeSeconds());

            $graded = ['correct' => $correct, 'correct_option_id' => $correctOptionId];

            if (count($answers) >= count($served)) {
                $graded['duration'] = $this->oddOneOutPlayedSeconds($pass);
            }

            return $graded;
        });
    }

    /**
     * @return array{slug: string, level: int}|null
     */
    public function oddOneOutBoard(ContentSet $set): ?array
    {
        $source = data_get($set->config, OfficialSetImporter::SOURCE_KEY);
        $level = data_get($set->config, OfficialSetImporter::LEVEL_KEY);

        if (! is_string($source) || trim($source) === '' || ! is_string($level)) {
            return null;
        }

        if (data_get($set->config, OfficialSetImporter::RANKED_KEY) === false) {
            return null;
        }

        return self::ODD_ONE_OUT_BOARDS[$level] ?? null;
    }

    /**
     * Settles a finished round from the pass the server kept, never from the client. The
     * callback records the result and runs only for a round that is ranked.
     *
     * @param  callable(array{slug: string, level: int}, int, int): array<string, mixed>  $record
     * @return array{ranked: bool, reason: string|null, result: array<string, mixed>|null, duration: int}
     */
    public function settleOddOneOutResult(ContentSet $set, Session $session, callable $record): array
    {
        $key = $this->oddOneOutAttemptKey($set);

        return $this->sessionState->exclusively($session, $key, function () use ($set, $session, $key, $record): array {
            $pass = (array) ($this->sessionState->get($session, $key) ?? []);
            $served = (array) ($pass['served'] ?? []);
            $answers = (array) ($pass['answers'] ?? []);

            abort_if($served === [] || count($answers) < count($served), 422);
            abort_if(($pass['submitted'] ?? false) === true, 409);

            $score = count(array_filter($answers, fn (mixed $answer): bool => ($answer['correct'] ?? false) === true));
            $duration = $this->oddOneOutPlayedSeconds($pass);
            $board = $this->oddOneOutBoard($set);

            $reason = match (true) {
                $board === null => 'not_official_set',
                $score === 0 => 'no_correct_answer',
                $duration < $score * (float) config('games.odd_one_out.min_seconds_per_answer', 1.0) => 'too_fast',
                $this->oddOneOutSmallestGap($answers) < (float) config('games.odd_one_out.min_answer_gap_seconds', 0.5) => 'answers_too_close',
                default => null,
            };

            $result = null;

            if ($reason === null && $board !== null) {
                $result = $record($board, $score, $duration);
            }

            $pass['submitted'] = true;
            $this->sessionState->put($session, $key, $pass, $this->sessionState->sessionLifetimeSeconds());

            return ['ranked' => $reason === null, 'reason' => $reason, 'result' => $result, 'duration' => $duration];
        });
    }

    /**
     * @param  array<string, mixed>  $pass
     */
    private function oddOneOutPlayedSeconds(array $pass): int
    {
        $answers = (array) ($pass['answers'] ?? []);
        $openedAt = (float) ($pass['opened_at'] ?? microtime(true));
        $lastAnswerAt = $answers === []
            ? 0.0
            : max(array_map(fn (mixed $answer): float => (float) ($answer['at'] ?? 0), array_values($answers)));
        $played = $lastAnswerAt > 0.0
            ? max(0.0, $lastAnswerAt - $openedAt)
            : max(0.0, microtime(true) - $openedAt);

        return min(7200, max(1, (int) ceil($played)));
    }

    /**
     * @param  array<int|string, mixed>  $answers
     */
    private function oddOneOutSmallestGap(array $answers): float
    {
        $times = array_map(fn (mixed $answer): float => (float) ($answer['at'] ?? 0), array_values($answers));
        sort($times);

        $smallest = INF;

        for ($i = 1; $i < count($times); $i++) {
            $smallest = min($smallest, $times[$i] - $times[$i - 1]);
        }

        return $smallest;
    }

    private function oddOneOutAttemptKey(ContentSet $set): string
    {
        return 'odd-one-out:'.$set->getKey().':pass';
    }

    private function oddOneOutItemIsPlayable(ContentItem $item): bool
    {
        if ($this->normalizeQuestionType((string) $item->type) !== self::ITEM_TEST) {
            return false;
        }

        $options = $item->options->filter(fn (ContentItemOption $option): bool => trim((string) $option->text) !== '' || $option->media_id !== null);

        return $item->options->count() === 4
            && $options->count() === 4
            && $item->options->where('is_correct', true)->count() === 1;
    }

    /**
     * @return array<string, mixed>
     */
    private function presentOddOneOutQuestion(ContentItem $item, ContentSet $set, ?string $locale): array
    {
        $question = [
            'id' => (int) $item->getKey(),
            'prompt' => (string) $item->prompt,
            'options' => $item->options
                ->map(function (ContentItemOption $option) use ($set, $locale): array {
                    $presented = [
                        'id' => (int) $option->getKey(),
                        'text' => trim((string) $option->text),
                    ];

                    $optionImageUrl = $this->questionImageUrl($option->media, $set, $locale);

                    if ($optionImageUrl) {
                        $presented['imageUrl'] = $this->questionImageVariantUrl($option->media, 'small', $set, $locale) ?? $optionImageUrl;
                    } elseif ($option->media_id !== null || $this->mediaIsUnusable($option->media)) {
                        $presented['imageUnavailable'] = true;
                    }

                    return $presented;
                })
                ->shuffle()
                ->values()
                ->all(),
        ];

        $imageUrl = $this->questionImageUrl($item->media, $set, $locale);

        if ($imageUrl) {
            $question['imageUrl'] = $imageUrl;
        } elseif ($this->mediaIsUnusable($item->media)) {
            $question['imageUnavailable'] = true;
        }

        return $question;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function presentTrueFalseQuestion(ContentItem $item, ?ContentSet $set = null, ?string $locale = null): ?array
    {
        $payload = is_array($item->answer_payload) ? $item->answer_payload : [];

        if (($payload['kind'] ?? null) !== 'boolean') {
            return null;
        }

        $answer = (bool) ($payload['correct'] ?? false);
        $url = $this->questionImageUrl($item->media, $set, $locale);
        $unavailable = $url === null && $this->mediaIsUnusable($item->media);

        if (($payload['content_type'] ?? 'text') === 'image' || $url !== null || $unavailable) {
            if ($url === null) {
                $pending = $payload['pending_media_path'] ?? $payload['legacy_media'] ?? null;
                $url = is_string($pending) && trim($pending) !== '' ? trim($pending) : null;
            }

            $caption = trim((string) $item->prompt);

            if ($url === null && ! $unavailable) {
                return null;
            }

            return [
                'id' => (int) $item->getKey(),
                'type' => 'image',
                'content' => $url ?? '',
                'content_srcset' => $url === null ? '' : ($this->questionImageSrcset($item->media) ?? ''),
                'content_width' => $url === null ? 0 : (MediaAssetUrl::dimensions($item->media)[0] ?? 0),
                'content_height' => $url === null ? 0 : (MediaAssetUrl::dimensions($item->media)[1] ?? 0),
                'image_unavailable' => $url === null,
                'caption' => $caption !== '' ? $caption : null,
            ];
        }

        $prompt = trim((string) $item->prompt);

        if ($prompt === '') {
            return null;
        }

        return [
            'id' => (int) $item->getKey(),
            'type' => 'text',
            'content' => $prompt,
            'caption' => null,
        ];
    }

    public function matchPairsEditorPairs(ContentSet $set, ?string $locale = null): array
    {
        $set->loadMissing([
            'items.options' => fn ($query) => $query->orderBy('sort_order'),
            'items.options.media',
            'items.media',
        ]);

        return $set->items
            ->sortBy('sort_order')
            ->map(fn (ContentItem $item): ?array => $this->presentMatchPairEditorItem($item, $set, $locale))
            ->filter()
            ->values()
            ->all();
    }

    public function matchPairsCards(ContentSet $set, ?string $locale = null): array
    {
        $set->loadMissing([
            'items.options' => fn ($query) => $query->orderBy('sort_order'),
            'items.options.media',
            'items.media',
        ]);

        return $set->items
            ->sortBy('sort_order')
            ->map(fn (ContentItem $item): ?array => $this->presentMatchPair($item, $set, $locale))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @return array{groups: array<int, array<string, mixed>>, elements: array<int, array<string, mixed>>}
     */
    public function groupingEditorData(ContentSet $set, ?string $locale = null): array
    {
        return $this->groupingData($set, $locale, true);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, ContentItem>|null  $items
     * @return array{groups: array<int, array<string, mixed>>, elements: array<int, array<string, mixed>>}
     */
    public function groupingData(ContentSet $set, ?string $locale = null, bool $editor = false, ?\Illuminate\Support\Collection $items = null): array
    {
        $items ??= $set->items()->with('media')->orderBy('sort_order')->get();
        $groups = [];
        $elements = [];

        foreach ($items as $item) {
            $payload = is_array($item->answer_payload) ? $item->answer_payload : [];

            if ($item->type === self::ITEM_GROUPING_GROUP) {
                $groups[] = [
                    'id' => (int) $item->getKey(),
                    'key' => (string) ($payload['key'] ?? ''),
                    'name' => (string) $item->prompt,
                    'color' => (string) ($payload['color'] ?? 'emerald'),
                    'background_url' => $item->media instanceof MediaAsset
                        ? $this->questionImageVariantUrl($item->media, 'medium', $set, $locale) ?? ''
                        : GroupPicture::url($payload['picture'] ?? null),
                    'background_srcset' => $item->media instanceof MediaAsset
                        ? $this->questionImageSrcset($item->media) ?? ''
                        : GroupPicture::srcset($payload['picture'] ?? null),
                    ...($editor ? [
                        'picture' => $item->media instanceof MediaAsset ? '' : (string) GroupPicture::resolve($payload['picture'] ?? null),
                        'existing_background_uuid' => $item->media instanceof MediaAsset ? (string) $item->media->uuid : null,
                        'background_name' => $item->media instanceof MediaAsset ? (string) $item->media->original_name : '',
                    ] : []),
                ];

                continue;
            }

            if ($item->type !== self::ITEM_GROUPING_ELEMENT) {
                continue;
            }

            $type = (string) ($payload['content_type'] ?? 'text');
            $alt = trim((string) ($payload['alt'] ?? ''));
            $elements[] = [
                'id' => (int) $item->getKey(),
                'group_key' => (string) ($payload['group_key'] ?? ''),
                'type' => $type === 'image' ? 'image' : 'text',
                'text' => $type === 'text' ? (string) $item->prompt : (string) ($payload['caption'] ?? ''),
                'image_url' => $this->questionImageUrl($item->media, $set, $locale) ?? '',
                'image_thumb_url' => $this->questionImageVariantUrl($item->media, 'thumb', $set, $locale) ?? '',
                'image_srcset' => $this->questionImageSrcset($item->media) ?? '',
                'image_unavailable' => $this->mediaIsUnusable($item->media),
                ...($alt !== '' ? ['alt' => $alt] : []),
                ...($editor ? [
                    'existing_media_uuid' => $item->media instanceof MediaAsset ? (string) $item->media->uuid : null,
                    'image_name' => $item->media instanceof MediaAsset ? (string) $item->media->original_name : '',
                ] : []),
            ];
        }

        return ['groups' => $groups, 'elements' => $elements];
    }

    /**
     * @return array{questions: array<int, array<string, mixed>>, answer_salt: string}
     */
    public function barabanQuestionBundle(ContentSet $set): array
    {
        $set->loadMissing([
            'items.options' => fn ($query) => $query->orderBy('sort_order'),
            'items.options.media',
            'items.media',
        ]);

        // Answers are verified in the browser, so they are never sent in plain
        // text: each question carries salted SHA-256 digests instead. The salt is
        // regenerated per bundle so open-answer digests are not a stable target.
        $salt = bin2hex(random_bytes(16));
        $questions = [];

        foreach ($set->items->sortBy('sort_order') as $item) {
            $question = $this->presentSecureBarabanQuestion($item, $set, $salt);

            if ($question === null) {
                continue;
            }

            $questions[] = $question;
        }

        return [
            'questions' => $questions,
            'answer_salt' => $salt,
        ];
    }

    private function hashBarabanAnswer(string $salt, string $value): string
    {
        return hash('sha256', $salt.':'.$value);
    }

    public function uploadTemporaryQuestionImage(User $owner, UploadedFile $file, int|string|null $replaceMedia = null): MediaAsset
    {
        $identifier = MediaIdentifier::normalize($replaceMedia);

        if ($identifier !== null) {
            $previous = MediaIdentifier::scope(
                MediaAsset::query()
                    ->where('user_id', $owner->getKey())
                    ->where('kind', self::TEMP_QUESTION_IMAGE_KIND),
                $identifier,
            )->first();
        }

        // Both temporary upload paths store the replacement before dropping what it replaces: a
        // refused replacement must not take the picture the slot already had.
        $asset = $this->storeQuestionImage($owner, $file, self::TEMP_QUESTION_IMAGE_KIND);

        if ($previous ?? null) {
            $this->deleteMediaAsset($previous);
        }

        return $asset;
    }

    public function uploadTemporaryCoverImage(User $owner, UploadedFile $file, int|string|null $replaceMedia = null): MediaAsset
    {
        $identifier = MediaIdentifier::normalize($replaceMedia);

        if ($identifier !== null) {
            $previous = MediaIdentifier::scope(
                MediaAsset::query()
                    ->where('user_id', $owner->getKey())
                    ->where('kind', self::TEMP_COVER_IMAGE_KIND),
                $identifier,
            )->first();
        }

        $asset = $this->storeCoverImage($owner, $file, self::TEMP_COVER_IMAGE_KIND);

        if ($previous ?? null) {
            $this->deleteMediaAsset($previous);
        }

        return $asset;
    }

    public function deleteTemporaryMedia(User $owner, int|string $mediaAsset): bool
    {
        $identifier = MediaIdentifier::normalize($mediaAsset);

        if ($identifier === null) {
            return false;
        }

        $asset = MediaIdentifier::scope(
            MediaAsset::query()
                ->where('user_id', $owner->getKey())
                ->whereIn('kind', [self::TEMP_QUESTION_IMAGE_KIND, self::TEMP_COVER_IMAGE_KIND]),
            $identifier,
        )->first();

        if (! $asset) {
            return false;
        }

        return $this->purgeMediaAsset($asset);
    }

    public function pruneExpiredTemporaryMedia(\DateTimeInterface $cutoff): int
    {
        // A live builder draft outlives this window (drafts are pruned after 14
        // days, temp media after 24 hours), so an aged asset a draft still
        // references must wait for the draft prune to release it — purging it
        // breaks the resumed draft's previews and drops the image on save.
        $referenced = null;
        $deleted = 0;

        MediaAsset::query()
            ->whereIn('kind', [self::TEMP_QUESTION_IMAGE_KIND, self::TEMP_COVER_IMAGE_KIND])
            ->where('created_at', '<', $cutoff)
            ->chunkById(100, function (Collection $assets) use (&$referenced, &$deleted): void {
                $referenced ??= $this->draftReferencedMediaUuids();

                foreach ($assets as $asset) {
                    if (isset($referenced[strtolower((string) $asset->uuid)])) {
                        continue;
                    }

                    if ($this->purgeMediaAsset($asset)) {
                        $deleted++;
                    }
                }
            });

        return $deleted;
    }

    /**
     * @return array<string, true>
     */
    private function draftReferencedMediaUuids(): array
    {
        $referenced = [];

        GameBuilderDraft::query()
            ->select(['id', 'payload'])
            ->chunkById(200, function ($drafts) use (&$referenced): void {
                foreach ($drafts as $draft) {
                    preg_match_all(
                        '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i',
                        (string) $draft->getRawOriginal('payload'),
                        $matches,
                    );

                    foreach ($matches[0] as $uuid) {
                        $referenced[strtolower($uuid)] = true;
                    }
                }
            });

        return $referenced;
    }

    public function questionImageUrl(
        ?MediaAsset $asset,
        ?ContentSet $set = null,
        ?string $locale = null,
    ): ?string {
        return $this->isQuestionImage($asset) ? MediaAssetUrl::image($asset, $locale) : null;
    }

    public function questionImageVariantUrl(
        ?MediaAsset $asset,
        string $variant,
        ?ContentSet $set = null,
        ?string $locale = null,
    ): ?string {
        return $this->isQuestionImage($asset) ? MediaAssetUrl::imageVariant($asset, $variant, $locale) : null;
    }

    public function questionImageSrcset(?MediaAsset $asset): ?string
    {
        return $this->isQuestionImage($asset) ? MediaAssetUrl::srcset($asset) : null;
    }

    private function isQuestionImage(?MediaAsset $asset): bool
    {
        return $asset !== null
            && $asset->exists
            && in_array((string) $asset->kind, [self::QUESTION_IMAGE_KIND, self::TEMP_QUESTION_IMAGE_KIND], true);
    }

    public function tugOfWarDemoCatalog(?string $locale = null): array
    {
        return $this->demoCatalog->catalog($locale);
    }

    public function tugOfWarDemo(string $slug, ?string $locale = null): ?array
    {
        return $this->demoCatalog->demo($slug, $locale);
    }

    public function tugOfWarDemoRoundQuestions(string $slug, ?string $locale = null): array
    {
        return $this->demoCatalog->roundQuestions($slug, $locale);
    }

    public function tugOfWarDemoSampleQuestions(string $slug, ?string $locale = null): array
    {
        return $this->demoCatalog->sampleQuestions($slug, $locale);
    }

    public function normalizeGameKey(?string $key): string
    {
        $normalized = str_replace(['-', ' '], '_', strtolower(trim((string) $key)));

        return match ($normalized) {
            '', 'tugofwar', self::GAME_TUG_OF_WAR => self::GAME_TUG_OF_WAR,
            'wheel', 'random', self::GAME_BARABAN => self::GAME_BARABAN,
            'findpair', 'find_pair', self::GAME_MATCH_PAIRS => self::GAME_MATCH_PAIRS,
            'group', 'groups', 'guruhlash', self::GAME_GROUPING => self::GAME_GROUPING,
            'quiz', 'zakovat', 'viktorina', self::GAME_JEOPARDY => self::GAME_JEOPARDY,
            'ticket', 'bilet', 'biletlar', self::GAME_TICKETS => self::GAME_TICKETS,
            'truefalse', 'yesno', 'yes_no', 'togri_notogri', self::GAME_TRUE_FALSE => self::GAME_TRUE_FALSE,
            'oddoneout', 'odd-one-out', 'ortiqchasini_top', self::GAME_ODD_ONE_OUT => self::GAME_ODD_ONE_OUT,
            default => self::GAME_TUG_OF_WAR,
        };
    }

    public function draftKeyForGame(string $gameKey, ?ContentSet $contentSet = null): string
    {
        $normalizedGame = $this->normalizeGameKey($gameKey);

        $baseKey = 'edugames:builder:'.$normalizedGame.':draft';

        if (! $contentSet) {
            return $baseKey;
        }

        return $baseKey.':edit:'.$contentSet->uuid;
    }

    /**
     * Keys this draft used before the storage-key rename. Reads fall back to
     * these so a draft saved under the old scheme is not silently orphaned;
     * remove once no `game_builder_drafts` row carries the old prefix.
     *
     * @return list<string>
     */
    public function legacyDraftKeysForGame(string $gameKey, ?ContentSet $contentSet = null): array
    {
        $normalizedGame = $this->normalizeGameKey($gameKey);

        $baseKey = $normalizedGame === self::GAME_JEOPARDY
            ? 'edugames.games.jeopardyBuilder.v1'
            : 'edugames.games.contentBuilder.'.$normalizedGame.'.v1';

        return [$contentSet ? $baseKey.'.edit.'.$contentSet->uuid : $baseKey];
    }

    public function fastHash(string $text): string
    {
        return $this->hasher->fastHash($text);
    }

    private function createQuestion(User $owner, ContentSet $set, array $question, mixed $image, int $index, string $gameKey): ContentItem
    {
        return $this->upsertQuestion($owner, $set, $question, $image, $index, null, $gameKey);
    }

    /**
     * @param  array<int, array<string, mixed>>  $pairs
     * @param  \Illuminate\Support\Collection<string, ContentItem>|null  $existingItems
     */
    private function syncMatchPairs(
        User $owner,
        ContentSet $set,
        array $pairs,
        ?\Illuminate\Support\Collection $existingItems = null,
    ): void {
        $retainedItemIds = [];
        $existingItems ??= $set->items()
            ->with(['options.media', 'media'])
            ->get()
            ->keyBy(fn (ContentItem $item): string => (string) $item->getKey());

        foreach ($pairs as $index => $pair) {
            $pairId = isset($pair['id']) ? (string) $pair['id'] : '';
            $existingItem = $pairId !== '' ? $existingItems->get($pairId) : null;

            $item = $this->upsertMatchPair(
                $owner,
                $set,
                $pair,
                $index,
                $existingItem,
            );

            $retainedItemIds[] = (int) $item->getKey();
        }

        $itemsToDelete = $set->items()
            ->with(['options.media', 'media'])
            ->when($retainedItemIds !== [], fn ($query) => $query->whereNotIn('id', $retainedItemIds))
            ->get();

        foreach ($itemsToDelete as $item) {
            foreach ($item->options as $option) {
                $this->deleteMediaAsset($option->media);
                $option->delete();
            }

            $this->deleteMediaAsset($item->media);
            $item->delete();
        }
    }

    private function upsertMatchPair(
        User $owner,
        ContentSet $set,
        array $pair,
        int $index,
        ?ContentItem $existingItem = null,
    ): ContentItem {
        $leftType = $this->normalizeMatchPairSideType((string) ($pair['left_type'] ?? 'text'));
        $rightType = $this->normalizeMatchPairSideType((string) ($pair['right_type'] ?? 'text'));
        $leftText = $leftType === 'text' ? trim((string) ($pair['left_text'] ?? '')) : '';
        $rightText = $rightType === 'text' ? trim((string) ($pair['right_text'] ?? '')) : '';
        $leftMedia = $leftType === 'image'
            ? $this->refusingPurgedMedia(
                'questions.'.$index.'.left_image',
                fn (): string => __('games.match_pairs.builder.pair').' '.($index + 1),
                fn (): ?MediaAsset => $this->resolveMatchPairSideMedia($owner, $pair, 'left', $existingItem?->media),
            )
            : null;
        $previousLeftMedia = $existingItem?->media;
        $existingOptions = $existingItem?->options?->sortBy('sort_order')->values() ?? collect();
        /** @var ContentItemOption|null $primaryOption */
        $primaryOption = $existingOptions->shift();
        $previousRightMedia = $primaryOption?->media;
        $rightMedia = $rightType === 'image'
            ? $this->refusingPurgedMedia(
                'questions.'.$index.'.right_image',
                fn (): string => __('games.match_pairs.builder.pair').' '.($index + 1),
                fn (): ?MediaAsset => $this->resolveMatchPairSideMedia($owner, $pair, 'right', $previousRightMedia),
            )
            : null;

        $item = $existingItem ?? new ContentItem;
        $item->forceFill([
            'set_id' => $set->getKey(),
            'media_id' => $leftMedia?->getKey(),
            'type' => self::ITEM_MATCH_PAIR,
            'prompt' => $leftText,
            'language' => $set->language,
            'answer_payload' => [
                'kind' => self::ITEM_MATCH_PAIR,
                'left' => ['type' => $leftType],
                'right' => ['type' => $rightType],
            ],
            'sort_order' => $index,
        ])->save();

        if ($previousLeftMedia && (! $leftMedia || (int) $previousLeftMedia->getKey() !== (int) $leftMedia->getKey())) {
            $this->deleteMediaAsset($previousLeftMedia);
        }

        foreach ($existingOptions as $option) {
            $this->deleteMediaAsset($option->media);
            $option->delete();
        }

        $option = $primaryOption ?? new ContentItemOption;
        $option->forceFill([
            'item_id' => $item->getKey(),
            'media_id' => $rightMedia?->getKey(),
            'text' => $rightText,
            'is_correct' => true,
            'sort_order' => 0,
        ])->save();

        if ($previousRightMedia && (! $rightMedia || (int) $previousRightMedia->getKey() !== (int) $rightMedia->getKey())) {
            $this->deleteMediaAsset($previousRightMedia);
        }

        return $item->fresh(['options.media', 'media']);
    }

    private function normalizeMatchPairSideType(string $type): string
    {
        return trim(strtolower($type)) === 'image' ? 'image' : 'text';
    }

    private function resolveMatchPairSideMedia(
        User $owner,
        array $pair,
        string $side,
        ?MediaAsset $existingMedia = null,
    ): ?MediaAsset {
        $tempMedia = MediaIdentifier::fromInput($pair, $side.'_temp_image_uuid', $side.'_temp_image_id');
        if ($tempMedia !== null) {
            return $this->claimQuestionImageAsset($owner, $tempMedia);
        }

        if (filter_var($pair[$side.'_remove_image'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        $existingMediaIdentifier = MediaIdentifier::fromInput($pair, $side.'_existing_media_uuid', $side.'_existing_media_id');
        if ($existingMediaIdentifier !== null) {
            return $this->useExistingQuestionImage($owner, $existingMediaIdentifier);
        }

        return $existingMedia;
    }

    /**
     * @param  array<int, array<string, mixed>>  $groups
     * @param  array<int, array<string, mixed>>  $elements
     * @param  \Illuminate\Support\Collection<string, ContentItem>|null  $existingItems
     */
    private function syncGrouping(
        User $owner,
        ContentSet $set,
        array $groups,
        array $elements,
        ?\Illuminate\Support\Collection $existingItems = null,
    ): void {
        $retainedItemIds = [];
        $existingItems ??= $set->items()
            ->with(['options', 'media'])
            ->get()
            ->keyBy(fn (ContentItem $item): string => (string) $item->getKey());

        foreach ($groups as $index => $group) {
            $existingId = isset($group['id']) ? (string) $group['id'] : '';
            $existingItem = $existingId !== '' ? $existingItems->get($existingId) : null;
            $existingItem = $existingItem?->type === self::ITEM_GROUPING_GROUP ? $existingItem : null;
            $media = $this->refusingPurgedMedia(
                'groups.'.$index,
                fn (): string => trim((string) ($group['name'] ?? '')) ?: __('grouping.group').' '.($index + 1),
                fn (): ?MediaAsset => $this->resolveGroupingMedia(
                    $owner,
                    $group,
                    'temp_background_uuid',
                    'temp_background_id',
                    'existing_background_uuid',
                    'existing_background_id',
                    'remove_background',
                    $existingItem?->media,
                ),
            );
            $previousMedia = $existingItem?->media;
            $item = $existingItem ?? new ContentItem;

            $item->forceFill([
                'set_id' => $set->getKey(),
                'media_id' => $media?->getKey(),
                'type' => self::ITEM_GROUPING_GROUP,
                'prompt' => trim((string) ($group['name'] ?? '')),
                'language' => $set->language,
                'answer_payload' => array_filter([
                    'key' => trim((string) ($group['key'] ?? '')),
                    'color' => trim((string) ($group['color'] ?? 'emerald')),
                    'picture' => match (true) {
                        $media !== null => null,
                        array_key_exists('picture', $group) => GroupPicture::resolve($group['picture']),
                        default => data_get($existingItem?->answer_payload, 'picture'),
                    },
                ], static fn (mixed $value): bool => $value !== null),
                'sort_order' => $index,
            ])->save();
            $item->options()->delete();

            if ($previousMedia && (! $media || (int) $previousMedia->getKey() !== (int) $media->getKey())) {
                $this->deleteMediaAsset($previousMedia);
            }

            $retainedItemIds[] = (int) $item->getKey();
        }

        $groupOffset = count($groups);

        foreach ($elements as $index => $element) {
            $existingId = isset($element['id']) ? (string) $element['id'] : '';
            $existingItem = $existingId !== '' ? $existingItems->get($existingId) : null;
            $existingItem = $existingItem?->type === self::ITEM_GROUPING_ELEMENT ? $existingItem : null;
            $type = trim(strtolower((string) ($element['type'] ?? 'text'))) === 'image' ? 'image' : 'text';
            $media = $type === 'image'
                ? $this->refusingPurgedMedia(
                    'questions.'.$index.'.image',
                    fn (): string => __('grouping.element_content').' '.($index + 1),
                    fn (): ?MediaAsset => $this->resolveGroupingMedia(
                        $owner,
                        $element,
                        'temp_image_uuid',
                        'temp_image_id',
                        'existing_media_uuid',
                        'existing_media_id',
                        'remove_image',
                        $existingItem?->media,
                    ),
                )
                : null;
            $previousMedia = $existingItem?->media;
            $item = $existingItem ?? new ContentItem;
            $alt = match (true) {
                $media === null => '',
                array_key_exists('alt', $element) => trim((string) $element['alt']),
                (int) $previousMedia?->getKey() === (int) $media->getKey() => trim((string) data_get($existingItem?->answer_payload, 'alt', '')),
                default => '',
            };

            $item->forceFill([
                'set_id' => $set->getKey(),
                'media_id' => $media?->getKey(),
                'type' => self::ITEM_GROUPING_ELEMENT,
                'prompt' => $type === 'text' ? trim((string) ($element['text'] ?? '')) : '',
                'language' => $set->language,
                'answer_payload' => [
                    'group_key' => trim((string) ($element['group_key'] ?? '')),
                    'content_type' => $type,
                    'caption' => $type === 'image' ? trim((string) ($element['text'] ?? '')) : '',
                    ...($alt !== '' ? ['alt' => $alt] : []),
                ],
                'sort_order' => $groupOffset + $index,
            ])->save();
            $item->options()->delete();

            if ($previousMedia && (! $media || (int) $previousMedia->getKey() !== (int) $media->getKey())) {
                $this->deleteMediaAsset($previousMedia);
            }

            $retainedItemIds[] = (int) $item->getKey();
        }

        $itemsToDelete = $set->items()
            ->with(['options.media', 'media'])
            ->when($retainedItemIds !== [], fn ($query) => $query->whereNotIn('id', $retainedItemIds))
            ->get();

        foreach ($itemsToDelete as $item) {
            foreach ($item->options as $option) {
                $this->deleteMediaAsset($option->media);
                $option->delete();
            }

            $this->deleteMediaAsset($item->media);
            $item->delete();
        }
    }

    private function resolveGroupingMedia(
        User $owner,
        array $data,
        string $tempUuidKey,
        string $tempLegacyKey,
        string $existingUuidKey,
        string $existingLegacyKey,
        string $removeKey,
        ?MediaAsset $existingMedia = null,
    ): ?MediaAsset {
        $tempMedia = MediaIdentifier::fromInput($data, $tempUuidKey, $tempLegacyKey);
        if ($tempMedia !== null) {
            return $this->claimQuestionImageAsset($owner, $tempMedia);
        }

        if (filter_var($data[$removeKey] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        $existingMediaIdentifier = MediaIdentifier::fromInput($data, $existingUuidKey, $existingLegacyKey);
        if ($existingMediaIdentifier !== null) {
            return $this->useExistingQuestionImage($owner, $existingMediaIdentifier);
        }

        return $existingMedia;
    }

    private function upsertQuestion(
        User $owner,
        ContentSet $set,
        array $question,
        mixed $image,
        int $index,
        ?ContentItem $existingItem = null,
        ?string $gameKey = null,
    ): ContentItem {
        $type = $this->normalizeQuestionType((string) ($question['type'] ?? self::ITEM_TEST));
        $media = $this->resolveQuestionMedia($owner, $question, $image, $existingItem);
        $previousMedia = $existingItem?->media;
        $isOddOneOut = $gameKey === self::GAME_ODD_ONE_OUT;
        $previousOptions = $isOddOneOut && $existingItem
            ? $existingItem->options->sortBy('sort_order')->values()
            : collect();

        $item = $existingItem ?? new ContentItem;
        $item->forceFill([
            'set_id' => $set->getKey(),
            'media_id' => $media?->getKey(),
            'type' => $type,
            'prompt' => trim((string) ($question['prompt'] ?? '')),
            'language' => $set->language,
            'answer_payload' => $this->answerPayload($type, $question, $isOddOneOut),
            'sort_order' => $index,
        ])->save();

        if ($existingItem) {
            MediaAsset::forgetQuestionImageReference(...$previousOptions->pluck('media_id')->all());
            $existingItem->options()->delete();
        }

        if ($previousMedia && (! $media || (int) $previousMedia->getKey() !== (int) $media->getKey())) {
            $this->deleteMediaAsset($previousMedia);
        }

        $optionRows = $isOddOneOut
            ? $this->oddOneOutOptions($question)
            : $this->questionOptions($type, $question, $set->language);
        $writtenMediaIds = [];

        foreach ($optionRows as $optionIndex => $option) {
            $optionMedia = $isOddOneOut
                ? $this->resolveOptionMedia($owner, $option['input'], $previousOptions->get($optionIndex)?->media)
                : null;

            if ($isOddOneOut && $option['text'] === '' && ! $optionMedia) {
                throw ValidationException::withMessages([
                    'questions.'.$index.'.options' => __('games.validation.odd_one_out_four_items'),
                ]);
            }

            if ($optionMedia) {
                if (in_array((int) $optionMedia->getKey(), $writtenMediaIds, true)) {
                    throw ValidationException::withMessages([
                        'questions.'.$index.'.options' => __('games.validation.odd_one_out_distinct_images'),
                    ]);
                }

                $writtenMediaIds[] = (int) $optionMedia->getKey();
            }

            ContentItemOption::query()->create([
                'item_id' => $item->getKey(),
                'media_id' => $optionMedia?->getKey(),
                'text' => $option['text'],
                'is_correct' => $option['is_correct'],
                'sort_order' => $optionIndex,
            ]);
        }

        if ($isOddOneOut) {
            foreach ($previousOptions as $previousOption) {
                $previousOptionMedia = $previousOption->media;

                if ($previousOptionMedia && ! in_array((int) $previousOptionMedia->getKey(), $writtenMediaIds, true)) {
                    $this->deleteMediaAsset($previousOptionMedia);
                }
            }
        }

        return $item;
    }

    /**
     * @param  array<int, array<string, mixed>>  $questions
     * @param  array<int, array<string, mixed>>  $questionFiles
     * @param  \Illuminate\Support\Collection<string, ContentItem>|null  $existingItems
     */
    private function syncJeopardyQuestions(
        User $owner,
        ContentSet $set,
        array $questions,
        array $questionFiles = [],
        ?\Illuminate\Support\Collection $existingItems = null,
    ): void {
        $retainedItemIds = [];
        $existingItems ??= $set->items()
            ->with(['options', 'media'])
            ->get()
            ->keyBy(fn (ContentItem $item): string => (string) $item->getKey());

        foreach ($questions as $index => $question) {
            $questionId = isset($question['id']) ? (string) $question['id'] : '';
            $existingItem = $questionId !== '' ? $existingItems->get($questionId) : null;

            $item = $this->refusingPurgedMedia(
                'questions.'.$index.'.image',
                fn (): string => trim((string) ($question['category'] ?? '')).' — '.(int) ($question['points'] ?? 0),
                fn (): ContentItem => $this->upsertJeopardyQuestion(
                    $owner,
                    $set,
                    $question,
                    $questionFiles[$index]['image'] ?? null,
                    $index,
                    $existingItem,
                ),
            );

            $retainedItemIds[] = (int) $item->getKey();
        }

        $itemsToDelete = $set->items()
            ->with(['options', 'media'])
            ->when($retainedItemIds !== [], fn ($query) => $query->whereNotIn('id', $retainedItemIds))
            ->get();

        foreach ($itemsToDelete as $item) {
            $item->options()->delete();
            $this->deleteMediaAsset($item->media);
            $item->delete();
        }
    }

    private function upsertJeopardyQuestion(
        User $owner,
        ContentSet $set,
        array $question,
        mixed $image,
        int $index,
        ?ContentItem $existingItem = null,
    ): ContentItem {
        $media = $this->resolveQuestionMedia($owner, $question, $image, $existingItem);
        $previousMedia = $existingItem?->media;
        $contentType = $this->jeopardyQuestionContentType((string) ($question['content_type'] ?? 'text'));
        $item = $existingItem ?? new ContentItem;

        $item->forceFill([
            'set_id' => $set->getKey(),
            'media_id' => $media?->getKey(),
            'type' => self::ITEM_JEOPARDY,
            'prompt' => $contentType === 'text' ? trim((string) ($question['prompt'] ?? '')) : '',
            'language' => $set->language,
            'answer_payload' => [
                'kind' => self::ITEM_JEOPARDY,
                'category' => trim((string) ($question['category'] ?? '')),
                'points' => (int) ($question['points'] ?? 0),
                'content_type' => $contentType,
                'caption' => trim((string) ($question['caption'] ?? '')),
                'answer' => trim((string) ($question['answer'] ?? '')),
            ],
            'sort_order' => $index,
        ])->save();

        if ($existingItem) {
            $existingItem->options()->delete();
        }

        if ($previousMedia && (! $media || (int) $previousMedia->getKey() !== (int) $media->getKey())) {
            $this->deleteMediaAsset($previousMedia);
        }

        return $item;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function jeopardyEditorQuestions(ContentSet $set, ?string $locale = null): array
    {
        $set->loadMissing(['items.media']);

        return $set->items
            ->sortBy('sort_order')
            ->map(function (ContentItem $item) use ($set, $locale): array {
                $payload = is_array($item->answer_payload) ? $item->answer_payload : [];
                $contentType = $this->jeopardyQuestionContentType((string) ($payload['content_type'] ?? 'text'));

                return [
                    'persistedId' => (string) $item->getKey(),
                    'category' => trim((string) ($payload['category'] ?? '')),
                    'points' => (int) ($payload['points'] ?? 0),
                    'content_type' => $contentType,
                    'prompt' => $contentType === 'text' ? (string) $item->prompt : '',
                    'caption' => trim((string) ($payload['caption'] ?? '')),
                    'answer' => trim((string) ($payload['answer'] ?? '')),
                    'imageName' => $item->media?->original_name ?? '',
                    'imagePreviewUrl' => $item->media
                        ? ($this->questionImageUrl($item->media, $set, $locale) ?? '')
                        : '',
                    'existing_media_uuid' => $item->media ? (string) $item->media->uuid : '',
                    'temp_image_uuid' => '',
                    'remove_image' => false,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function jeopardyBoard(ContentSet $set, ?string $locale = null): array
    {
        $set->loadMissing(['items.media']);
        $categories = $this->jeopardyCategories($set);
        $configuredRows = $this->jeopardyRows($set);
        $pointStep = $this->jeopardyPointStep($set);

        $questions = $set->items
            ->sortBy('sort_order')
            ->map(fn (ContentItem $item): ?array => $this->jeopardyQuestionForBoard($item, $set, $locale))
            ->filter()
            ->values()
            ->all();

        $rows = $this->jeopardyDisplayRows($questions, $pointStep, $configuredRows);

        return [
            'categories' => $categories,
            'rows' => $rows,
            'maxRows' => $rows,
            'pointStep' => $pointStep,
            'questionCount' => count($questions),
            'totalPoints' => array_sum(array_map(fn (array $question): int => (int) ($question['points'] ?? 0), $questions)),
            'questions' => $questions,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $questions
     */
    private function jeopardyDisplayRows(array $questions, int $pointStep, int $configuredRows): int
    {
        if ($questions === []) {
            return 0;
        }

        $maxDetectedRow = collect($questions)
            ->map(function (array $question) use ($pointStep): int {
                $points = max(0, (int) ($question['points'] ?? 0));
                if ($points <= 0) {
                    return 0;
                }

                return max(1, (int) ceil($points / max(1, $pointStep)));
            })
            ->max();

        return max(1, min($configuredRows, (int) $maxDetectedRow));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function jeopardyQuestionForBoard(ContentItem $item, ?ContentSet $set = null, ?string $locale = null): ?array
    {
        $payload = is_array($item->answer_payload) ? $item->answer_payload : [];
        $category = trim((string) ($payload['category'] ?? ''));
        $points = (int) ($payload['points'] ?? 0);
        $contentType = $this->jeopardyQuestionContentType((string) ($payload['content_type'] ?? 'text'));
        $answer = trim((string) ($payload['answer'] ?? ''));
        $prompt = $contentType === 'text' ? trim((string) $item->prompt) : '';

        if ($category === '' || $points <= 0 || $answer === '') {
            return null;
        }

        $entry = [
            'id' => (int) $item->getKey(),
            'category' => $category,
            'points' => $points,
            'type' => $contentType,
            'content' => $prompt,
            'caption' => trim((string) ($payload['caption'] ?? '')),
            'answer' => $answer,
        ];

        $imageUrl = $this->questionImageUrl($item->media, $set, $locale);
        if ($imageUrl) {
            $entry['imageUrl'] = $imageUrl;
            $entry['imageThumbUrl'] = $this->questionImageVariantUrl($item->media, 'small', $set, $locale) ?? $imageUrl;
        } elseif ($this->mediaIsUnusable($item->media)) {
            $entry['imageUnavailable'] = true;
        }

        return $entry;
    }

    private function presentTugQuestion(ContentItem $item, ?ContentSet $set = null): ?array
    {
        $type = $this->normalizeQuestionType((string) $item->type);
        $options = $item->options
            ->sortBy('sort_order')
            ->map(fn (ContentItemOption $option): string => trim((string) $option->text))
            ->filter(fn (string $text): bool => $text !== '')
            ->values()
            ->all();
        $correctTexts = $item->options
            ->filter(fn (ContentItemOption $option): bool => (bool) $option->is_correct)
            ->map(fn (ContentItemOption $option): string => trim((string) $option->text))
            ->filter(fn (string $text): bool => $text !== '')
            ->values()
            ->all();

        if ($type === self::ITEM_TRUE_FALSE && ($options === [] || $correctTexts === [])) {
            $fallback = $this->questionOptions(self::ITEM_TRUE_FALSE, [
                'correct_bool' => (bool) data_get($item->answer_payload, 'correct', true),
            ], $item->language);

            $options = array_values(array_filter(array_map(
                static fn (array $option): string => trim((string) ($option['text'] ?? '')),
                $fallback,
            )));
            $correctTexts = array_values(array_filter(array_map(
                static fn (array $option): ?string => ! empty($option['is_correct'])
                    ? trim((string) ($option['text'] ?? ''))
                    : null,
                $fallback,
            )));
        }

        $options = $this->limitTugOptions($options, $correctTexts);

        if (trim((string) $item->prompt) === '' || $correctTexts === [] || count($options) < 2) {
            return null;
        }

        $presentedCorrect = array_values(array_intersect($correctTexts, $options));

        if ($presentedCorrect === []) {
            return null;
        }

        if ($type !== self::ITEM_TRUE_FALSE) {
            shuffle($options);
        }

        $hashes = array_values(array_unique(array_map(fn (string $text): string => $this->fastHash($text), $presentedCorrect)));

        $payload = [
            'question' => (string) $item->prompt,
            'h' => count($hashes) === 1 ? $hashes[0] : $hashes,
            'options' => $options,
        ];

        $imageUrl = $this->questionImageUrl($item->media, $set);
        if ($imageUrl) {
            $payload['imageUrl'] = $imageUrl;
        } elseif ($this->mediaIsUnusable($item->media)) {
            $payload['imageUnavailable'] = true;
        }

        return $payload;
    }

    /**
     * Deduplicate answer options and cap them at what the tug-of-war client can
     * render, always keeping the correct options so a question stored with more
     * options (e.g. created through the API) can never lose its answer.
     *
     * @param  array<int, string>  $options
     * @param  array<int, string>  $correctTexts
     * @return array<int, string>
     */
    private function limitTugOptions(array $options, array $correctTexts): array
    {
        $options = array_values(array_unique($options));

        if (count($options) <= self::TUG_MAX_OPTIONS) {
            return $options;
        }

        $kept = array_slice(
            array_values(array_filter(
                $options,
                static fn (string $option): bool => in_array($option, $correctTexts, true),
            )),
            0,
            self::TUG_MAX_OPTIONS,
        );
        $others = array_values(array_filter(
            $options,
            static fn (string $option): bool => ! in_array($option, $correctTexts, true),
        ));
        $kept = array_merge($kept, array_slice($others, 0, max(0, self::TUG_MAX_OPTIONS - count($kept))));

        return array_values(array_filter(
            $options,
            static fn (string $option): bool => in_array($option, $kept, true),
        ));
    }

    private function presentMatchPairEditorItem(
        ContentItem $item,
        ?ContentSet $set = null,
        ?string $locale = null,
    ): ?array {
        $pair = $this->presentMatchPair($item, $set, $locale);

        if ($pair === null) {
            return null;
        }

        return [
            'persistedId' => (string) $item->getKey(),
            'left_type' => (string) data_get($pair, 'left.type', 'text'),
            'left_text' => data_get($pair, 'left.type') === 'text'
                ? (string) data_get($pair, 'left.value', '')
                : '',
            'left_imageName' => (string) ($item->media?->original_name ?? ''),
            'left_imagePreviewUrl' => data_get($pair, 'left.type') === 'image'
                ? (string) data_get($pair, 'left.value', '')
                : '',
            'left_existing_media_uuid' => $item->media ? (string) $item->media->uuid : '',
            'left_temp_image_uuid' => '',
            'left_remove_image' => false,
            'right_type' => (string) data_get($pair, 'right.type', 'text'),
            'right_text' => data_get($pair, 'right.type') === 'text'
                ? (string) data_get($pair, 'right.value', '')
                : '',
            'right_imageName' => (string) (data_get($item->options->first(), 'media.original_name') ?? ''),
            'right_imagePreviewUrl' => data_get($pair, 'right.type') === 'image'
                ? (string) data_get($pair, 'right.value', '')
                : '',
            'right_existing_media_uuid' => data_get($item->options->first(), 'media')
                ? (string) data_get($item->options->first(), 'media.uuid')
                : '',
            'right_temp_image_uuid' => '',
            'right_remove_image' => false,
        ];
    }

    private function presentMatchPair(
        ContentItem $item,
        ?ContentSet $set = null,
        ?string $locale = null,
    ): ?array {
        $payload = is_array($item->answer_payload) ? $item->answer_payload : [];
        $option = $item->options->sortBy('sort_order')->first();

        if (! $option instanceof ContentItemOption) {
            return null;
        }

        $leftType = $this->normalizeMatchPairSideType((string) data_get(
            $payload,
            'left.type',
            $item->media ? 'image' : 'text',
        ));
        $rightType = $this->normalizeMatchPairSideType((string) data_get(
            $payload,
            'right.type',
            $option->media ? 'image' : 'text',
        ));
        $leftValue = $leftType === 'image'
            ? ($this->questionImageUrl($item->media, $set, $locale) ?? '')
            : trim((string) $item->prompt);
        $rightValue = $rightType === 'image'
            ? ($this->questionImageUrl($option->media, $set, $locale) ?? '')
            : trim((string) $option->text);

        $leftUnavailable = $leftType === 'image' && $leftValue === '' && $this->mediaIsUnusable($item->media);
        $rightUnavailable = $rightType === 'image' && $rightValue === '' && $this->mediaIsUnusable($option->media);

        // A refused picture keeps its pair in the game — dropping the pair would change the game
        // the author built — and the side says the picture is missing instead
        if (($leftValue === '' && ! $leftUnavailable) || ($rightValue === '' && ! $rightUnavailable)) {
            return null;
        }

        return [
            'id' => (int) $item->getKey(),
            'left' => [
                'type' => $leftType,
                'value' => $leftValue,
                'thumb' => $leftType === 'image' ? ($this->questionImageVariantUrl($item->media, 'thumb', $set, $locale) ?? $leftValue) : '',
                'name' => $leftType === 'image' ? (string) ($item->media?->displayName() ?? '') : '',
                'caption' => '',
                'image_unavailable' => $leftUnavailable,
            ],
            'right' => [
                'type' => $rightType,
                'value' => $rightValue,
                'thumb' => $rightType === 'image' ? ($this->questionImageVariantUrl($option->media, 'thumb', $set, $locale) ?? $rightValue) : '',
                'name' => $rightType === 'image' ? (string) ($option->media?->displayName() ?? '') : '',
                'caption' => '',
                'image_unavailable' => $rightUnavailable,
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function presentSecureBarabanQuestion(ContentItem $item, ?ContentSet $set, string $salt): ?array
    {
        $type = $this->normalizeQuestionType((string) $item->type);
        $prompt = trim((string) $item->prompt);

        if ($prompt === '') {
            return null;
        }

        $questionId = (string) Str::ulid();
        $publicType = $this->publicQuestionType($type);
        $imageUrl = $this->questionImageUrl($item->media, $set);

        if ($type === self::ITEM_OPEN) {
            $acceptedAnswers = $this->extractOpenAnswers($item);

            if ($acceptedAnswers === []) {
                return null;
            }

            $question = [
                'id' => $questionId,
                'type' => $publicType,
                'format' => $publicType,
                'question' => $prompt,
                'prompt' => $prompt,
                // Digest of every accepted answer, normalised the same way the
                // browser normalises what the student typed.
                'answer_hashes' => array_values(array_unique(array_map(
                    fn (string $answer): string => $this->hashBarabanAnswer(
                        $salt,
                        $this->normalizeComparableAnswer($answer),
                    ),
                    $acceptedAnswers,
                ))),
            ];

            if ($imageUrl) {
                $question['imageUrl'] = $imageUrl;
                $question['questionImage'] = $imageUrl;
            } elseif ($this->mediaIsUnusable($item->media)) {
                $question['imageUnavailable'] = true;
            }

            return $question;
        }

        $rawOptions = $this->secureBarabanOptions($item, $set, $type);

        if (count($rawOptions) < 2 || ! collect($rawOptions)->contains(fn (array $option): bool => $option['is_correct'])) {
            return null;
        }

        $clientOptions = [];
        $correctOptionIds = [];
        $gradedOptions = [];

        foreach ($rawOptions as $option) {
            $gradedOptions[] = [$option['text'], $option['media'] ?? null, $option['is_correct']];
            $optionId = (string) Str::ulid();

            if (! empty($option['is_correct'])) {
                $correctOptionIds[] = $optionId;
            }

            $clientOption = [
                'id' => $optionId,
                'text' => $option['text'],
            ];

            if (! empty($option['imageUrl'])) {
                $clientOption['imageUrl'] = $option['imageUrl'];
                $clientOption['media'] = $option['media'];
            }

            $clientOptions[] = $clientOption;
        }

        sort($gradedOptions);

        $question = [
            'id' => $questionId,
            'type' => $publicType,
            'format' => $publicType,
            'question' => $prompt,
            'prompt' => $prompt,
            'options' => $clientOptions,
            'revision' => $this->barabanGrader->revision((int) $item->getKey(), [
                $publicType,
                $prompt,
                $imageUrl ? $item->media?->uuid : null,
                $gradedOptions,
            ]),
            // Opaque one-use capability. A choice key can never travel to the
            // browser: the candidate set is visible, so any comparable digest
            // would reveal the answer before the player picks.
            'grade_token' => $this->barabanGrader->issueToken($correctOptionIds),
        ];

        if ($imageUrl) {
            $question['imageUrl'] = $imageUrl;
            $question['questionImage'] = $imageUrl;
        } elseif ($this->mediaIsUnusable($item->media)) {
            $question['imageUnavailable'] = true;
        }

        return $question;
    }

    private function answerPayload(string $type, array $question, bool $oddOneOut = false): array
    {
        if ($type === self::ITEM_JEOPARDY) {
            return [
                'kind' => self::ITEM_JEOPARDY,
                'category' => trim((string) ($question['category'] ?? '')),
                'points' => (int) ($question['points'] ?? 0),
                'content_type' => $this->jeopardyQuestionContentType((string) ($question['content_type'] ?? 'text')),
                'caption' => trim((string) ($question['caption'] ?? '')),
                'answer' => trim((string) ($question['answer'] ?? '')),
            ];
        }

        if ($type === self::ITEM_OPEN) {
            return [
                'kind' => 'open_text',
                'accepted_answers' => $this->collectAcceptedAnswers($question),
            ];
        }

        if ($type === self::ITEM_TRUE_FALSE) {
            return [
                'kind' => 'boolean',
                'correct' => filter_var($question['correct_bool'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ];
        }

        $correctOption = collect($oddOneOut ? $this->oddOneOutOptions($question) : $this->questionOptions(self::ITEM_TEST, $question, null))
            ->search(fn (array $option): bool => $option['is_correct']);

        return [
            'kind' => 'single_choice',
            'correct_option' => $correctOption === false ? 0 : $correctOption,
        ];
    }

    private function questionOptions(string $type, array $question, ?string $language): array
    {
        if (in_array($type, [self::ITEM_OPEN, self::ITEM_JEOPARDY], true)) {
            return [];
        }

        if ($type === self::ITEM_TRUE_FALSE) {
            $correct = filter_var($question['correct_bool'] ?? false, FILTER_VALIDATE_BOOLEAN);

            return [
                ['text' => __('games.true_label', [], $language), 'is_correct' => $correct],
                ['text' => __('games.false_label', [], $language), 'is_correct' => ! $correct],
            ];
        }

        $options = array_values($question['options'] ?? []);

        return collect($options)
            ->map(function (array $option, int $index) use ($question): array {
                return [
                    'text' => trim((string) ($option['text'] ?? '')),
                    'is_correct' => $index === (int) ($question['correct_option'] ?? 0),
                ];
            })
            ->filter(fn (array $option): bool => $option['text'] !== '')
            ->values()
            ->all();
    }

    private function oddOneOutOptions(array $question): array
    {
        return collect(array_values($question['options'] ?? []))
            ->map(fn (mixed $option, int $index): array => [
                'text' => trim((string) (is_array($option) ? ($option['text'] ?? '') : '')),
                'is_correct' => $index === (int) ($question['correct_option'] ?? 0),
                'input' => is_array($option) ? $option : [],
            ])
            ->filter(fn (array $option): bool => $option['text'] !== ''
                || (! filter_var($option['input']['remove_image'] ?? false, FILTER_VALIDATE_BOOLEAN)
                    && (MediaIdentifier::fromInput($option['input'], 'temp_image_uuid', 'temp_image_id') !== null
                        || MediaIdentifier::fromInput($option['input'], 'existing_media_uuid', 'existing_media_id') !== null)))
            ->values()
            ->all();
    }

    private function resolveOptionMedia(User $owner, array $option, ?MediaAsset $existingMedia = null): ?MediaAsset
    {
        $tempMedia = MediaIdentifier::fromInput($option, 'temp_image_uuid', 'temp_image_id');
        if ($tempMedia !== null) {
            return $this->refusingUnusableClaim(fn (): ?MediaAsset => $this->claimQuestionImageAsset($owner, $tempMedia));
        }

        if (filter_var($option['remove_image'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        $existingMediaIdentifier = MediaIdentifier::fromInput($option, 'existing_media_uuid', 'existing_media_id');
        if ($existingMediaIdentifier !== null) {
            return $this->refusingUnusableClaim(fn (): ?MediaAsset => $this->useExistingQuestionImage($owner, $existingMediaIdentifier));
        }

        return $existingMedia;
    }

    private function normalizeQuestionType(string $type): string
    {
        return match ($type) {
            'single_choice', self::ITEM_TEST => self::ITEM_TEST,
            'yes_no', 'true_false' => self::ITEM_TRUE_FALSE,
            'open', 'short_answer' => self::ITEM_OPEN,
            self::ITEM_JEOPARDY => self::ITEM_JEOPARDY,
            default => self::ITEM_TEST,
        };
    }

    private function publicQuestionType(string $type): string
    {
        return match ($type) {
            self::ITEM_TRUE_FALSE => self::ITEM_TRUE_FALSE,
            self::ITEM_OPEN => self::ITEM_OPEN,
            self::ITEM_JEOPARDY => self::ITEM_JEOPARDY,
            default => 'single_choice',
        };
    }

    /**
     * @return array<int, string>
     */
    public function jeopardyCategories(ContentSet $set): array
    {
        $configCategories = collect((array) data_get($set->config, 'categories', []))
            ->map(fn ($value): string => preg_replace('/\s+/u', ' ', trim((string) $value)) ?? '')
            ->filter()
            ->unique()
            ->values();

        if ($configCategories->isNotEmpty()) {
            return $configCategories->all();
        }

        return $set->items
            ->map(function (ContentItem $item): string {
                return preg_replace('/\s+/u', ' ', trim((string) data_get($item->answer_payload, 'category', ''))) ?? '';
            })
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    public function jeopardyRows(ContentSet $set): int
    {
        $minRows = (int) config('games.jeopardy.min_rows', 3);
        $maxRows = (int) config('games.jeopardy.max_rows', 8);
        $defaultRows = (int) config('games.jeopardy.default_rows', 5);
        $rows = (int) data_get($set->config, 'board_rows', $defaultRows);

        return max($minRows, min($maxRows, $rows));
    }

    public function jeopardyPointStep(ContentSet $set): int
    {
        return max(1, (int) data_get($set->config, 'point_step', config('games.jeopardy.point_step', 100)));
    }

    private function jeopardyQuestionContentType(string $type): string
    {
        return $type === 'image' ? 'image' : 'text';
    }

    /**
     * @return array<int, array{text:string, is_correct:bool, imageUrl?:string, media?:string|null}>
     */
    private function secureBarabanOptions(ContentItem $item, ?ContentSet $set, string $type): array
    {
        $rawOptions = $item->options
            ->sortBy('sort_order')
            ->map(function (ContentItemOption $option) use ($set): array {
                $entry = [
                    'text' => trim((string) $option->text),
                    'is_correct' => (bool) $option->is_correct,
                ];

                $imageUrl = $this->questionImageUrl($option->media, $set);
                if ($imageUrl) {
                    $entry['imageUrl'] = $imageUrl;
                    $entry['media'] = $option->media?->uuid;
                }

                return $entry;
            })
            ->filter(fn (array $option): bool => $option['text'] !== '' || ! empty($option['imageUrl']))
            ->values();

        if ($type === self::ITEM_TRUE_FALSE && $rawOptions->count() < 2) {
            return collect($this->questionOptions(self::ITEM_TRUE_FALSE, [
                'correct_bool' => (bool) data_get($item->answer_payload, 'correct', true),
            ], $item->language))
                ->map(fn (array $option): array => [
                    'text' => trim((string) ($option['text'] ?? '')),
                    'is_correct' => (bool) ($option['is_correct'] ?? false),
                ])
                ->filter(fn (array $option): bool => $option['text'] !== '')
                ->values()
                ->all();
        }

        return $rawOptions->all();
    }

    /**
     * @return array<int, string>
     */
    private function extractOpenAnswers(ContentItem $item): array
    {
        $answers = data_get($item->answer_payload, 'accepted_answers');

        if (is_array($answers)) {
            return array_values(array_filter(array_map(
                fn ($answer): string => trim((string) $answer),
                $answers,
            ), fn (string $answer): bool => $answer !== ''));
        }

        $single = trim((string) data_get($item->answer_payload, 'correct_answer', ''));

        return $single !== '' ? [$single] : [];
    }

    /**
     * @return array<int, string>
     */
    private function collectAcceptedAnswers(array $question): array
    {
        $answers = [];

        foreach ((array) ($question['accepted_answers'] ?? []) as $answer) {
            $normalized = trim((string) $answer);
            if ($normalized !== '') {
                $answers[] = $normalized;
            }
        }

        foreach ([
            $question['correct_answer'] ?? null,
            $question['answer'] ?? null,
        ] as $candidate) {
            $normalized = trim((string) $candidate);
            if ($normalized !== '') {
                $answers[] = $normalized;
            }
        }

        return array_values(array_unique($answers));
    }

    /**
     * Folds every apostrophe form Uzbek text uses onto the ASCII one, so an
     * answer stored as "Oʻzbekiston" still matches "O'zbekiston". U+2018 is in
     * the list because the app's own Uzbek copy is written with it.
     *
     * Mirrored verbatim by normalizeComparableAnswer() in resources/js/baraban.js;
     * the browser grades against hashes built from this output.
     */
    private function normalizeComparableAnswer(string $value): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($value)) ?? '';
        $collapsed = str_replace(['`', '‘', '’', 'ʻ', 'ʼ'], "'", $collapsed);

        return mb_strtolower($collapsed);
    }

    /**
     * @template TResult
     *
     * @param  (\Closure(): string)|null  $item
     * @param  \Closure(): TResult  $callback
     * @return TResult
     */
    private function refusingPurgedMedia(string $errorKey, ?\Closure $item, \Closure $callback): mixed
    {
        try {
            $claimed = $callback();
        } catch (PurgedMediaException) {
            throw MediaAssetReferences::gone($errorKey, $item === null ? null : $item());
        } catch (UnusableMediaException $e) {
            throw MediaAssetReferences::unusable($errorKey, $item === null ? null : $item(), $e->reason, $e->reference);
        } catch (CdnMediaRefused $e) {
            throw MediaAssetReferences::unusable($errorKey, $item === null ? null : $item(), $e->reason, $e->reference());
        } catch (\RuntimeException $exception) {
            if ($exception->getMessage() !== 'cdn_media_upload_failed') {
                throw $exception;
            }

            throw ValidationException::withMessages([$errorKey => __('uploads.image_upload_failed')]);
        }

        return $claimed instanceof MediaAsset
            ? $this->refusingUnusableMedia($errorKey, $item, $claimed)
            : $claimed;
    }

    /**
     * A stored upload the CDN will never serve cannot be saved into a game: the slot is refused
     * here, so a question is never persisted with a picture that answers 404 to everybody,
     * its owner included. A state still being processed is re-read once before it is judged.
     */
    private function refusingUnusableMedia(?string $errorKey, ?\Closure $item, MediaAsset $asset): MediaAsset
    {
        if (! MediaAssetUrl::isCdnBacked($asset)) {
            return $asset;
        }

        if ($this->awaitsCdnVerdict($asset)) {
            $asset = $this->settledCdnState($asset);
        }

        $cdn = (array) data_get($asset->metadata, 'cdn');
        $reason = MediaAssetUrl::cdnTerminalUnusable($cdn);

        if ($reason === null && ($asset->metadata['refused'] ?? false) !== true) {
            return $asset;
        }

        $reference = substr((string) ($cdn['uuid'] ?? ''), 0, 8) ?: null;

        if ($errorKey === null) {
            // The caller that knows the slot's own field re-keys this in refusingPurgedMedia().
            throw new UnusableMediaException($reason ?? 'blocked', $reference);
        }

        throw MediaAssetReferences::unusable($errorKey, $item === null ? null : $item(), $reason ?? 'blocked', $reference);
    }

    /**
     * @param  array<int, array<string, mixed>>  $questions
     */
    private function contentQuestionTitle(array $questions, int $index): string
    {
        $type = $this->normalizeQuestionType((string) ($questions[$index]['type'] ?? self::ITEM_TEST)) === self::ITEM_TRUE_FALSE
            ? self::ITEM_TRUE_FALSE
            : self::ITEM_TEST;
        $position = 0;

        foreach (array_slice($questions, 0, $index + 1) as $question) {
            $questionType = $this->normalizeQuestionType((string) ($question['type'] ?? self::ITEM_TEST)) === self::ITEM_TRUE_FALSE
                ? self::ITEM_TRUE_FALSE
                : self::ITEM_TEST;

            if ($questionType === $type) {
                $position++;
            }
        }

        return $position.'. '.__($type === self::ITEM_TRUE_FALSE ? 'games.builder.yes_no_question' : 'games.builder.test_question');
    }

    private function awaitsCdnVerdict(MediaAsset $asset): bool
    {
        return MediaAssetUrl::isCdnBacked($asset)
            && ($asset->metadata['refused'] ?? false) !== true
            && MediaAssetUrl::cdnTerminalUnusable((array) data_get($asset->metadata, 'cdn')) === null
            && ! MediaAssetUrl::cdnAssetIsServable($asset);
    }

    /**
     * One CDN read per asset per save: with image reuse the same uuid reaches many questions (CR-05).
     */
    private function settledCdnState(MediaAsset $asset): MediaAsset
    {
        return $this->refreshedCdnStates[(int) $asset->getKey()] ??= $this->mediaUploads->refreshCdnState($asset);
    }

    /**
     * Asks the CDN about every named picture it has not settled yet, before the save opens its
     * transaction: a read there would keep the set's row, and a shared lock on the picture, for a
     * network call.
     *
     * @param  array<string, mixed>  $data
     */
    private function settleNamedMedia(User $owner, array $data): void
    {
        $uuids = [];

        array_walk_recursive($data, function (mixed $value) use (&$uuids): void {
            if (is_string($value) && Str::isUuid(trim($value))) {
                $uuids[trim($value)] = true;
            }
        });

        if ($uuids === []) {
            return;
        }

        MediaAsset::query()
            ->where('user_id', $owner->getKey())
            ->whereIn('uuid', array_keys($uuids))
            ->get()
            ->filter(fn (MediaAsset $asset): bool => $this->awaitsCdnVerdict($asset))
            ->each(fn (MediaAsset $asset): MediaAsset => $this->settledCdnState($asset));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function uploadCover(User $owner, array $data): ?MediaAsset
    {
        $file = $data['cover_image'] ?? null;

        if (! $file instanceof UploadedFile || MediaIdentifier::fromInput($data, 'cover_media_uuid', 'cover_media_id') !== null) {
            return null;
        }

        return $this->refusingPurgedMedia('cover_image', null, fn (): ?MediaAsset => $this->storeCoverImage($owner, $file, self::TEMP_COVER_IMAGE_KIND));
    }

    private function resolveCoverMedia(User $owner, ContentSet $set, array $data): ?MediaAsset
    {
        $tempCover = MediaIdentifier::fromInput($data, 'cover_media_uuid', 'cover_media_id');
        if ($tempCover !== null) {
            return $this->refusingPurgedMedia('cover_image', null, fn (): ?MediaAsset => $this->claimCoverImageAsset($owner, $tempCover));
        }

        if (($data['cover_image'] ?? null) instanceof UploadedFile) {
            return $this->refusingPurgedMedia('cover_image', null, fn (): ?MediaAsset => $this->storeCoverImage($owner, $data['cover_image']));
        }

        if (filter_var($data['remove_cover_image'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        $existingCover = MediaIdentifier::fromInput($data, 'existing_cover_media_uuid', 'existing_cover_media_id');
        if ($existingCover !== null) {
            return $this->refusingPurgedMedia('cover_image', null, fn (): ?MediaAsset => $this->useExistingCoverImage($owner, $existingCover));
        }

        return $set->coverMedia;
    }

    private function resolveQuestionMedia(
        User $owner,
        array $question,
        mixed $image,
        ?ContentItem $existingItem = null,
    ): ?MediaAsset {
        if ($image instanceof UploadedFile) {
            return $this->refusingUnusableClaim(fn (): MediaAsset => $this->storeQuestionImage($owner, $image));
        }

        $tempImage = MediaIdentifier::fromInput($question, 'temp_image_uuid', 'temp_image_id');
        if ($tempImage !== null) {
            return $this->refusingUnusableClaim(fn (): ?MediaAsset => $this->claimQuestionImageAsset($owner, $tempImage));
        }

        if (filter_var($question['remove_image'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        $existingMedia = MediaIdentifier::fromInput($question, 'existing_media_uuid', 'existing_media_id');
        if ($existingMedia !== null) {
            return $this->refusingUnusableClaim(fn (): ?MediaAsset => $this->useExistingQuestionImage($owner, $existingMedia));
        }

        return $existingItem?->media;
    }

    private function claimCoverImageAsset(User $owner, int|string $identifier): ?MediaAsset
    {
        $asset = MediaIdentifier::scope(
            MediaAsset::query()
                ->where('user_id', $owner->getKey())
                ->whereIn('kind', [self::COVER_IMAGE_KIND, self::TEMP_COVER_IMAGE_KIND]),
            $identifier,
        )->lockForUpdate()->first();

        if (! $asset) {
            MediaAssetReferences::ensureNotPurged($identifier);

            return null;
        }

        if ($asset->kind !== self::COVER_IMAGE_KIND) {
            $asset->forceFill([
                'kind' => self::COVER_IMAGE_KIND,
            ])->save();
        }

        return $asset;
    }

    /**
     * The question slot's own error key is attached by the caller that knows the question's
     * title, so the claim is judged here with the generic key and re-keyed there.
     */
    private function refusingUnusableClaim(\Closure $callback): ?MediaAsset
    {
        try {
            $asset = $callback();
        } catch (CdnMediaRefused $e) {
            // A direct upload inside the save is refused on the slot that named it, never as a
            // 500 that loses the whole set
            throw new UnusableMediaException($e->reason, $e->reference());
        }

        return $asset instanceof MediaAsset ? $this->refusingUnusableMedia(null, null, $asset) : $asset;
    }

    private function claimQuestionImageAsset(User $owner, int|string $identifier): ?MediaAsset
    {
        $asset = MediaIdentifier::scope(
            MediaAsset::query()
                ->where('user_id', $owner->getKey())
                ->whereIn('kind', [self::QUESTION_IMAGE_KIND, self::TEMP_QUESTION_IMAGE_KIND]),
            $identifier,
        )->lockForUpdate()->first();

        if (! $asset) {
            MediaAssetReferences::ensureNotPurged($identifier);

            return null;
        }

        if ($asset->kind !== self::QUESTION_IMAGE_KIND) {
            $asset->forceFill([
                'kind' => self::QUESTION_IMAGE_KIND,
            ])->save();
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

        return $asset;
    }

    private function useExistingCoverImage(User $owner, int|string $identifier): ?MediaAsset
    {
        $asset = MediaIdentifier::scope(
            MediaAsset::query()
                ->where('user_id', $owner->getKey())
                ->where('kind', self::COVER_IMAGE_KIND),
            $identifier,
        )->sharedLock()->first();

        if (! $asset) {
            MediaAssetReferences::ensureNotPurged($identifier);
        }

        return $asset;
    }

    /**
     * A CDN-backed asset in a state no waiting can improve. Every reader that renders an image
     * asks this before deciding between a picture and the unavailable note.
     */
    /** @var array<int, MediaAsset> */
    private array $refreshedCdnStates = [];

    public function mediaIsUnusable(?MediaAsset $asset): bool
    {
        return $asset instanceof MediaAsset
            && MediaAssetUrl::isCdnBacked($asset)
            && MediaAssetUrl::cdnTerminalUnusable((array) data_get($asset->metadata, 'cdn')) !== null;
    }

    public function refreshCdnState(MediaAsset $asset): MediaAsset
    {
        return $this->mediaUploads->refreshCdnState($asset);
    }

    private function deleteMediaAsset(?MediaAsset $asset): void
    {
        if (! $asset) {
            return;
        }

        // The file purge is irreversible, so it must not run while the surrounding
        // update can still roll back and restore rows that point at the file.
        DB::afterCommit(fn () => $this->purgeMediaAsset($asset));
    }

    private function storeQuestionImage(
        User $owner,
        UploadedFile $file,
        string $kind = self::QUESTION_IMAGE_KIND,
    ): MediaAsset {
        return $this->discardOnRollBack($this->imageUploads->storeUploadedImage(
            refuseUnusable: true,
            user: $owner,
            file: $file,
            kind: $kind,
            visibility: 'public',
            localStore: function (array $image) use ($owner, $kind): MediaAsset {
                $directory = $kind === self::TEMP_QUESTION_IMAGE_KIND
                    ? 'content/questions/tmp'
                    : 'content/questions';
                $path = sprintf('%s/%s.%s', $directory, (string) Str::uuid(), $image['extension']);
                $stored = Storage::disk('local')->put($path, $image['binary']);

                if (! $stored) {
                    throw new \RuntimeException('Question image upload failed.');
                }

                return MediaAsset::query()->create([
                    'user_id' => $owner->getKey(),
                    'disk' => 'local',
                    'path' => $path,
                    'original_name' => $image['original_name'],
                    'mime_type' => $image['mime_type'],
                    'size_bytes' => $image['size_bytes'],
                    'kind' => $kind,
                    'metadata' => $image['metadata'],
                ]);
            },
        ));
    }

    private function storeCoverImage(
        User $owner,
        ?UploadedFile $file,
        string $kind = self::COVER_IMAGE_KIND,
    ): ?MediaAsset {
        if (! $file instanceof UploadedFile) {
            return null;
        }

        return $this->discardOnRollBack($this->imageUploads->storeUploadedImage(
            refuseUnusable: true,
            user: $owner,
            file: $file,
            kind: $kind,
            visibility: 'public',
            localStore: function (array $image) use ($owner, $kind): MediaAsset {
                $directory = $kind === self::TEMP_COVER_IMAGE_KIND
                    ? 'content/covers/tmp'
                    : 'content/covers';
                $path = sprintf(
                    '%s/%s.%s',
                    $directory,
                    (string) Str::uuid(),
                    $image['extension'],
                );

                $stored = Storage::disk('local')->put($path, $image['binary']);

                if (! $stored) {
                    throw new \RuntimeException('Cover image upload failed.');
                }

                return MediaAsset::query()->create([
                    'user_id' => $owner->getKey(),
                    'disk' => 'local',
                    'path' => $path,
                    'original_name' => $image['original_name'],
                    'mime_type' => $image['mime_type'],
                    'size_bytes' => $image['size_bytes'],
                    'kind' => $kind,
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

    private function purgeMediaAsset(MediaAsset $asset): bool
    {
        return MediaAssetReferences::purge($asset, fn (MediaAsset $row) => $this->mediaUploads->deleteAssetFile($row));
    }

    /**
     * UTF-16 code units of the text, matching the JavaScript client's
     * `charCodeAt()` semantics so both sides hash astral characters (emoji)
     * identically. ASCII/BMP text yields the same values as before.
     *
     * @return array<int, int>
     */
    /**
     * @return array{0: int|null, 1: array<string, mixed>}
     */
    private function resolveSubjectSelection(array $data, array $existingConfig = []): array
    {
        $config = $existingConfig;
        unset($config['subject_fallback']);

        $subjectValue = trim((string) ($data['subject_id'] ?? ''));

        if ($subjectValue === 'other') {
            $config['subject_fallback'] = 'other';

            return [null, $config];
        }

        if ($subjectValue === '' || ! ctype_digit($subjectValue)) {
            return [null, $config];
        }

        return [(int) $subjectValue, $config];
    }

    /**
     * @return array{0: int|null, 1: array<string, mixed>}
     */
    private function resolveGradeSelection(array $data, array $existingConfig = []): array
    {
        $config = $existingConfig;
        $rawGradeIds = $data['grade_ids'] ?? [];

        if (! is_array($rawGradeIds)) {
            $rawGradeIds = [$rawGradeIds];
        }

        if ($rawGradeIds === [] && isset($data['grade_id'])) {
            $rawGradeIds = [$data['grade_id']];
        }

        $gradeIds = collect($rawGradeIds)
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        $freeLabel = $this->normalizeGradeOther($data['grade_other'] ?? null);

        if ($gradeIds === []) {
            unset($config['grade_ids']);

            if ($freeLabel !== null) {
                $config['grade_other'] = $freeLabel;
            } else {
                unset($config['grade_other']);
            }

            return [null, $config];
        }

        // One selection wins: a caller that skipped the request rules cannot
        // leave a free label beside a real grade (O-366).
        unset($config['grade_other']);

        $config['grade_ids'] = $gradeIds;

        return [$gradeIds[0], $config];
    }

    /**
     * The free level the grade picker's Other chip writes: set-language user
     * text, trimmed, whitespace collapsed and capped at the request's own 40.
     */
    private function normalizeGradeOther(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        // Format characters (bidi overrides, zero width) would let 40 characters
        // reorder the chip row they are printed in, so they go before the cut.
        $label = (string) preg_replace('/\p{Cf}/u', '', $value);
        $label = trim((string) preg_replace('/\s+/u', ' ', $label));

        if ($label === '') {
            return null;
        }

        return mb_substr($label, 0, 40);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    /**
     * Persist a ticket set's questions. Each question is a ContentItem whose
     * answer_payload records the ticket number it belongs to, so tickets are
     * reconstructed by grouping items on `ticket` (mirrors the jeopardy sync).
     *
     * @param  array<int, array<string, mixed>>  $questions
     */
    private function syncTicketsQuestions(
        User $owner,
        ContentSet $set,
        array $questions,
        array $questionFiles = [],
        ?\Illuminate\Support\Collection $existingItems = null,
    ): void {
        $retainedItemIds = [];
        $existingItems ??= $set->items()
            ->get()
            ->keyBy(fn (ContentItem $item): string => (string) $item->getKey());

        $ticketPositions = [];

        foreach ($questions as $index => $question) {
            $questionId = isset($question['id']) ? (string) $question['id'] : '';
            $existingItem = $questionId !== '' ? $existingItems->get($questionId) : null;
            $ticket = max(1, (int) ($question['ticket'] ?? 1));
            $position = $ticketPositions[$ticket] = ($ticketPositions[$ticket] ?? 0) + 1;

            $item = $this->refusingPurgedMedia(
                'questions.'.$index.'.image',
                fn (): string => __('tickets.builder.ticket_number', ['number' => $ticket]).' · '.__('tickets.builder.question_number', ['number' => $position]),
                fn (): ContentItem => $this->upsertTicketsQuestion(
                    $owner,
                    $set,
                    $question,
                    $questionFiles[$index]['image'] ?? null,
                    $index,
                    $existingItem,
                ),
            );

            $retainedItemIds[] = (int) $item->getKey();
        }

        $itemsToDelete = $set->items()
            ->when($retainedItemIds !== [], fn ($query) => $query->whereNotIn('id', $retainedItemIds))
            ->get();

        foreach ($itemsToDelete as $item) {
            $item->options()->delete();
            $item->delete();
        }
    }

    /**
     * @param  array<string, mixed>  $question
     */
    private function upsertTicketsQuestion(
        User $owner,
        ContentSet $set,
        array $question,
        mixed $image,
        int $index,
        ?ContentItem $existingItem = null,
    ): ContentItem {
        // The optional question image reuses the shared question-media pipeline,
        // so ownership claims, temp-media promotion and removal behave exactly as
        // they do for every other game.
        $media = $this->resolveQuestionMedia($owner, $question, $image, $existingItem);
        $previousMedia = $existingItem?->media;
        $item = $existingItem ?? new ContentItem;

        $item->forceFill([
            'set_id' => $set->getKey(),
            'media_id' => $media?->getKey(),
            'type' => self::ITEM_TICKETS,
            'prompt' => trim((string) ($question['question'] ?? '')),
            'language' => $set->language,
            'answer_payload' => [
                'kind' => self::ITEM_TICKETS,
                'ticket' => max(1, (int) ($question['ticket'] ?? 1)),
                'answer' => trim((string) ($question['answer'] ?? '')),
            ],
            'sort_order' => $index,
        ])->save();

        if ($existingItem) {
            $existingItem->options()->delete();
        }

        if ($previousMedia && (! $media || (int) $previousMedia->getKey() !== (int) $media->getKey())) {
            $this->deleteMediaAsset($previousMedia);
        }

        return $item;
    }

    /**
     * Flat question list for the builder (edit page), preserving ticket grouping.
     *
     * @return array<int, array<string, mixed>>
     */
    public function ticketsEditorQuestions(ContentSet $set, ?string $locale = null): array
    {
        $set->loadMissing(['items.media']);

        return $set->items
            ->sortBy('sort_order')
            ->map(function (ContentItem $item) use ($set, $locale): array {
                $payload = is_array($item->answer_payload) ? $item->answer_payload : [];

                return [
                    'persistedId' => (string) $item->getKey(),
                    'ticket' => max(1, (int) ($payload['ticket'] ?? 1)),
                    'question' => (string) $item->prompt,
                    'answer' => trim((string) ($payload['answer'] ?? '')),
                    'imageName' => $item->media?->original_name ?? '',
                    'imagePreviewUrl' => $item->media
                        ? ($this->questionImageUrl($item->media, $set, $locale) ?? '')
                        : '',
                    'existing_media_uuid' => $item->media ? (string) $item->media->uuid : '',
                    'temp_image_uuid' => '',
                    'remove_image' => false,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Ticket board for the play/show pages: questions grouped into sequentially
     * numbered tickets, each carrying its own numbered question/answer pairs.
     *
     * @return array<string, mixed>
     */
    public function ticketsBoard(ContentSet $set, ?string $locale = null): array
    {
        $set->loadMissing(['items.media']);

        $grouped = [];

        foreach ($set->items->sortBy('sort_order') as $item) {
            if ($item->type !== self::ITEM_TICKETS) {
                continue;
            }

            $payload = is_array($item->answer_payload) ? $item->answer_payload : [];
            $question = trim((string) $item->prompt);
            $answer = trim((string) ($payload['answer'] ?? ''));

            if ($question === '' || $answer === '') {
                continue;
            }

            $ticketNumber = max(1, (int) ($payload['ticket'] ?? 1));
            $imageUrl = $this->questionImageUrl($item->media, $set, $locale) ?? '';
            $grouped[$ticketNumber][] = [
                'question' => $question,
                'answer' => $answer,
                'imageUrl' => $imageUrl,
                'imageUnavailable' => $imageUrl === '' && $this->mediaIsUnusable($item->media),
            ];
        }

        ksort($grouped);

        $tickets = [];
        $displayNumber = 0;

        foreach ($grouped as $questions) {
            $displayNumber++;
            $numbered = [];

            foreach ($questions as $position => $entry) {
                $numbered[] = [
                    'number' => $position + 1,
                    'question' => $entry['question'],
                    'answer' => $entry['answer'],
                    'imageUrl' => (string) $entry['imageUrl'],
                    'imageUnavailable' => (bool) $entry['imageUnavailable'],
                ];
            }

            $tickets[] = [
                'id' => $displayNumber,
                'number' => $displayNumber,
                'questions' => $numbered,
            ];
        }

        return [
            'tickets' => $tickets,
            'ticketCount' => count($tickets),
            'questionCount' => array_sum(array_map(
                static fn (array $ticket): int => count($ticket['questions']),
                $tickets,
            )),
        ];
    }

    private function mergeJeopardyBoardConfig(string $gameKey, array $data, array $config): array
    {
        if ($gameKey !== self::GAME_JEOPARDY) {
            return $config;
        }

        $config['board_rows'] = max(
            (int) config('games.jeopardy.min_rows', 3),
            min(
                (int) config('games.jeopardy.max_rows', 8),
                (int) ($data['board_rows'] ?? config('games.jeopardy.default_rows', 5)),
            ),
        );
        $config['point_step'] = max(1, (int) ($data['point_step'] ?? config('games.jeopardy.point_step', 100)));
        $config['categories'] = collect((array) ($data['categories'] ?? []))
            ->map(fn ($value): string => preg_replace('/\s+/u', ' ', trim((string) $value)) ?? '')
            ->filter()
            ->unique()
            ->values()
            ->all();

        return $config;
    }

    private function mergeGroupingGround(string $gameKey, array $data, array $config): array
    {
        if ($gameKey !== self::GAME_GROUPING || ! array_key_exists('ground', $data)) {
            return $config;
        }

        unset($config['ground']);
        $ground = GameBackground::known($data['ground']);

        return $ground === null ? $config : [...$config, 'ground' => $ground];
    }

    private function normalizeJeopardyCategoryName(string $value): string
    {
        return mb_substr(preg_replace('/\s+/u', ' ', trim($value)) ?? '', 0, 120);
    }
}
