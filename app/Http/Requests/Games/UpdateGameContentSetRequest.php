<?php

namespace App\Http\Requests\Games;

use App\Http\Requests\Games\Concerns\OrdersQuestionsByPosition;
use App\Http\Requests\Games\Concerns\ReadsScalarInput;
use App\Http\Requests\Games\Concerns\ValidatesGroupingContent;
use App\Http\Requests\Games\Concerns\ValidatesMediaIdentifiers;
use App\Http\Requests\Games\Concerns\ValidatesQuestionAllowance;
use App\Models\ContentSet;
use App\Models\EducationSubject;
use App\Services\Games\ContentFreeze;
use App\Services\Games\GameContentService;
use App\Support\ContentLanguages;
use App\Support\UploadPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateGameContentSetRequest extends FormRequest
{
    use OrdersQuestionsByPosition;
    use ReadsScalarInput;
    use ValidatesGroupingContent;
    use ValidatesMediaIdentifiers;
    use ValidatesQuestionAllowance;

    private bool $lostStoredPicture = false;

    public function authorize(): bool
    {
        $user = $this->user();

        if (! $user || $user->isBanned()) {
            return false;
        }

        $set = $this->route('contentSet');

        if (! $set instanceof ContentSet) {
            return false;
        }

        // Ownership and the freeze have one writer; re-deriving the owner check here
        // would leave two readings of the same fact to drift apart.
        return app(ContentFreeze::class)->canEdit($user, $set);
    }

    public function rules(): array
    {
        return [
            'revision' => ['nullable', 'string'],
            ...$this->contentRules(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function contentRules(): array
    {
        $min = (int) config('games.questions.min', 1);
        $max = (int) config('games.questions.max', 100);
        $imageMaxKb = (int) config('games.questions.image_max_kb', UploadPolicy::DEFAULT_IMAGE_MAX_KB);
        $coverMaxKb = (int) config('games.cover.max_kb', UploadPolicy::DEFAULT_IMAGE_MAX_KB);
        $coverImageRules = $this->coverImageRules($coverMaxKb);
        $questionImageRules = $this->questionImageRules($imageMaxKb);
        $isJeopardy = $this->isJeopardyGame();
        $isMatchPairs = $this->isMatchPairsGame();
        $jeopardyMaxQuestions = max(
            1,
            (int) config('games.jeopardy.max_categories', 5) * (int) config('games.jeopardy.max_rows', 6),
        );

        if ($this->isGroupingGame()) {
            return $this->groupingRules($coverImageRules);
        }

        if ($this->isTicketsGame()) {
            return $this->ticketsRules($coverImageRules, $questionImageRules, $min, $max);
        }

        if ($isMatchPairs) {
            return [
                'game_key' => ['required', 'string', Rule::in(array_keys((array) config('games.supported_games', [])))],
                'title' => ['required', 'string', 'min:3', 'max:150'],
                'description' => ['required', 'string', 'min:20', 'max:300'],
                'cover_image' => $coverImageRules,
                ...$this->coverMediaRules(),
                'remove_cover_image' => ['nullable', 'boolean'],
                'language' => ['required', 'string', Rule::in(ContentLanguages::codes())],
                'grade_id' => ['nullable', 'integer', 'exists:education_grades,id'],
                'grade_ids' => ['required_without:grade_other', 'array', 'max:12'],
                'grade_ids.*' => ['required', 'integer', 'distinct', 'exists:education_grades,id'],
                'grade_other' => ['nullable', 'string', 'max:40'],
                'subject_id' => [
                    'required',
                    'string',
                    function (string $attribute, mixed $value, \Closure $fail): void {
                        $subjectId = trim((string) $value);

                        if ($subjectId === 'other') {
                            return;
                        }

                        if ($subjectId === '' || ! ctype_digit($subjectId) || ! EducationSubject::query()->whereKey((int) $subjectId)->exists()) {
                            $fail(__('validation.exists', ['attribute' => __('games.fields.subject')]));
                        }
                    },
                ],
                'visibility' => ['required', 'string', Rule::in([
                    GameContentService::VISIBILITY_PRIVATE,
                    GameContentService::VISIBILITY_PUBLIC,
                ])],
                'questions' => ['required', 'array', 'min:'.$min, 'max:'.$max],
                'questions.*.id' => ['nullable', 'integer', 'distinct'],
                'questions.*.left_type' => ['required', 'string', Rule::in(['text', 'image'])],
                'questions.*.left_text' => ['nullable', 'string', 'max:1000'],
                ...$this->matchPairSideMediaRules('questions.*.', 'left'),
                'questions.*.left_remove_image' => ['nullable', 'boolean'],
                'questions.*.right_type' => ['required', 'string', Rule::in(['text', 'image'])],
                'questions.*.right_text' => ['nullable', 'string', 'max:1000'],
                ...$this->matchPairSideMediaRules('questions.*.', 'right'),
                'questions.*.right_remove_image' => ['nullable', 'boolean'],
            ];
        }

        if ($isJeopardy) {
            return [
                'game_key' => ['required', 'string', Rule::in(array_keys((array) config('games.supported_games', [])))],
                'title' => ['required', 'string', 'min:3', 'max:150'],
                'description' => ['required', 'string', 'min:20', 'max:300'],
                'cover_image' => $coverImageRules,
                ...$this->coverMediaRules(),
                'remove_cover_image' => ['nullable', 'boolean'],
                'language' => ['required', 'string', Rule::in(ContentLanguages::codes())],
                'grade_id' => ['nullable', 'integer', 'exists:education_grades,id'],
                'grade_ids' => ['required_without:grade_other', 'array', 'max:12'],
                'grade_ids.*' => ['required', 'integer', 'distinct', 'exists:education_grades,id'],
                'grade_other' => ['nullable', 'string', 'max:40'],
                'subject_id' => [
                    'bail',
                    'required',
                    'string',
                    function (string $attribute, mixed $value, \Closure $fail): void {
                        $subjectId = trim((string) $value);

                        if ($subjectId === 'other') {
                            return;
                        }

                        if ($subjectId === '' || ! ctype_digit($subjectId) || ! EducationSubject::query()->whereKey((int) $subjectId)->exists()) {
                            $fail(__('validation.exists', ['attribute' => __('games.fields.subject')]));
                        }
                    },
                ],
                'visibility' => ['required', 'string', Rule::in([
                    GameContentService::VISIBILITY_PRIVATE,
                    GameContentService::VISIBILITY_PUBLIC,
                ])],
                'board_rows' => ['required', 'integer', 'min:'.((int) config('games.jeopardy.min_rows', 3)), 'max:'.((int) config('games.jeopardy.max_rows', 8))],
                'point_step' => ['required', 'integer', 'min:1', 'max:1000'],
                'categories' => ['required', 'array', 'min:'.((int) config('games.jeopardy.min_categories', 3)), 'max:'.((int) config('games.jeopardy.max_categories', 8))],
                'categories.*' => ['required', 'string', 'max:120'],
                'questions' => ['required', 'array', 'min:'.$min, 'max:'.min($max, $jeopardyMaxQuestions)],
                'questions.*.id' => ['nullable', 'integer', 'distinct'],
                'questions.*.category' => ['required', 'string', 'max:120'],
                'questions.*.points' => ['required', 'integer', 'min:1'],
                'questions.*.content_type' => ['required', 'string', Rule::in(['text', 'image'])],
                'questions.*.prompt' => ['nullable', 'string', 'max:2000'],
                'questions.*.caption' => ['nullable', 'string', 'max:255'],
                'questions.*.answer' => ['required', 'string', 'max:2000'],
                'questions.*.image' => $questionImageRules,
                ...$this->questionMediaRules('questions.*.'),
                'questions.*.remove_image' => ['nullable', 'boolean'],
            ];
        }

        return [
            'game_key' => ['required', 'string', Rule::in(array_keys((array) config('games.supported_games', [])))],
            'title' => ['required', 'string', 'min:3', 'max:150'],
            'description' => ['required', 'string', 'min:20', 'max:300'],
            'cover_image' => $coverImageRules,
            ...$this->coverMediaRules(),
            'remove_cover_image' => ['nullable', 'boolean'],
            'language' => ['required', 'string', Rule::in(ContentLanguages::codes())],
            'grade_id' => ['nullable', 'integer', 'exists:education_grades,id'],
            'grade_ids' => ['required_without:grade_other', 'array', 'max:12'],
            'grade_ids.*' => ['required', 'integer', 'distinct', 'exists:education_grades,id'],
            'grade_other' => ['nullable', 'string', 'max:40'],
            'subject_id' => [
                'required',
                'string',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $subjectId = trim((string) $value);

                    if ($subjectId === 'other') {
                        return;
                    }

                    if ($subjectId === '' || ! ctype_digit($subjectId) || ! EducationSubject::query()->whereKey((int) $subjectId)->exists()) {
                        $fail(__('validation.exists', ['attribute' => __('games.fields.subject')]));
                    }
                },
            ],
            'visibility' => ['required', 'string', Rule::in([
                GameContentService::VISIBILITY_PRIVATE,
                GameContentService::VISIBILITY_PUBLIC,
            ])],
            'questions' => ['required', 'array', 'min:'.$min, 'max:'.$max],
            'questions.*.id' => ['nullable', 'integer', 'distinct'],
            'questions.*.type' => ['required', 'string', Rule::in([
                GameContentService::ITEM_TEST,
                'yes_no',
                'true_false',
            ])],
            'questions.*.prompt' => ['required', 'string', 'min:1', 'max:1000'],
            'questions.*.image' => $questionImageRules,
            ...$this->questionMediaRules('questions.*.'),
            'questions.*.remove_image' => ['nullable', 'boolean'],
            'questions.*.correct_option' => ['nullable', 'integer', 'min:0', 'max:3'],
            'questions.*.correct_bool' => ['nullable', 'boolean'],
            'questions.*.options' => ['nullable', 'array', 'max:4'],
            'questions.*.options.*.text' => ['nullable', 'string', 'max:500'],
            'questions.*.options.*.is_correct' => ['nullable', 'boolean'],
            ...$this->questionMediaRules('questions.*.options.*.'),
            'questions.*.options.*.remove_image' => ['nullable', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $reported = $validator->errors()->count();
            $this->validateContent($validator);

            if ($validator->errors()->count() > $reported && ($this->lostStoredPicture || ($this->holdsUnattachedPicture && $this->setHasMoved()))) {
                $validator->errors()->add('revision', __('games.changed.set'));

                if ($this->hasFile('cover_image') && ! $this->hasMediaIdentifier($this->all(), 'cover_media_uuid', 'cover_media_id')) {
                    $validator->errors()->add('cover_image', __('games.changed.picture'));
                }
            }
        });
    }

    private function setHasMoved(): bool
    {
        $set = $this->route('contentSet');

        return $set instanceof ContentSet
            && ! hash_equals(
                app(GameContentService::class)->revision($set, $set->items()->with('options')->get()),
                (string) $this->input('revision'),
            );
    }

    private function validateContent(Validator $validator): void
    {
        $this->validateGradeSelection($validator);
        $this->validateSubjectForGrade($validator);
        $this->validateQuestionAllowance(
            $validator,
            (string) $this->input('game_key'),
            $this->route('contentSet') instanceof ContentSet ? (int) $this->route('contentSet')->items_count : 0,
        );

        if ($this->isMatchPairsGame()) {
            $this->validateMatchPairs($validator);

            return;
        }

        if ($this->isGroupingGame()) {
            $this->validateGrouping($validator);

            return;
        }

        if ($this->isJeopardyGame()) {
            $this->validateJeopardyBoard($validator);

            return;
        }

        if ($this->isTicketsGame()) {
            $this->validateTicketsBoard($validator);

            return;
        }

        $isTrueFalse = (string) $this->input('game_key') === GameContentService::GAME_TRUE_FALSE;
        $isOddOneOut = (string) $this->input('game_key') === GameContentService::GAME_ODD_ONE_OUT;

        foreach (array_values((array) $this->input('questions', [])) as $index => $question) {
            if (! \is_array($question)) {
                continue;
            }

            $type = (string) ($question['type'] ?? GameContentService::ITEM_TEST);
            $options = collect((array) ($question['options'] ?? []))
                ->map(fn (mixed $option): array => \is_array($option) ? $option : [])
                ->values();
            $filledOptions = $options
                ->filter(fn (array $option): bool => trim((string) ($option['text'] ?? '')) !== '')
                ->values();

            // A true/false set holds boolean statements only. The builder hides
            // the test tab for this game key, but hiding is not enforcement:
            // a crafted request has to be refused here.
            if ($isTrueFalse && $type === GameContentService::ITEM_TEST) {
                $validator->errors()->add(
                    "questions.$index.type",
                    __('games.validation.true_false_boolean_only'),
                );

                continue;
            }

            if ($isOddOneOut && $type !== GameContentService::ITEM_TEST) {
                $validator->errors()->add(
                    "questions.$index.type",
                    __('games.validation.odd_one_out_test_only'),
                );

                continue;
            }

            if ($isOddOneOut) {
                $itemExists = fn (array $option): bool => trim((string) ($option['text'] ?? '')) !== ''
                    || (! filter_var($option['remove_image'] ?? false, FILTER_VALIDATE_BOOLEAN)
                        && ($this->hasMediaIdentifier($option, 'temp_image_uuid', 'temp_image_id')
                            || $this->hasMediaIdentifier($option, 'existing_media_uuid', 'existing_media_id')));

                if ($options->filter($itemExists)->count() !== 4) {
                    $validator->errors()->add(
                        "questions.$index.options",
                        __('games.validation.odd_one_out_four_items'),
                    );
                } elseif ($filledOptions->map(fn (array $option): string => mb_strtolower(trim((string) $option['text'])))->unique()->count() !== $filledOptions->count()) {
                    $validator->errors()->add(
                        "questions.$index.options",
                        __('games.validation.odd_one_out_distinct_items'),
                    );
                }

                $imageIdentifiers = $options
                    ->reject(fn (array $option): bool => filter_var($option['remove_image'] ?? false, FILTER_VALIDATE_BOOLEAN))
                    ->map(function (array $option): string {
                        foreach (['temp_image_uuid', 'temp_image_id', 'existing_media_uuid', 'existing_media_id'] as $key) {
                            $value = $option[$key] ?? '';

                            if (is_scalar($value) && trim((string) $value) !== '') {
                                return trim((string) $value);
                            }
                        }

                        return '';
                    })
                    ->filter(fn (string $identifier): bool => $identifier !== '');

                if ($imageIdentifiers->unique()->count() !== $imageIdentifiers->count()) {
                    $validator->errors()->add(
                        "questions.$index.options",
                        __('games.validation.odd_one_out_distinct_images'),
                    );
                }

                $correctOption = $question['correct_option'] ?? null;
                $correctIndex = is_numeric($correctOption) ? (int) $correctOption : -1;
                $correctOptionData = $correctIndex >= 0 && $correctIndex <= 3 ? $options->get($correctIndex) : null;

                if ($correctOptionData === null || ! $itemExists($correctOptionData)) {
                    $validator->errors()->add(
                        "questions.$index.correct_option",
                        __('games.validation.correct_option'),
                    );
                }

                continue;
            }

            if ($type === GameContentService::ITEM_TEST) {
                if ($filledOptions->count() < 2) {
                    $validator->errors()->add("questions.$index.options", __('games.validation.test_options'));
                }

                $correctOption = $question['correct_option'] ?? null;
                $correctIndex = is_numeric($correctOption) ? (int) $correctOption : -1;
                $correctFilled = $correctIndex >= 0 && trim((string) data_get($options->get($correctIndex), 'text', '')) !== '';
                if (! $correctFilled) {
                    $validator->errors()->add("questions.$index.correct_option", __('games.validation.correct_option'));
                }

                continue;
            }

            if (\in_array($type, ['yes_no', 'true_false'], true)) {
                if (! \in_array($question['correct_bool'] ?? null, [true, false, 1, 0, '1', '0'], true)) {
                    $validator->errors()->add("questions.$index.correct_bool", __('games.validation.correct_bool'));
                }
            }
        }
    }

    /**
     * The grade picker posts either real grades or one free level, never both
     * (O-366). The client clears the other side; this is the backstop for a
     * caller that did not.
     */
    protected function validateGradeSelection(Validator $validator): void
    {
        $gradeIds = collect((array) $this->input('grade_ids', []))
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->values()
            ->all();
        $freeLabel = trim((string) preg_replace('/\s+/u', ' ', $this->scalarText($this->input('grade_other'))));

        if ($gradeIds !== [] && $freeLabel !== '') {
            $validator->errors()->add('grade_other', __('games.validation.grade_conflict'));
        }
    }

    protected function validateSubjectForGrade(Validator $validator): void
    {
        $gradeIds = collect((array) $this->input('grade_ids', []))
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
        $subjectId = trim($this->scalarText($this->input('subject_id')));

        if ($gradeIds === [] || $subjectId === '' || $subjectId === 'other' || ! ctype_digit($subjectId)) {
            return;
        }

        $matches = EducationSubject::query()
            ->whereKey((int) $subjectId)
            ->where(function ($query) use ($gradeIds): void {
                $query
                    ->whereIn('grade_id', $gradeIds)
                    ->orWhereHas('grades', fn ($gradeQuery) => $gradeQuery->whereIn('education_grades.id', $gradeIds));
            })
            ->exists();

        if (! $matches) {
            $validator->errors()->add('subject_id', __('games.validation.subject_grade'));
        }
    }

    public function attributes(): array
    {
        return [
            'title' => __('games.fields.title'),
            'game_key' => __('games.fields.game'),
            'description' => __('games.fields.description'),
            'cover_image' => __('games.fields.cover_image'),
            'language' => __('games.fields.language'),
            'grade_id' => __('games.fields.grade'),
            'grade_ids' => __('games.fields.grade'),
            'grade_other' => __('games.fields.grade_other'),
            'subject_id' => __('games.fields.subject'),
            'visibility' => __('games.fields.visibility'),
            'questions' => __('games.fields.questions'),
            'questions.*.prompt' => __('games.fields.question_prompt'),
            'questions.*.image' => __('games.fields.question_image'),
            'questions.*.left_text' => __('games.match_pairs.fields.left_text'),
            'questions.*.right_text' => __('games.match_pairs.fields.right_text'),
            'questions.*.left_temp_image_id' => __('games.match_pairs.fields.left_image'),
            'questions.*.right_temp_image_id' => __('games.match_pairs.fields.right_image'),
            'groups' => __('grouping.groups'),
            'groups.*.name' => __('grouping.group_name'),
            'groups.*.picture' => __('grouping.builder.background'),
            'ground' => __('grouping.material.set_ground'),
            'questions.*.group_key' => __('grouping.group'),
            'questions.*.text' => __('grouping.element_content'),
            'questions.*.id' => __('games.fields.questions'),
            ...($this->isGroupingGame() ? [
                'groups.*.id' => __('grouping.group'),
                'questions.*.id' => __('grouping.element_content'),
            ] : []),
        ];
    }

    protected function prepareForValidation(): void
    {
        $gradeIds = $this->normalizedGradeIds();
        $subjectId = $this->trimmedOrRaw($this->input('subject_id'));
        $visibility = $this->trimmedOrRaw($this->input('visibility'));
        $set = $this->route('contentSet');
        $currentVisibility = $set instanceof ContentSet
            ? (string) $set->getAttribute('visibility')
            : GameContentService::VISIBILITY_PRIVATE;

        // The surface is pinned to the stored set: a re-key from the request would
        // move a spent allowance to an unspent bucket and lift the board past its cap.
        $gameKey = app(GameContentService::class)->normalizeGameKey(
            $set instanceof ContentSet ? (string) data_get($set->config, 'game_key') : null,
        );

        $this->merge([
            'revision' => $this->scalarText($this->input('revision')),
            'title' => $this->trimmedOrRaw($this->input('title')),
            'description' => $this->trimmedOrRaw($this->input('description')),
            'game_key' => $gameKey,
            'language' => $this->languageOrRaw($this->input('language')),
            'grade_id' => $gradeIds[0] ?? null,
            'grade_ids' => $gradeIds,
            'grade_other' => $this->trimmedOrRaw($this->input('grade_other')),
            'subject_id' => $subjectId !== '' ? $subjectId : null,
            'visibility' => in_array($visibility, [GameContentService::VISIBILITY_PRIVATE, GameContentService::VISIBILITY_PUBLIC], true)
                ? $visibility
                : (is_string($visibility) ? $currentVisibility : $visibility),
            'board_rows' => $this->input('board_rows'),
            'point_step' => $this->input('point_step'),
            'categories' => array_values(array_filter(array_map(
                static fn ($value): mixed => is_scalar($value) ? (preg_replace('/\s+/u', ' ', trim((string) $value)) ?? '') : $value,
                (array) $this->input('categories', []),
            ))),
        ]);

        $this->orderSharedBuilderQuestionsByPosition();
        $this->forgetPurgedMedia();
    }

    private function forgetPurgedMedia(): void
    {
        $cover = $this->only(['existing_cover_media_uuid', 'existing_cover_media_id']);
        $questions = (array) $this->input('questions', []);
        $groups = (array) $this->input('groups', []);
        $purged = $this->purgedMedia((static function () use ($cover, $questions, $groups): iterable {
            yield 1 => [$cover];
            yield (int) config('games.questions.max', 100) => $questions;
            yield (int) config('games.grouping.max_groups', 8) => $groups;

            foreach ($questions as $question) {
                yield 4 => is_array($question) ? (array) ($question['options'] ?? []) : [];
            }
        })());

        if ($purged === []) {
            return;
        }

        $this->merge($this->withoutPurgedMedia($cover, $purged));

        $kept = fn (mixed $row): mixed => is_array($row) ? $this->withoutPurgedMedia($row, $purged) : $row;
        $keptQuestions = array_map(fn (mixed $question): mixed => is_array($question) && is_array($question['options'] ?? null)
            ? [...$kept($question), 'options' => array_map($kept, $question['options'])]
            : $kept($question), $questions);
        $keptGroups = array_map($kept, $groups);
        $this->lostStoredPicture = $keptQuestions !== $questions || $keptGroups !== $groups;

        $this->merge(array_filter(['questions' => $keptQuestions, 'groups' => $keptGroups]));
    }

    private function normalizedGradeIds(): array
    {
        $raw = $this->input('grade_ids', []);

        if (! is_array($raw)) {
            $raw = [$raw];
        }

        $single = $this->trimmedOrRaw($this->input('grade_id'));
        if ($raw === [] && $single !== '') {
            $raw = [$single];
        }

        if ($this->hasNonScalar($raw)) {
            return array_values($raw);
        }

        return collect($raw)
            ->map(fn ($id): string => trim((string) $id))
            ->filter(fn (string $id): bool => $id !== '' && ctype_digit($id))
            ->map(fn (string $id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    private function isJeopardyGame(): bool
    {
        return (string) $this->input('game_key') === GameContentService::GAME_JEOPARDY;
    }

    private function isMatchPairsGame(): bool
    {
        return (string) $this->input('game_key') === GameContentService::GAME_MATCH_PAIRS;
    }

    private function isTicketsGame(): bool
    {
        return (string) $this->input('game_key') === GameContentService::GAME_TICKETS;
    }

    /**
     * @param  array<int, mixed>  $coverImageRules
     * @param  array<int, mixed>  $questionImageRules
     * @return array<string, mixed>
     */
    private function ticketsRules(array $coverImageRules, array $questionImageRules, int $min, int $max): array
    {
        return [
            'game_key' => ['required', 'string', Rule::in(array_keys((array) config('games.supported_games', [])))],
            'title' => ['required', 'string', 'min:3', 'max:150'],
            'description' => ['required', 'string', 'min:20', 'max:300'],
            'cover_image' => $coverImageRules,
            ...$this->coverMediaRules(),
            'remove_cover_image' => ['nullable', 'boolean'],
            'language' => ['required', 'string', Rule::in(ContentLanguages::codes())],
            'grade_id' => ['nullable', 'integer', 'exists:education_grades,id'],
            'grade_ids' => ['required_without:grade_other', 'array', 'max:12'],
            'grade_ids.*' => ['required', 'integer', 'distinct', 'exists:education_grades,id'],
            'grade_other' => ['nullable', 'string', 'max:40'],
            'subject_id' => [
                'required',
                'string',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $subjectId = trim((string) $value);

                    if ($subjectId === 'other') {
                        return;
                    }

                    if ($subjectId === '' || ! ctype_digit($subjectId) || ! EducationSubject::query()->whereKey((int) $subjectId)->exists()) {
                        $fail(__('validation.exists', ['attribute' => __('games.fields.subject')]));
                    }
                },
            ],
            'visibility' => ['required', 'string', Rule::in([
                GameContentService::VISIBILITY_PRIVATE,
                GameContentService::VISIBILITY_PUBLIC,
            ])],
            'questions' => ['required', 'array', 'min:'.$min, 'max:'.$max],
            'questions.*.id' => ['nullable', 'integer', 'distinct'],
            'questions.*.ticket' => ['required', 'integer', 'min:1', 'max:'.((int) config('games.tickets.max_tickets', 60))],
            'questions.*.question' => ['required', 'string', 'min:1', 'max:2000'],
            'questions.*.answer' => ['required', 'string', 'min:1', 'max:5000'],
            'questions.*.image' => $questionImageRules,
            ...$this->questionMediaRules('questions.*.'),
            'questions.*.remove_image' => ['nullable', 'boolean'],
        ];
    }

    private function validateTicketsBoard(Validator $validator): void
    {
        $minTickets = (int) config('games.tickets.min_tickets', 1);
        $maxTickets = (int) config('games.tickets.max_tickets', 60);
        $maxQuestionsPerTicket = (int) config('games.tickets.max_questions_per_ticket', 5);

        $counts = [];

        foreach (array_values((array) $this->input('questions', [])) as $question) {
            if (! \is_array($question)) {
                continue;
            }

            $ticket = max(1, (int) ($question['ticket'] ?? 1));
            $counts[$ticket] = ($counts[$ticket] ?? 0) + 1;
        }

        if ($counts === []) {
            $validator->errors()->add('questions', __('tickets.validation.questions_required'));

            return;
        }

        if (\count($counts) < $minTickets) {
            $validator->errors()->add('questions', __('tickets.validation.min_tickets', ['min' => $minTickets]));
        }

        if (\count($counts) > $maxTickets) {
            $validator->errors()->add('questions', __('tickets.validation.max_tickets', ['max' => $maxTickets]));
        }

        foreach ($counts as $ticket => $count) {
            if ($count > $maxQuestionsPerTicket) {
                $validator->errors()->add('questions', __('tickets.validation.max_questions', [
                    'ticket' => $ticket,
                    'max' => $maxQuestionsPerTicket,
                ]));
            }
        }
    }

    private function validateMatchPairs(Validator $validator): void
    {
        foreach (array_values((array) $this->input('questions', [])) as $index => $pair) {
            if (! is_array($pair)) {
                continue;
            }

            foreach (['left', 'right'] as $side) {
                $type = (string) ($pair[$side.'_type'] ?? 'text');
                $text = trim((string) ($pair[$side.'_text'] ?? ''));
                $hasImage = $this->hasMediaIdentifier($pair, $side.'_temp_image_uuid', $side.'_temp_image_id')
                    || $this->hasMediaIdentifier($pair, $side.'_existing_media_uuid', $side.'_existing_media_id');

                if ($type === 'text' && $text === '') {
                    $validator->errors()->add(
                        "questions.$index.".$side.'_text',
                        __('games.match_pairs.validation.'.$side.'_text_required'),
                    );
                }

                if ($type === 'image' && ! $hasImage && ! filter_var($pair[$side.'_remove_image'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    $validator->errors()->add(
                        "questions.$index.".$side.'_temp_image_id',
                        __('games.match_pairs.validation.'.$side.'_image_required'),
                    );
                }
            }
        }
    }

    private function coverImageRules(int $maxKb): array
    {
        return $this->uploadedImageRules(
            $maxKb,
            (array) config('games.cover.mimetypes', []),
            (int) config('games.cover.max_width', 4096),
            (int) config('games.cover.max_height', 4096),
        );
    }

    private function questionImageRules(int $maxKb): array
    {
        return $this->uploadedImageRules(
            $maxKb,
            (array) config('games.questions.image_mimetypes', []),
            (int) config('games.questions.image_max_width', 4096),
            (int) config('games.questions.image_max_height', 4096),
        );
    }

    private function uploadedImageRules(int $maxKb, array $mimetypes, int $maxWidth, int $maxHeight): array
    {
        return UploadPolicy::imageRules(
            maxKb: $maxKb,
            mimetypes: $mimetypes,
            maxWidth: $maxWidth,
            maxHeight: $maxHeight,
        );
    }

    private function validateJeopardyBoard(Validator $validator): void
    {
        $categories = collect((array) $this->input('categories', []))
            ->map(fn ($value): string => preg_replace('/\s+/u', ' ', trim($this->scalarText($value))) ?? '')
            ->filter()
            ->values();
        $rows = (int) $this->input('board_rows', config('games.jeopardy.default_rows', 5));
        $pointStep = max(1, (int) $this->input('point_step', config('games.jeopardy.point_step', 100)));
        $categoryMap = $categories
            ->mapWithKeys(fn (string $value): array => [mb_strtolower($value, 'UTF-8') => $value]);
        $seenCategories = [];

        foreach ($categories as $index => $category) {
            $normalizedKey = mb_strtolower($category, 'UTF-8');

            if (isset($seenCategories[$normalizedKey])) {
                $validator->errors()->add("categories.$index", __('jeopardy.validation.category_unique'));

                continue;
            }

            $seenCategories[$normalizedKey] = true;
        }

        $questions = array_values((array) $this->input('questions', []));
        $requiredCount = $categories->count() * $rows;

        if ($requiredCount > 0 && count($questions) !== $requiredCount) {
            $validator->errors()->add('questions', __('jeopardy.validation.complete_board'));
        }

        $slotMap = [];

        foreach ($questions as $index => $question) {
            if (! \is_array($question)) {
                continue;
            }

            $categoryValue = $question['category'] ?? '';
            $category = preg_replace('/\s+/u', ' ', trim(is_scalar($categoryValue) ? (string) $categoryValue : '')) ?? '';
            $categoryKey = mb_strtolower($category, 'UTF-8');
            $contentType = $this->scalarText($question['content_type'] ?? 'text');
            $points = (int) ($question['points'] ?? 0);
            $expectedLevel = $pointStep > 0 ? (int) round($points / $pointStep) : 0;
            $hasImage = $this->hasMediaIdentifier($question, 'temp_image_uuid', 'temp_image_id')
                || $this->hasMediaIdentifier($question, 'existing_media_uuid', 'existing_media_id')
                || (($question['image'] ?? null) instanceof \Illuminate\Http\UploadedFile);

            if ($category === '' || ! $categoryMap->has($categoryKey)) {
                $validator->errors()->add("questions.$index.category", __('jeopardy.validation.category_invalid'));
            }

            if ($expectedLevel < 1 || $expectedLevel > $rows || $points !== ($expectedLevel * $pointStep)) {
                $validator->errors()->add("questions.$index.points", __('jeopardy.validation.points_invalid'));
            }

            $slotKey = $categoryKey.'|'.$points;
            if (isset($slotMap[$slotKey])) {
                $validator->errors()->add("questions.$index.points", __('jeopardy.validation.slot_unique'));
            } else {
                $slotMap[$slotKey] = true;
            }

            if ($contentType === 'text' && trim($this->scalarText($question['prompt'] ?? '')) === '') {
                $validator->errors()->add("questions.$index.prompt", __('jeopardy.validation.prompt_required'));
            }

            if ($contentType === 'image' && ! $hasImage && ! filter_var($question['remove_image'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                $validator->errors()->add("questions.$index.image", __('jeopardy.validation.image_required'));
            }
        }
    }
}
