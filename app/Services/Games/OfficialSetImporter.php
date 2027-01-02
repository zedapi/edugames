<?php

namespace App\Services\Games;

use App\Http\Requests\Games\ImportOfficialSetRequest;
use App\Models\ContentItem;
use App\Models\ContentItemOption;
use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Media\CdnMediaClient;
use App\Support\CdnUploadPacer;
use App\Support\MediaAssetUrl;
use App\Support\UploadPolicy;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use JsonException;
use RuntimeException;
use Throwable;

class OfficialSetImporter
{
    public const SOURCE_KEY = 'official_source';

    public const HASH_KEY = 'official_hash';

    public const COVER_HASH_KEY = 'official_cover_hash';

    public const LEVEL_KEY = 'official_level';

    public const RANKED_KEY = 'official_ranked';

    public const INDEXED_KEY = 'official_indexed';

    public const COVER_MEDIA_KEY = 'official_cover_media_id';

    public const PICTURES_KEY = 'official_pictures';

    public const STATUS_CREATE = 'create';

    public const STATUS_UPDATE = 'update';

    public const STATUS_UNCHANGED = 'unchanged';

    public const STATUS_INVALID = 'invalid';

    private const GAME_KEYS = [
        GameContentService::GAME_TUG_OF_WAR,
        GameContentService::GAME_TRUE_FALSE,
        GameContentService::GAME_MATCH_PAIRS,
        GameContentService::GAME_JEOPARDY,
        GameContentService::GAME_ODD_ONE_OUT,
        GameContentService::GAME_GROUPING,
    ];

    private const QUESTION_PICTURE_GAMES = [
        GameContentService::GAME_TUG_OF_WAR,
        GameContentService::GAME_JEOPARDY,
        GameContentService::GAME_GROUPING,
    ];

    private const LEVELS = ['easy', 'medium', 'hard'];

    private const UNNAMED_PICTURE_SOURCES = [
        'uz-grouping-animal-worlds',
        'uz-grouping-animals-home-wild',
        'uz-grouping-body-organs',
        'uz-grouping-clothes-shoes',
        'uz-grouping-colors',
        'uz-grouping-food-drinks',
        'uz-grouping-fruit-vegetables',
        'uz-grouping-habitats',
        'uz-grouping-healthy-food',
        'uz-grouping-home-kitchen',
        'uz-grouping-hygiene',
        'uz-grouping-light-sound',
        'uz-grouping-living-made',
        'uz-grouping-materials',
        'uz-grouping-music-sport',
        'uz-grouping-national',
        'uz-grouping-plant-groups',
        'uz-grouping-profession-tools',
        'uz-grouping-school-toys',
        'uz-grouping-seasons',
        'uz-grouping-shapes',
        'uz-grouping-transport-kinds',
    ];

    private const PROMPT_MAX = 160;

    private const OPTION_MAX = 60;

    private const GROUP_MIN_CARDS = 3;

    private const READY_WAIT_SECONDS = 60;

    private const READY_PAUSE_SECONDS = 5;

    private const QUESTION_SLOT = 'question';

    private ?CdnUploadPacer $pacer = null;

    private ?Closure $pictureProgress = null;

    public function __construct(private readonly GameContentService $games) {}

    public function usePacer(CdnUploadPacer $pacer): self
    {
        $this->pacer = $pacer;

        return $this;
    }

    /**
     * @param  Closure(string, int, int): void  $callback
     */
    public function onPictureProgress(Closure $callback): self
    {
        $this->pictureProgress = $callback;

        return $this;
    }

