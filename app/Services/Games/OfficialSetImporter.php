<?php

namespace App\Services\Games;

use App\Http\Requests\Games\ImportOfficialSetRequest;
use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Media\CdnMediaClient;
use App\Support\CdnUploadPacer;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Redirector;
use Illuminate\Validation\ValidationException;
use JsonException;
use RuntimeException;

class OfficialSetImporter
{
    public const SOURCE_KEY = 'official_source';

    public const HASH_KEY = 'official_hash';

    public const COVER_HASH_KEY = 'official_cover_hash';

    public const LEVEL_KEY = 'official_level';

    public const RANKED_KEY = 'official_ranked';

    public const INDEXED_KEY = 'official_indexed';

    public const COVER_MEDIA_KEY = 'official_cover_media_id';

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
    ];

    private const LEVELS = ['easy', 'medium', 'hard'];

    private const PROMPT_MAX = 160;

    private const OPTION_MAX = 60;

    private ?CdnUploadPacer $pacer = null;

    public function __construct(private readonly GameContentService $games) {}

    public function usePacer(CdnUploadPacer $pacer): self
    {
        $this->pacer = $pacer;

        return $this;
    }

    /**
     * @return array{file: string, source: string, title: string, status: string, errors: list<string>, data: array<string, mixed>|null, hash: string|null, level: string|null, ranked: bool|null, indexed: bool|null, cover_path: string|null, cover_hash: string|null, cover_contents: string|null, set: ContentSet|null}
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
            'set' => null,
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
        $hash = $coverHash === null
            ? hash('sha256', $payloadJson)
            : hash('sha256', $payloadJson."\ncover:".$coverHash);
        $existing = ContentSet::withTrashed()
            ->where('owner_id', $owner->getKey())
            ->where('config->'.self::SOURCE_KEY, $plan['source'])
            ->first();

        if ($existing?->trashed()) {
            $plan['errors'][] = 'A set with this source was deleted; restore or purge it before importing again.';

            return $plan;
        }

        if ($existing !== null) {
            $itemIds = $existing->items()->orderBy('sort_order')->orderBy('id')->pluck('id')->values();

            foreach ($data['questions'] as $index => $question) {
                if (isset($itemIds[$index])) {
                    $data['questions'][$index]['id'] = (int) $itemIds[$index];
                }
            }
        }

        $plan['data'] = $data;
        $plan['hash'] = $hash;
        $plan['ranked'] = $document['ranked'] ?? true;
        $plan['level'] = $plan['ranked'] ? $document['level'] : null;
        $plan['indexed'] = $document['indexed'] ?? true;
        $plan['cover_path'] = $coverPath;
        $plan['cover_hash'] = $coverHash;
        $plan['cover_contents'] = $coverContents;
        $plan['set'] = $existing;
        $coverIsCurrent = $coverHash === null || (
            $existing !== null && $this->importedCover($existing, $coverHash) !== null
        );
        $storedLevel = $existing !== null ? data_get($existing->config, self::LEVEL_KEY) : null;
        $plan['status'] = match (true) {
            $existing === null => self::STATUS_CREATE,
            is_string($storedLevel) && $storedLevel !== $document['level'] => self::STATUS_UPDATE,
            data_get($existing->config, self::RANKED_KEY, true) !== $plan['ranked'] => self::STATUS_UPDATE,
            data_get($existing->config, self::INDEXED_KEY, true) !== $plan['indexed'] => self::STATUS_UPDATE,
            data_get($existing->config, self::HASH_KEY) === $hash && $coverIsCurrent => self::STATUS_UNCHANGED,
            default => self::STATUS_UPDATE,
        };

        return $plan;
    }

    /**
     * @param  array{source: string, status: string, data: array<string, mixed>|null, hash: string|null, level?: string|null, ranked?: bool|null, indexed?: bool|null, cover_path?: string|null, cover_hash?: string|null, cover_contents?: string|null, set: ContentSet|null}  $plan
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
                [$data['cover_image'], $temporaryCover] = $this->temporaryCoverUpload($coverContents, basename($coverPath));
            }
        }

        $storeOfficialKeys = function (ContentSet $set) use ($plan, $coverHash): void {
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

            $set->forceFill([
                'config' => $config,
            ])->save();
        };

        try {
            return $existing !== null
                ? $this->games->update($owner, $existing, $data, [], $storeOfficialKeys)
                : $this->games->create($owner, $data, [], $storeOfficialKeys);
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

        return [...$errors, ...$this->questionErrors($document)];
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

        foreach ($document['questions'] as $index => $question) {
            $at = 'questions.'.$index;

            if (! is_array($question)) {
                $errors[] = "{$at} must be an object.";

                continue;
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
                GameContentService::GAME_TUG_OF_WAR, GameContentService::GAME_ODD_ONE_OUT => $this->testErrors($question, $at),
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
     * @param  array<string, mixed>  $question
     */
    private function itemSetKey(array $question): ?string
    {
        $options = $question['options'] ?? null;

        if (! is_array($options) || array_filter($options, fn ($option): bool => ! is_string($option)) !== []) {
            return null;
        }

        $items = array_map(fn (string $option): string => mb_strtolower(trim($option)), $options);
        sort($items);

        return implode("\n", $items);
    }

    /**
     * @param  array<string, mixed>  $question
     * @return list<string>
     */
    private function testErrors(array $question, string $at): array
    {
        $options = $question['options'] ?? null;

        if (! is_array($options) || count($options) !== 4) {
            return ["{$at}.options must hold exactly 4 answers."];
        }

        if (array_filter($options, fn ($option): bool => ! is_string($option)) !== []) {
            return ["{$at}.options must all be text."];
        }

        $errors = [];
        $texts = array_map(fn (string $option): string => trim($option), $options);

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
            GameContentService::GAME_JEOPARDY => [
                'category' => (string) $question['category'],
                'points' => (int) $question['points'],
                'content_type' => 'text',
                'prompt' => trim((string) $question['prompt']),
                'answer' => trim((string) $question['answer']),
            ],
            default => [
                'type' => GameContentService::ITEM_TEST,
                'prompt' => trim((string) $question['prompt']),
                'correct_option' => (int) $question['correct_option'],
                'options' => array_map(fn ($option): array => ['text' => trim((string) $option)], $question['options']),
            ],
        };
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

        $relative = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, trim((string) $document['cover']));

        if (
            str_contains($relative, "\0")
            || str_starts_with($relative, DIRECTORY_SEPARATOR)
            || preg_match('/^[A-Za-z]:'.preg_quote(DIRECTORY_SEPARATOR, '/').'/', $relative) === 1
        ) {
            return [null, null, null, ['cover must be a relative path inside the official set directory.']];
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
            return [null, null, null, ['cover file does not exist.']];
        }

        if (! str_starts_with($path, $root.DIRECTORY_SEPARATOR)) {
            return [null, null, null, ['cover must stay inside the official set directory.']];
        }

        if (! is_file($path) || ! is_readable($path)) {
            return [null, null, null, ['cover must be a readable file.']];
        }

        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return [null, null, null, ['cover could not be read.']];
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
            return [null, null, null, ['cover changed while it was being read.']];
        }

        return [$path, hash('sha256', $contents), $contents, []];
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
    private function temporaryCoverUpload(string $contents, string $originalName): array
    {
        $path = tempnam(sys_get_temp_dir(), 'official-cover-');

        if ($path === false) {
            throw new RuntimeException('The validated official cover snapshot could not be prepared.');
        }

        try {
            if (file_put_contents($path, $contents, LOCK_EX) !== strlen($contents)) {
                throw new RuntimeException('The validated official cover snapshot could not be prepared.');
            }

            $mime = mime_content_type($path);

            $upload = new UploadedFile(
                $path,
                $originalName,
                is_string($mime) ? $mime : null,
                UPLOAD_ERR_OK,
                true,
            );
        } catch (\Throwable $exception) {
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
            [$coverImage, $temporaryCover] = $this->temporaryCoverUpload($coverContents, $coverName);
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