    /**
     * @return array{file: string, source: string, title: string, status: string, errors: list<string>, data: array<string, mixed>|null, hash: string|null, level: string|null, ranked: bool|null, indexed: bool|null, cover_path: string|null, cover_hash: string|null, cover_contents: string|null, picture_slots: array<int, array<int|string, string>>, pictures: array<string, array{name: string, contents: string}>, set: ContentSet|null, identity: list<array<int, mixed>>|null}
     */
    public function plan(string $file, User $owner): array
    {
        $plan = [
            'file' => $file,
            'source' => pathinfo($file, PATHINFO_FILENAME),
            'title' => '',
            'status' => self::STATUS_INVALID,
            'errors' => [],
            'data' => null,
            'hash' => null,
            'level' => null,
            'ranked' => null,
            'indexed' => null,
            'cover_path' => null,
            'cover_hash' => null,
            'cover_contents' => null,
            'picture_slots' => [],
            'pictures' => [],
            'set' => null,
            'identity' => null,
        ];

        try {
            $document = json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            $plan['errors'][] = 'Invalid JSON: '.$exception->getMessage();

            return $plan;
        }

        if (! is_array($document)) {
            $plan['errors'][] = 'The file must contain a JSON object.';

            return $plan;
        }

        $plan['title'] = is_string($document['title'] ?? null) ? $document['title'] : '';
        $errors = $this->structuralErrors($document, $plan['source']);

        if ($errors !== []) {
            $plan['errors'] = $errors;

            return $plan;
        }

        [$coverPath, $coverHash, $coverContents, $errors] = $this->coverData($file, $document);

        if ($errors !== []) {
            $plan['errors'] = $errors;

            return $plan;
        }

        [$pictureSlots, $pictures, $errors] = $this->pictureData($file, $document);

        if ($errors !== []) {
            $plan['errors'] = $errors;

            return $plan;
        }

        [$payload, $errors] = $this->builderPayload($document);

        if ($errors !== []) {
            $plan['errors'] = $errors;

            return $plan;
        }

        try {
            $data = $this->validatedPayload(
                $payload,
                $coverContents,
                $coverPath !== null ? basename($coverPath) : null,
            );
        } catch (ValidationException $exception) {
            $plan['errors'] = collect($exception->errors())
                ->flatMap(fn (array $messages, string $field): array => array_map(fn (string $message): string => $field.': '.$message, $messages))
                ->values()
                ->all();

            return $plan;
        }

        $payloadJson = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $hashed = $coverHash === null ? $payloadJson : $payloadJson."\ncover:".$coverHash;

        if ($pictureSlots !== []) {
            $hashed .= "\npictures:".json_encode($pictureSlots, JSON_THROW_ON_ERROR);
        }

        $hash = hash('sha256', $hashed);
        $existing = $this->storedSet($owner, $plan['source']);

        if ($existing?->trashed()) {
            $plan['errors'][] = 'A set with this source was deleted; restore or purge it before importing again.';

            return $plan;
        }

        $unnamed = $this->unnamedPictures($document, $plan['source'], $pictureSlots, $existing);

        if ($unnamed !== []) {
            $plan['errors'] = $unnamed;

            return $plan;
        }

        if ($existing !== null) {
            if ($data['game_key'] === GameContentService::GAME_GROUPING) {
                $plan['identity'] = $this->itemIdentity($existing);
            }

            $data = $this->withExistingItemIds($existing, $data);
        }

        $plan['data'] = $data;
        $plan['hash'] = $hash;
        $plan['ranked'] = $document['ranked'] ?? true;
        $plan['level'] = $plan['ranked'] ? $document['level'] : null;
        $plan['indexed'] = $document['indexed'] ?? true;
        $plan['cover_path'] = $coverPath;
        $plan['cover_hash'] = $coverHash;
        $plan['cover_contents'] = $coverContents;
        $plan['picture_slots'] = $pictureSlots;
        $plan['pictures'] = $pictures;
        $plan['set'] = $existing;
        $coverIsCurrent = $coverHash === null || (
            $existing !== null && $this->importedCover($existing, $coverHash) !== null
        );
        $picturesAreCurrent = $existing === null || $this->picturesAreCurrent($owner, $existing, $pictureSlots);
        $storedLevel = $existing !== null ? data_get($existing->config, self::LEVEL_KEY) : null;
        $plan['status'] = match (true) {
            $existing === null => self::STATUS_CREATE,
            is_string($storedLevel) && $storedLevel !== $plan['level'] => self::STATUS_UPDATE,
            data_get($existing->config, self::RANKED_KEY, true) !== $plan['ranked'] => self::STATUS_UPDATE,
            data_get($existing->config, self::INDEXED_KEY, true) !== $plan['indexed'] => self::STATUS_UPDATE,
            data_get($existing->config, self::HASH_KEY) === $hash && $coverIsCurrent && $picturesAreCurrent => self::STATUS_UNCHANGED,
            default => self::STATUS_UPDATE,
        };

        if ($plan['status'] === self::STATUS_UPDATE && ($unmatched = $this->unmatchedGroupArtwork($existing, $data)) !== []) {
            $plan['status'] = self::STATUS_INVALID;
            $plan['errors'] = $unmatched;
        }

        return $plan;
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  array<int, array<int|string, string>>  $slots
     * @return list<string>
     */
    private function unnamedPictures(array $document, string $source, array $slots, ?ContentSet $existing): array
    {
        if ($document['game_key'] !== GameContentService::GAME_GROUPING || ($existing === null && in_array($source, self::UNNAMED_PICTURE_SOURCES, true))) {
            return [];
        }

        $held = $existing === null ? [] : (array) data_get($existing->config, self::PICTURES_KEY);
        $errors = [];

        foreach ($slots as $index => $hashes) {
            if (! array_key_exists('alt', $document['questions'][$index]) && ! isset($held[$hashes[self::QUESTION_SLOT]])) {
                $errors[] = "questions.{$index}.alt is required for a new or replaced picture.";
            }
        }

        return $errors;
    }

    /**
     * @return list<array<int, mixed>>
     */
    private function itemIdentity(ContentSet $set): array
    {
        return $set->items()
            ->reorder('id')
            ->get(['id', 'type', 'media_id', 'answer_payload'])
            ->map(fn (ContentItem $item): array => [
                (int) $item->getKey(),
                $item->type,
                $item->media_id === null ? null : (int) $item->media_id,
                data_get($item->answer_payload, 'key'),
                data_get($item->answer_payload, 'picture'),
            ])
            ->values()
            ->all();
    }

    /**
     * Keeps a question on the item it already owns, the group rows of a grouping set apart from its cards.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withExistingItemIds(ContentSet $existing, array $data): array
    {
        $items = $existing->items()->orderBy('sort_order')->orderBy('id')->get(['id', 'type', 'answer_payload']);

        if ($data['game_key'] === GameContentService::GAME_GROUPING) {
            $groupIds = $this->groupIdsByKey($items->where('type', GameContentService::ITEM_GROUPING_GROUP));
            $cardIds = $items->where('type', GameContentService::ITEM_GROUPING_ELEMENT)->pluck('id')->values();

            foreach ($data['groups'] as $index => $group) {
                if (isset($groupIds[$group['key']])) {
                    $data['groups'][$index]['id'] = $groupIds[$group['key']];
                }
            }
        } else {
            $cardIds = $items->pluck('id')->values();
        }

        foreach (array_keys($data['questions']) as $index) {
            if (isset($cardIds[$index])) {
                $data['questions'][$index]['id'] = (int) $cardIds[$index];
            }
        }

        return $data;
    }

    /**
     * @param  Collection<int, ContentItem>  $groups
     * @return array<string, int>
     */
    private function groupIdsByKey(Collection $groups): array
    {
        return $groups
            ->groupBy(fn (ContentItem $item): string => (string) data_get($item->answer_payload, 'key', ''))
            ->filter(fn (Collection $rows, string $key): bool => $key !== '' && $rows->count() === 1)
            ->map(fn (Collection $rows): int => (int) $rows->first()->getKey())
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private function unmatchedGroupArtwork(ContentSet $existing, array $data): array
    {
        if ($data['game_key'] !== GameContentService::GAME_GROUPING) {
            return [];
        }

        $matched = array_column($data['groups'], 'id');

        return $existing->items()
            ->where('type', GameContentService::ITEM_GROUPING_GROUP)
            ->orderBy('sort_order')
            ->get()
            ->filter(fn (ContentItem $item): bool => ($item->media_id !== null || data_get($item->answer_payload, 'picture') !== null)
                && ! in_array((int) $item->getKey(), $matched, true))
            ->map(fn (ContentItem $item): string => "Review needed: the stored group \"{$item->prompt}\" has a picture but no group key in the file matches it. Move or remove the picture in the builder, then import again.")
            ->values()
            ->all();
    }

    /**
     * @param  array{source: string, status: string, data: array<string, mixed>|null, hash: string|null, level?: string|null, ranked?: bool|null, indexed?: bool|null, cover_path?: string|null, cover_hash?: string|null, cover_contents?: string|null, picture_slots?: array<int, array<int|string, string>>, pictures?: array<string, array{name: string, contents: string}>, set: ContentSet|null, identity?: list<array<int, mixed>>|null}  $plan
     */
    public function apply(User $owner, array $plan): ?ContentSet
    {
        if (! in_array($plan['status'], [self::STATUS_CREATE, self::STATUS_UPDATE], true) || $plan['data'] === null) {
            return $plan['set'];
        }

        $data = $plan['data'];
        $coverPath = $plan['cover_path'] ?? null;
        $coverHash = $plan['cover_hash'] ?? null;
        $coverContents = $plan['cover_contents'] ?? null;
        $existing = $plan['set'] instanceof ContentSet ? $plan['set'] : null;
        $temporaryCover = null;
        $pictureSlots = $plan['picture_slots'] ?? [];
        $pictures = $plan['pictures'] ?? [];

        foreach ($pictures as $pictureHash => $picture) {
            if (hash('sha256', $picture['contents']) !== $pictureHash) {
                throw new RuntimeException('The validated official picture snapshot is invalid.');
            }
        }

        if (is_string($coverPath) && is_string($coverHash) && is_string($coverContents)) {
            if (hash('sha256', $coverContents) !== $coverHash) {
                throw new RuntimeException('The validated official cover snapshot is invalid.');
            }

            $existingCover = ($existing !== null ? $this->importedCover($existing, $coverHash) : null)
                ?? $this->sharedCover($owner, $coverHash);

            if ($existingCover !== null) {
                $data['existing_cover_media_uuid'] = $existingCover->uuid;
            } else {
                $this->pace((int) $owner->getKey());
                [$data['cover_image'], $temporaryCover] = $this->temporaryUpload($coverContents, basename($coverPath));
            }
        }

        $storeOfficialKeys = function (ContentSet $set) use ($plan, $coverHash, $pictureSlots): void {
            $config = [
                ...(array) $set->config,
                self::SOURCE_KEY => $plan['source'],
                self::HASH_KEY => $plan['hash'],
                self::LEVEL_KEY => $plan['level'],
                self::RANKED_KEY => $plan['ranked'],
                self::INDEXED_KEY => $plan['indexed'],
            ];

            if (is_string($coverHash)) {
                $config[self::COVER_HASH_KEY] = $coverHash;
                $config[self::COVER_MEDIA_KEY] = $set->cover_media_id;
            }

            unset($config[self::PICTURES_KEY]);

            if ($pictureSlots !== []) {
                $config[self::PICTURES_KEY] = $this->storedPictures($set, $pictureSlots);
            }

            $set->forceFill([
                'config' => $config,
            ])->save();
        };

        $identity = $plan['identity'] ?? null;
        $refuseStalePlan = $identity === null ? null : function (ContentSet $set) use ($plan, $identity): void {
            if ($this->itemIdentity($set) !== $identity) {
                throw new RuntimeException("{$plan['source']}: the stored groups or pictures changed after the plan was made; nothing was written. Run the import again.");
            }
        };

        try {
            if ($pictureSlots !== [] || ($existing !== null && data_get($existing->config, self::PICTURES_KEY) !== null)) {
                $data = $this->withPictures($owner, (string) $plan['source'], $data, $pictureSlots, $pictures);
            }

            if ($existing !== null) {
                return $this->games->update($owner, $existing, $data, [], $storeOfficialKeys, $refuseStalePlan, revision: null);
            }

            if ($this->storedSet($owner, (string) $plan['source']) !== null) {
                throw new RuntimeException("{$plan['source']}: a set with this source appeared after the plan was made; nothing was written. Run the import again.");
            }

            return $this->games->create($owner, $data, [], $storeOfficialKeys);
        } finally {
            if (is_string($temporaryCover)) {
                @unlink($temporaryCover);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $document
     * @return list<string>
     */
    private function structuralErrors(array $document, string $fileSource): array
    {
        $errors = [];

        foreach (['source', 'game_key', 'title', 'description', 'language', 'subject_code', 'grades', 'level', 'questions'] as $key) {
            if (! array_key_exists($key, $document)) {
                $errors[] = "Missing field: {$key}.";
            }
        }

        if ($errors !== []) {
            return $errors;
        }

        foreach (['source', 'game_key', 'title', 'description', 'language', 'subject_code', 'level'] as $key) {
            if (! is_string($document[$key])) {
                $errors[] = "{$key} must be a string.";
            }
        }

        if ($errors !== []) {
            return $errors;
        }

        if (array_key_exists('cover', $document) && (! is_string($document['cover']) || trim($document['cover']) === '')) {
            $errors[] = 'cover must be a non-empty relative path.';
        }

        if ($errors !== []) {
            return $errors;
        }

        foreach (['ranked', 'indexed'] as $key) {
            if (array_key_exists($key, $document) && ! is_bool($document[$key])) {
                $errors[] = "{$key} must be true or false.";
            }
        }

        $source = $document['source'];

        if ($source !== $fileSource || preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $source) !== 1) {
            $errors[] = 'source must be kebab-case and equal the file name.';
        }

        if (! in_array($document['game_key'], self::GAME_KEYS, true)) {
            $errors[] = 'game_key must be one of: '.implode(', ', self::GAME_KEYS).'.';

            return $errors;
        }

        if (! in_array($document['level'], self::LEVELS, true)) {
            $errors[] = 'level must be one of: '.implode(', ', self::LEVELS).'.';
        }

        if (! is_array($document['grades']) || $document['grades'] === [] || array_filter($document['grades'], fn ($grade): bool => ! is_int($grade)) !== []) {
            $errors[] = 'grades must be a non-empty list of grade numbers.';
        }

        if (mb_strlen(trim((string) $document['description'])) < 20) {
            $errors[] = 'description must be at least 20 characters.';
        }

        if (! is_array($document['questions']) || ! array_is_list($document['questions']) || $document['questions'] === []) {
            $errors[] = 'questions must be a non-empty list.';

            return $errors;
        }

        if ($document['game_key'] === GameContentService::GAME_GROUPING) {
            $groupErrors = $this->groupErrors($document);

            if ($groupErrors !== []) {
                return [...$errors, ...$groupErrors];
            }
        }

        return [...$errors, ...$this->questionErrors($document)];
    }

    /**
     * @param  array<string, mixed>  $document
     * @return list<string>
     */
    private function groupErrors(array $document): array
    {
        $groups = $document['groups'] ?? null;
        $min = (int) config('games.grouping.min_groups', 2);
        $max = (int) config('games.grouping.max_groups', 8);

        if (! is_array($groups) || ! array_is_list($groups) || count($groups) < $min || count($groups) > $max) {
            return ["groups must be a list of {$min} to {$max} groups."];
        }

        $errors = [];
        $keys = [];

        foreach ($groups as $index => $group) {
            $at = 'groups.'.$index;

            if (! is_array($group) || ! is_string($group['key'] ?? null) || ! is_string($group['name'] ?? null)) {
                $errors[] = "{$at} must hold a key and a name.";

                continue;
            }

            $key = trim($group['key']);

            if (preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $key) !== 1) {
                $errors[] = "{$at}.key must be kebab-case.";
            } elseif (in_array($key, $keys, true)) {
                $errors[] = "{$at}.key duplicates an earlier group.";
            }

            $keys[] = $key;
            $name = trim(preg_replace('/\s+/u', ' ', $group['name']) ?? '');

            if ($name === '' || mb_strlen($name) > self::OPTION_MAX) {
                $errors[] = "{$at}.name must be 1-".self::OPTION_MAX.' characters.';
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $document
     * @return list<string>
     */
    private function questionErrors(array $document): array
    {
        $errors = [];
        $seen = [];
        $gameKey = $document['game_key'];

        if ($gameKey === GameContentService::GAME_GROUPING) {
            return $this->elementErrors($document);
        }

        foreach ($document['questions'] as $index => $question) {
            $at = 'questions.'.$index;

            if (! is_array($question)) {
                $errors[] = "{$at} must be an object.";

                continue;
            }

            if (array_key_exists('image', $question)) {
                if (! in_array($gameKey, self::QUESTION_PICTURE_GAMES, true)) {
                    $errors[] = "{$at}.image is allowed only in a tug_of_war, jeopardy or grouping set.";
                } elseif (! is_string($question['image']) || trim($question['image']) === '') {
                    $errors[] = "{$at}.image must be a non-empty relative path.";
                }
            }

            $nonText = array_keys(array_filter($question, fn ($value, $field): bool => in_array($field, ['prompt', 'left', 'right', 'answer', 'category'], true) && ! is_string($value), ARRAY_FILTER_USE_BOTH));

            if ($nonText !== []) {
                $errors[] = "{$at}.".implode(', ', $nonText).' must be text.';

                continue;
            }

            $key = $gameKey === GameContentService::GAME_MATCH_PAIRS ? 'left' : 'prompt';
            $text = trim((string) ($question[$key] ?? ''));

            if ($text === '' || mb_strlen($text) > self::PROMPT_MAX) {
                $errors[] = "{$at}.{$key} must be 1-".self::PROMPT_MAX.' characters.';
            }

            // The prompt of an odd-one-out set is the fixed instruction; the four items are the question.
            $normalized = $gameKey === GameContentService::GAME_ODD_ONE_OUT
                ? $this->itemSetKey($question)
                : mb_strtolower(preg_replace('/\s+/u', ' ', $text) ?? $text);

            if ($normalized !== null && isset($seen[$normalized])) {
                $errors[] = $gameKey === GameContentService::GAME_ODD_ONE_OUT
                    ? "{$at}.options duplicates questions.{$seen[$normalized]}."
                    : "{$at}.{$key} duplicates questions.{$seen[$normalized]}.";
            }

            if ($normalized !== null) {
                $seen[$normalized] = $index;
            }

            $errors = [...$errors, ...match ($gameKey) {
                GameContentService::GAME_TUG_OF_WAR, GameContentService::GAME_ODD_ONE_OUT => $this->testErrors($question, $at, $gameKey === GameContentService::GAME_ODD_ONE_OUT),
                GameContentService::GAME_TRUE_FALSE => is_bool($question['correct'] ?? null) ? [] : ["{$at}.correct must be true or false."],
                GameContentService::GAME_MATCH_PAIRS => $this->shortTextErrors($question, ['right'], $at),
                GameContentService::GAME_JEOPARDY => $this->shortTextErrors($question, ['answer'], $at),
                default => [],
            }];
        }

        if ($gameKey === GameContentService::GAME_MATCH_PAIRS) {
            $rights = array_map(fn ($question): string => mb_strtolower(trim((string) ($question['right'] ?? ''))), $document['questions']);

            if (count($rights) !== count(array_unique($rights))) {
                $errors[] = 'Every match pair needs a distinct right side.';
            }
        }

        if ($gameKey === GameContentService::GAME_JEOPARDY) {
            $errors = [...$errors, ...$this->boardErrors($document)];
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $document
     * @return list<string>
     */
    private function elementErrors(array $document): array
    {
        $errors = [];
        $seen = [];
        $counts = [];
        $described = [];
        $keys = array_map(fn (array $group): string => trim((string) $group['key']), $document['groups']);
        $names = array_map(fn (array $group): string => trim(preg_replace('/\s+/u', ' ', (string) $group['name']) ?? ''), $document['groups']);

        foreach ($document['questions'] as $index => $element) {
            $at = 'questions.'.$index;

            if (! is_array($element)) {
                $errors[] = "{$at} must be an object.";

                continue;
            }

            $group = is_string($element['group'] ?? null) ? trim($element['group']) : '';

            if (! in_array($group, $keys, true)) {
                $errors[] = "{$at}.group is not one of the group keys.";
            }

            $counts[$group] = ($counts[$group] ?? 0) + 1;
            $hasImage = array_key_exists('image', $element);
            $hasText = array_key_exists('text', $element);

            if ($hasImage === $hasText) {
                $errors[] = "{$at} must carry either an image or a text.";

                continue;
            }

            if ($hasImage && (! is_string($element['image']) || trim($element['image']) === '')) {
                $errors[] = "{$at}.image must be a non-empty relative path.";

                continue;
            }

            if ($hasText && (! is_string($element['text']) || trim($element['text']) === '' || mb_strlen(trim($element['text'])) > self::OPTION_MAX)) {
                $errors[] = "{$at}.text must be 1-".self::OPTION_MAX.' characters.';

                continue;
            }

            $card = $hasImage
                ? 'image:'.trim((string) $element['image'])
                : 'text:'.mb_strtolower(trim((string) $element['text']));

            if (isset($seen[$card])) {
                $errors[] = "{$at} duplicates questions.{$seen[$card]}.";
            }

            $seen[$card] = $index;

            if (array_key_exists('alt', $element)) {
                $errors = [...$errors, ...$this->altErrors($element['alt'], $hasImage, $names, $described, $index)];
            }
        }

        foreach ($keys as $key) {
            if (($counts[$key] ?? 0) < self::GROUP_MIN_CARDS) {
                $errors[] = "Group {$key} needs at least ".self::GROUP_MIN_CARDS.' cards.';
            }
        }

        return $errors;
    }

    /**
     * @param  list<string>  $names
     * @param  array<string, int>  $described
     * @return list<string>
     */
    private function altErrors(mixed $alt, bool $hasImage, array $names, array &$described, int $index): array
    {
        $at = "questions.{$index}.alt";

        if (! $hasImage) {
            return ["{$at} belongs to a picture card only."];
        }

        $alt = is_string($alt) ? trim(preg_replace('/\s+/u', ' ', $alt) ?? '') : '';

        if ($alt === '' || mb_strlen($alt) > self::PROMPT_MAX) {
            return ["{$at} must be 1-".self::PROMPT_MAX.' characters.'];
        }

        foreach ($names as $name) {
            if (preg_match('/(?<![\p{L}\p{N}\'])'.preg_quote($name, '/').'(?![\p{L}\p{N}\'])/iu', $alt) === 1) {
                return ["{$at} names the group {$name} and would give the answer away."];
            }
        }

        $key = mb_strtolower($alt);

        if (isset($described[$key])) {
            return ["{$at} duplicates questions.{$described[$key]}.alt."];
        }

        $described[$key] = $index;

        return [];
    }

    /**
     * @param  array<string, mixed>  $question
     */
    private function itemSetKey(array $question): ?string
    {
        $options = $question['options'] ?? null;

        if (! is_array($options) || array_filter($options, fn ($option): bool => $this->optionText($option) === null) !== []) {
            return null;
        }

        $items = array_map(fn ($option): string => mb_strtolower(trim((string) $this->optionText($option))), $options);
        sort($items);

        return implode("\n", $items);
    }

    /**
     * @param  array<string, mixed>  $question
     * @return list<string>
     */
    private function testErrors(array $question, string $at, bool $allowsPictures): array
    {
        $options = $question['options'] ?? null;

        if (! is_array($options) || count($options) !== 4) {
            return ["{$at}.options must hold exactly 4 answers."];
        }

        $objects = array_filter($options, fn ($option): bool => is_array($option));

        if ($objects !== [] && ! $allowsPictures) {
            return ["{$at}.options may carry pictures only in an odd_one_out set."];
        }

        foreach ($objects as $position => $object) {
            if (count($object) !== 2 || ! is_string($object['text'] ?? null) || ! is_string($object['image'] ?? null) || trim($object['image']) === '') {
                return ["{$at}.options.{$position} must be text or an object with a text and a non-empty image path."];
            }
        }

        if (array_filter($options, fn ($option): bool => $this->optionText($option) === null) !== []) {
            return ["{$at}.options must all be text."];
        }

        $errors = [];
        $texts = array_map(fn ($option): string => trim((string) $this->optionText($option)), $options);

        if ($objects !== [] && count($objects) !== 4) {
            $errors[] = "{$at}.options must either all carry a picture or none.";
        }

        foreach ($texts as $position => $option) {
            if ($option === '' || mb_strlen($option) > self::OPTION_MAX) {
                $errors[] = "{$at}.options.{$position} must be 1-".self::OPTION_MAX.' characters.';
            }
        }

        if (count(array_unique(array_map('mb_strtolower', $texts))) !== 4) {
            $errors[] = "{$at}.options must be distinct.";
        }

        $correct = $question['correct_option'] ?? null;

        if (! is_int($correct) || $correct < 0 || $correct > 3) {
            $errors[] = "{$at}.correct_option must be 0-3.";
        }

        return $errors;
    }

    private function optionText(mixed $option): ?string
    {
        $text = is_array($option) ? ($option['text'] ?? null) : $option;

        return is_string($text) ? $text : null;
    }

    /**
     * @param  array<string, mixed>  $question
     * @param  list<string>  $keys
     * @return list<string>
     */
    private function shortTextErrors(array $question, array $keys, string $at): array
    {
        $errors = [];

        foreach ($keys as $key) {
            $value = trim((string) ($question[$key] ?? ''));

            if ($value === '' || mb_strlen($value) > self::OPTION_MAX) {
                $errors[] = "{$at}.{$key} must be 1-".self::OPTION_MAX.' characters.';
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $document
     * @return list<string>
     */
    private function boardErrors(array $document): array
    {
        $rows = $document['board_rows'] ?? null;
        $step = $document['point_step'] ?? null;
        $categories = $document['categories'] ?? null;

        if (! is_int($rows) || ! is_int($step) || $step < 1 || ! is_array($categories) || $categories === [] || array_filter($categories, fn ($category): bool => ! is_string($category)) !== []) {
            return ['A jeopardy set needs board_rows, point_step and categories.'];
        }

        $errors = [];

        if (count($document['questions']) !== $rows * count($categories)) {
            $errors[] = 'A jeopardy board needs exactly board_rows × categories questions.';
        }

        $cells = [];

        foreach ($document['questions'] as $index => $question) {
            $category = (string) ($question['category'] ?? '');
            $points = $question['points'] ?? null;

            if (! in_array($category, $categories, true)) {
                $errors[] = "questions.{$index}.category is not one of the board categories.";
            }

            if (! is_int($points) || $points % $step !== 0 || $points < $step || $points > $step * $rows) {
                $errors[] = "questions.{$index}.points must be a multiple of point_step within the board.";
            }

            $cell = $category.'|'.(is_int($points) ? $points : '');

            if (isset($cells[$cell])) {
                $errors[] = "questions.{$index} repeats the board cell of questions.{$cells[$cell]}.";
            }

            $cells[$cell] = $index;
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $document
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private function builderPayload(array $document): array
    {
        $errors = [];
        $subjects = EducationSubject::query()->where('code', (string) $document['subject_code'])->pluck('id');

        if ($subjects->count() !== 1) {
            $errors[] = "subject_code {$document['subject_code']} must match exactly one subject.";
        }

        $numbers = array_values(array_unique($document['grades']));
        $rows = EducationGrade::query()->whereIn('number', $numbers)->orderBy('number')->get(['id', 'number']);
        $grades = $rows->pluck('id');

        if ($rows->count() !== count($numbers) || $rows->pluck('number')->unique()->count() !== count($numbers)) {
            $errors[] = 'Every grade number must match exactly one row in education_grades.';
        }

        $payload = [
            'game_key' => $document['game_key'],
            'title' => trim((string) $document['title']),
            'description' => trim((string) $document['description']),
            'language' => (string) $document['language'],
            'subject_id' => (string) $subjects->first(),
            'grade_ids' => $grades->map(fn ($id): int => (int) $id)->all(),
            'visibility' => GameContentService::VISIBILITY_PUBLIC,
            'questions' => array_map(fn (array $question): array => $this->builderQuestion($document['game_key'], $question), $document['questions']),
        ];

        if ($document['game_key'] === GameContentService::GAME_GROUPING) {
            $payload['groups'] = array_map(fn (array $group): array => [
                'key' => trim((string) $group['key']),
                'name' => trim(preg_replace('/\s+/u', ' ', (string) $group['name']) ?? ''),
                'color' => (string) ($group['color'] ?? ''),
            ], $document['groups']);
        }

        if ($document['game_key'] === GameContentService::GAME_JEOPARDY) {
            $payload['board_rows'] = $document['board_rows'];
            $payload['point_step'] = $document['point_step'];
            $payload['categories'] = array_values($document['categories']);
        }

        return [$payload, $errors];
    }

    /**
     * @param  array<string, mixed>  $question
     * @return array<string, mixed>
     */
    private function builderQuestion(string $gameKey, array $question): array
    {
        return match ($gameKey) {
            GameContentService::GAME_TRUE_FALSE => [
                'type' => GameContentService::ITEM_TRUE_FALSE,
                'prompt' => trim((string) $question['prompt']),
                'correct_bool' => (bool) $question['correct'],
            ],
            GameContentService::GAME_MATCH_PAIRS => [
                'left_type' => 'text',
                'left_text' => trim((string) $question['left']),
                'right_type' => 'text',
                'right_text' => trim((string) $question['right']),
            ],
            GameContentService::GAME_GROUPING => $this->builderElement($question),
            GameContentService::GAME_JEOPARDY => [
                'category' => (string) $question['category'],
                'points' => (int) $question['points'],
                ...(array_key_exists('image', $question)
                    ? ['content_type' => 'image', 'caption' => trim((string) $question['prompt']), 'remove_image' => true]
                    : ['content_type' => 'text', 'prompt' => trim((string) $question['prompt'])]),
                'answer' => trim((string) $question['answer']),
            ],
            default => [
                'type' => GameContentService::ITEM_TEST,
                'prompt' => trim((string) $question['prompt']),
                'correct_option' => (int) $question['correct_option'],
                'options' => array_map(fn ($option): array => ['text' => trim((string) $this->optionText($option))], $question['options']),
            ],
        };
    }

    /**
     * The card carries its picture's path until withPictures() turns it into an image card.
     *
     * @param  array<string, mixed>  $element
     * @return array<string, mixed>
     */
    private function builderElement(array $element): array
    {
        return [
            'group_key' => trim((string) $element['group']),
            'type' => 'text',
            'text' => array_key_exists('image', $element)
                ? trim((string) $element['image'])
                : trim((string) $element['text']),
            ...(array_key_exists('alt', $element) ? ['alt' => trim((string) $element['alt'])] : []),
        ];
    }

    private function storedSet(User $owner, string $source): ?ContentSet
    {
        return ContentSet::withTrashed()
            ->where('owner_id', $owner->getKey())
            ->where('config->'.self::SOURCE_KEY, $source)
            ->first();
    }

    private function sharedCover(User $owner, string $coverHash): ?MediaAsset
    {
        return ContentSet::query()
            ->where('owner_id', $owner->getKey())
            ->where('config->'.self::COVER_HASH_KEY, $coverHash)
            ->whereNotNull('cover_media_id')
            ->with('coverMedia')
            ->orderBy('id')
            ->get()
            ->map(fn (ContentSet $set): ?MediaAsset => $this->importedCover($set, $coverHash))
            ->first(fn (?MediaAsset $media): bool => $media !== null);
    }

    private function importedCover(ContentSet $set, string $coverHash): ?MediaAsset
    {
        $media = $set->coverMedia;

        if (
            $media === null
            || data_get($set->config, self::COVER_HASH_KEY) !== $coverHash
            || (int) data_get($set->config, self::COVER_MEDIA_KEY) !== (int) $set->cover_media_id
        ) {
            return null;
        }

        return $media;
    }

    /**
     * @param  array<string, mixed>  $document
     * @return array{0: string|null, 1: string|null, 2: string|null, 3: list<string>}
     */
    private function coverData(string $setFile, array $document): array
    {
        if (! array_key_exists('cover', $document)) {
            return [null, null, null, []];
        }

        [$path, $hash, $contents, $error] = $this->fileData($setFile, trim((string) $document['cover']), 'cover');

        return [$path, $hash, $contents, $error === null ? [] : [$error]];
    }

    /**
     * @return array{0: string|null, 1: string|null, 2: string|null, 3: string|null}
     */
    private function fileData(string $setFile, string $declared, string $label): array
    {
        $relative = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $declared);

        if (
            str_contains($relative, "\0")
            || str_starts_with($relative, DIRECTORY_SEPARATOR)
            || preg_match('/^[A-Za-z]:'.preg_quote(DIRECTORY_SEPARATOR, '/').'/', $relative) === 1
        ) {
            return [null, null, null, "{$label} must be a relative path inside the official set directory."];
        }

        $root = false;
        $path = false;

        foreach ([dirname($setFile), dirname($setFile, 2)] as $base) {
            $root = realpath($base);
            $path = realpath($base.DIRECTORY_SEPARATOR.$relative);

            if ($root !== false && $path !== false) {
                break;
            }
        }

        if ($root === false || $path === false) {
            return [null, null, null, "{$label} file does not exist."];
        }

        if (! str_starts_with($path, $root.DIRECTORY_SEPARATOR)) {
            return [null, null, null, "{$label} must stay inside the official set directory."];
        }

        if (! is_file($path) || ! is_readable($path)) {
            return [null, null, null, "{$label} must be a readable file."];
        }

        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return [null, null, null, "{$label} could not be read."];
        }

        try {
            $opened = fstat($handle);
            $current = @stat($path);
            $currentPath = realpath($path);
            $contents = stream_get_contents($handle);
        } finally {
            fclose($handle);
        }

        if (
            ! is_array($opened)
            || ! is_array($current)
            || $currentPath !== $path
            || $opened['dev'] !== $current['dev']
            || $opened['ino'] !== $current['ino']
            || ! is_string($contents)
            || $contents === ''
        ) {
            return [null, null, null, "{$label} changed while it was being read."];
        }

        return [$path, hash('sha256', $contents), $contents, null];
    }

    /**
     * @param  array<string, mixed>  $document
     * @return array{0: array<int, array<int|string, string>>, 1: array<string, array{name: string, contents: string}>, 2: list<string>}
     */
    private function pictureData(string $setFile, array $document): array
    {
        $slots = [];
        $pictures = [];
        $errors = [];
        $read = [];

        foreach ($this->declaredPictures($document) as [$index, $slot, $declared, $label]) {
            if (! array_key_exists($declared, $read)) {
                [$path, $hash, $contents, $error] = $this->fileData($setFile, $declared, $label);
                $read[$declared] = null;

                if ($error === null && $path !== null && $hash !== null && $contents !== null) {
                    $error = $this->pictureError($contents, basename($path), $label);

                    if ($error === null) {
                        $read[$declared] = $hash;
                        $pictures[$hash] ??= ['name' => basename($path), 'contents' => $contents];
                    }
                }

                if ($error !== null) {
                    $errors[] = $error;
                }
            }

            if ($read[$declared] !== null) {
                $slots[$index][$slot] = $read[$declared];
            }
        }

        if ($errors === []) {
            foreach ($slots as $index => $hashes) {
                if (count(array_unique($hashes)) !== count($hashes)) {
                    $errors[] = "questions.{$index}.options must carry four different pictures.";
                }
            }
        }

        if ($errors === [] && ($document['game_key'] ?? null) === GameContentService::GAME_GROUPING) {
            $first = [];

            foreach ($slots as $index => $hashes) {
                foreach ($hashes as $hash) {
                    if (array_key_exists($hash, $first)) {
                        $errors[] = "questions.{$index}.image is the drawing of questions.{$first[$hash]}.image under another name.";

                        continue;
                    }

                    $first[$hash] = $index;
                }
            }
        }

        return [$slots, $pictures, $errors];
    }

    /**
     * @param  array<string, mixed>  $document
     * @return list<array{0: int, 1: int|string, 2: string, 3: string}>
     */
    private function declaredPictures(array $document): array
    {
        $declared = [];

        foreach ($document['questions'] as $index => $question) {
            if (in_array($document['game_key'], self::QUESTION_PICTURE_GAMES, true) && array_key_exists('image', $question)) {
                $declared[] = [$index, self::QUESTION_SLOT, trim((string) $question['image']), "questions.{$index}.image"];
            }

            if ($document['game_key'] !== GameContentService::GAME_ODD_ONE_OUT) {
                continue;
            }

            foreach ($question['options'] as $position => $option) {
                if (is_array($option)) {
                    $declared[] = [$index, $position, trim((string) $option['image']), "questions.{$index}.options.{$position}.image"];
                }
            }
        }

        return $declared;
    }

    private function pictureError(string $contents, string $name, string $label): ?string
    {
        [$upload, $temporary] = $this->temporaryUpload($contents, $name, 'picture');

        try {
            $validator = Validator::make(
                ['image' => $upload],
                ['image' => UploadPolicy::imageRules(
                    (int) config('games.questions.image_max_kb', UploadPolicy::DEFAULT_IMAGE_MAX_KB),
                    (array) config('games.questions.image_mimetypes', []),
                    (int) config('games.questions.image_max_width', 4096),
                    (int) config('games.questions.image_max_height', 4096),
                    true,
                )],
                [],
                ['image' => $label],
            );

            return $validator->fails() ? $label.': '.$validator->errors()->first('image') : null;
        } finally {
            @unlink($temporary);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, array<int|string, string>>  $slots
     * @param  array<string, array{name: string, contents: string}>  $pictures
     * @return array<string, mixed>
     */
    private function withPictures(User $owner, string $source, array $data, array $slots, array $pictures): array
    {
        $reusable = $this->importedPictures($owner, array_keys($pictures));
        $uploaded = [];
        $attached = [];
        $total = count(array_diff_key($pictures, $reusable));

        if ($slots !== []) {
            $this->reportPictures($source, 0, $total);
        }

        foreach ($data['questions'] as $index => $question) {
            $positions = in_array($data['game_key'], self::QUESTION_PICTURE_GAMES, true)
                ? [self::QUESTION_SLOT]
                : array_keys($question['options']);

            foreach ($positions as $position) {
                $hash = $slots[$index][$position] ?? null;
                $target = $position === self::QUESTION_SLOT ? "questions.{$index}" : "questions.{$index}.options.{$position}";

                data_forget($data, "{$target}.remove_image");

                if ($hash === null) {
                    data_set($data, "{$target}.remove_image", true);
                } elseif (isset($reusable[$hash])) {
                    data_set($data, "{$target}.existing_media_uuid", $reusable[$hash]);
                    $attached[$reusable[$hash]] = $pictures[$hash]['name'];
                } else {
                    if (! isset($uploaded[$hash])) {
                        $uploaded[$hash] = $this->uploadPicture($owner, $source, $pictures[$hash]);
                        $this->reportPictures($source, count($uploaded), $total);
                    }

                    data_set($data, "{$target}.temp_image_uuid", $uploaded[$hash]);
                    $attached[$uploaded[$hash]] = $pictures[$hash]['name'];
                }

                if ($hash !== null && $data['game_key'] === GameContentService::GAME_GROUPING) {
                    data_set($data, "{$target}.type", 'image');
                    data_set($data, "{$target}.text", '');
                    data_fill($data, "{$target}.alt", '');
                }
            }
        }

        $this->ensureServable($source, $attached);

        return $data;
    }

    private function reportPictures(string $source, int $done, int $total): void
    {
        if ($this->pictureProgress !== null) {
            ($this->pictureProgress)($source, $done, $total);
        }
    }

    /**
     * The save would otherwise read an unready picture from the CDN while it holds row locks.
     *
     * @param  array<string, string>  $attached
     */
    private function ensureServable(string $source, array $attached): void
    {
        $pending = MediaAsset::query()->whereIn('uuid', array_keys($attached))->orderBy('id')->get()
            ->reject(fn (MediaAsset $asset): bool => $this->isServable($asset));
        $deadline = now()->addSeconds(self::READY_WAIT_SECONDS);

        while ($pending->isNotEmpty()) {
            $pending = $pending->reject(fn (MediaAsset $asset): bool => $this->isServable($this->games->refreshCdnState($asset)));
            $hopeless = $pending->first(fn (MediaAsset $asset): bool => ($asset->metadata['refused'] ?? false) === true || $this->games->mediaIsUnusable($asset));
            $stuck = $hopeless ?? (now()->lt($deadline) ? null : $pending->first());

            if ($stuck !== null) {
                throw new RuntimeException("{$source}: picture {$attached[$stuck->uuid]} is not ready on the CDN; nothing of this set was written. Run the import again in a few minutes.");
            }

            if ($pending->isNotEmpty()) {
                Sleep::for(self::READY_PAUSE_SECONDS)->seconds();
            }
        }
    }

    private function isServable(MediaAsset $asset): bool
    {
        return ! MediaAssetUrl::isCdnBacked($asset) || (
            ($asset->metadata['refused'] ?? false) !== true
            && ! $this->games->mediaIsUnusable($asset)
            && MediaAssetUrl::cdnAssetIsServable($asset)
        );
    }

    /**
     * @param  list<int>  $mediaIds
     * @return Collection<int, MediaAsset>
     */
    private function usablePictures(User $owner, array $mediaIds): Collection
    {
        return MediaAsset::query()
            ->whereIn('id', $mediaIds)
            ->where('user_id', $owner->getKey())
            ->where('kind', GameContentService::QUESTION_IMAGE_KIND)
            ->get()
            ->reject(fn (MediaAsset $asset): bool => $this->games->mediaIsUnusable($asset))
            ->keyBy(fn (MediaAsset $asset): int => (int) $asset->getKey());
    }

    /**
     * @param  array{name: string, contents: string}  $picture
     */
    private function uploadPicture(User $owner, string $source, array $picture): string
    {
        $this->pace((int) $owner->getKey());
        [$upload, $temporary] = $this->temporaryUpload($picture['contents'], $picture['name'], 'picture');

        try {
            return (string) $this->games->uploadTemporaryQuestionImage($owner, $upload)->uuid;
        } catch (Throwable $exception) {
            throw new RuntimeException("{$source}: picture {$picture['name']} could not be uploaded ({$exception->getMessage()}); nothing of this set was written.", previous: $exception);
        } finally {
            @unlink($temporary);
        }
    }

    /**
     * @param  list<string>  $hashes
     * @return array<string, string>
     */
    private function importedPictures(User $owner, array $hashes): array
    {
        $candidates = [];

        $sets = ContentSet::query()
            ->where('owner_id', $owner->getKey())
            ->whereNotNull('config->'.self::PICTURES_KEY)
            ->orderBy('id')
            ->get(['id', 'config']);

        foreach ($sets as $set) {
            foreach (array_intersect_key((array) data_get($set->config, self::PICTURES_KEY), array_flip($hashes)) as $hash => $mediaId) {
                $candidates[$hash][] = (int) $mediaId;
            }
        }

        if ($candidates === []) {
            return [];
        }

        $assets = $this->usablePictures($owner, array_merge(...array_values($candidates)));
        $reusable = [];

        foreach ($candidates as $hash => $mediaIds) {
            foreach ($mediaIds as $mediaId) {
                $asset = $assets->get($mediaId);

                if ($asset !== null) {
                    $reusable[$hash] = (string) $asset->uuid;

                    break;
                }
            }
        }

        return $reusable;
    }

    /**
     * @param  array<int, array<int|string, string>>  $slots
     * @return array<string, int>
     */
    private function storedPictures(ContentSet $set, array $slots): array
    {
        $mediaIds = $this->pictureMediaIds($set);
        $stored = [];

        foreach ($slots as $index => $hashes) {
            foreach ($hashes as $position => $hash) {
                $stored[$hash] = (int) $mediaIds[$index][$position];
            }
        }

        return $stored;
    }

    /**
     * @param  array<int, array<int|string, string>>  $slots
     */
    private function picturesAreCurrent(User $owner, ContentSet $set, array $slots): bool
    {
        if ($slots === []) {
            return true;
        }

        $mediaIds = $this->pictureMediaIds($set);
        $stored = (array) data_get($set->config, self::PICTURES_KEY);
        $usable = $this->usablePictures($owner, array_map('intval', array_values($stored)));

        foreach ($slots as $index => $hashes) {
            foreach ($hashes as $position => $hash) {
                if (! isset($stored[$hash], $mediaIds[$index][$position]) || (int) $stored[$hash] !== $mediaIds[$index][$position] || ! $usable->has($mediaIds[$index][$position])) {
                    return false;
                }
            }
        }

        return ! $this->hasUndeclaredQuestionPicture($mediaIds, $slots);
    }

    /**
     * @param  array<int, array<int|string, int|null>>  $mediaIds
     * @param  array<int, array<int|string, string>>  $slots
     */
    private function hasUndeclaredQuestionPicture(array $mediaIds, array $slots): bool
    {
        $declared = array_filter($slots, fn (array $hashes): bool => isset($hashes[self::QUESTION_SLOT]));
        $stored = array_filter($mediaIds, fn (array $ids): bool => $ids[self::QUESTION_SLOT] !== null);

        return $declared !== [] && array_diff_key($stored, $declared) !== [];
    }

    /**
     * @return array<int, array<int|string, int|null>>
     */
    private function pictureMediaIds(ContentSet $set): array
    {
        return $set->items()
            ->with(['options' => fn ($query) => $query->orderBy('sort_order')->orderBy('id')])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->reject(fn (ContentItem $item): bool => $item->type === GameContentService::ITEM_GROUPING_GROUP)
            ->map(fn (ContentItem $item): array => [
                ...$item->options
                    ->map(fn (ContentItemOption $option): ?int => $option->media_id === null ? null : (int) $option->media_id)
                    ->values()
                    ->all(),
                self::QUESTION_SLOT => $item->media_id === null ? null : (int) $item->media_id,
            ])
            ->values()
            ->all();
    }

    private function pace(int $ownerId): void
    {
        $this->pacer ??= app(CdnMediaClient::class)->enabled()
            ? CdnUploadPacer::fromConfig()
            : new CdnUploadPacer(0);

        $this->pacer->await($ownerId);
    }

    /**
     * @return array{0: UploadedFile, 1: string}
     */
    private function temporaryUpload(string $contents, string $originalName, string $label = 'cover'): array
    {
        $path = tempnam(sys_get_temp_dir(), "official-{$label}-");

        if ($path === false) {
            throw new RuntimeException("The validated official {$label} snapshot could not be prepared.");
        }

        try {
            if (file_put_contents($path, $contents, LOCK_EX) !== strlen($contents)) {
                throw new RuntimeException("The validated official {$label} snapshot could not be prepared.");
            }

            $mime = mime_content_type($path);

            $upload = new UploadedFile(
                $path,
                $originalName,
                is_string($mime) ? $mime : null,
                UPLOAD_ERR_OK,
                true,
            );
        } catch (Throwable $exception) {
            @unlink($path);

            throw $exception;
        }

        return [$upload, $path];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function validatedPayload(array $payload, ?string $coverContents = null, ?string $coverName = null): array
    {
        $temporaryCover = null;

        if ($coverContents !== null && $coverName !== null) {
            [$coverImage, $temporaryCover] = $this->temporaryUpload($coverContents, $coverName);
        }

        try {
            $request = ImportOfficialSetRequest::create(
                '/',
                'POST',
                $payload,
                [],
                isset($coverImage) ? ['cover_image' => $coverImage] : [],
            );
            $request->setContainer(app())->setRedirector(app(Redirector::class));
            $request->validateResolved();

            $validated = $request->validated();
        } finally {
            if (is_string($temporaryCover)) {
                @unlink($temporaryCover);
            }
        }

        unset($validated['cover_image']);

        return $validated;
    }
}
