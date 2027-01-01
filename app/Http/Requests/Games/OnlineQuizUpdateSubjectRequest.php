<?php

namespace App\Http\Requests\Games;

use App\Http\Requests\Games\Concerns\ReadsScalarInput;
use App\Http\Requests\Games\Concerns\ValidatesMediaIdentifiers;
use App\Http\Requests\Games\Concerns\ValidatesQuestionAllowance;
use App\Models\EducationSubject;
use App\Models\MediaAsset;
use App\Models\OnlineQuizSubject;
use App\Services\Games\GameContentService;
use App\Services\Games\GameSetQuota;
use App\Support\ContentLanguages;
use App\Support\UploadPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class OnlineQuizUpdateSubjectRequest extends FormRequest
{
    use ReadsScalarInput;
    use ValidatesMediaIdentifiers;
    use ValidatesQuestionAllowance;

    public function authorize(): bool
    {
        $user = $this->user();
        $subject = $this->route('subject');

        return $user !== null
            && $subject instanceof OnlineQuizSubject
            && (int) $subject->user_id === (int) $user->getKey();
    }

    public function rules(): array
    {
        return [
            'revision' => ['nullable', 'string'],
            'name' => ['required', 'string', 'min:3', 'max:180'],
            'description' => ['nullable', 'string', 'max:500'],
            'cover_image' => $this->coverImageRules(),
            ...$this->coverMediaRules(),
            'remove_cover_image' => ['nullable', 'boolean'],
            'theme' => ['nullable', 'array'],
            'theme.preset' => ['nullable', 'string', 'max:32'],
            'theme.background_color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'theme.accent_color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'theme.surface_color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'theme.use_cover_image' => ['nullable', 'boolean'],
            'language' => ['required', 'string', Rule::in(ContentLanguages::codes())],
            'grade_id' => ['nullable', 'integer', 'exists:education_grades,id'],
            'grade_ids' => ['required', 'array', 'min:1', 'max:12'],
            'grade_ids.*' => ['required', 'integer', 'distinct', 'exists:education_grades,id'],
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
            'questions' => ['required', 'array', 'min:1', 'max:100'],
            'questions.*.question_id' => ['nullable', 'integer', 'min:1'],
            ...$this->questionMediaRules('questions.*.'),
            'questions.*.remove_image' => ['nullable', 'boolean'],
            'questions.*.question_text' => ['required', 'string', 'max:1000'],
            'questions.*.option_a' => ['required', 'string', 'max:255'],
            'questions.*.option_b' => ['required', 'string', 'max:255'],
            'questions.*.option_c' => ['nullable', 'string', 'max:255'],
            'questions.*.option_d' => ['nullable', 'string', 'max:255'],
            'questions.*.correct_option' => ['required', 'integer', 'between:0,3'],
            'questions.*.time_limit_sec' => ['required', 'integer', 'min:5', 'max:120'],
            'questions.*.points' => ['required', 'integer', 'min:100', 'max:5000'],
        ];
    }

    private function coverImageRules(): array
    {
        return UploadPolicy::imageRules(
            maxKb: (int) config('games.cover.max_kb', UploadPolicy::DEFAULT_IMAGE_MAX_KB),
            mimetypes: (array) config('games.cover.mimetypes', []),
            maxWidth: (int) config('games.cover.max_width', 4096),
            maxHeight: (int) config('games.cover.max_height', 4096),
        );
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $this->validateQuestionOptions($validator);
            $this->validateQuestionAllowance(
                $validator,
                GameSetQuota::SURFACE_ONLINE_QUIZ,
                fn (): int => $this->route('subject') instanceof OnlineQuizSubject
                    ? (int) $this->route('subject')->questions()->count()
                    : 0,
            );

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
        });
    }

    /**
     * Variants A and B are required (enforced by the rules above); C and D are optional.
     * Guard that the chosen correct answer points to a variant that actually has text.
     */
    private function validateQuestionOptions(Validator $validator): void
    {
        foreach (array_values((array) $this->input('questions', [])) as $index => $question) {
            if (! is_array($question)) {
                continue;
            }

            $options = [
                trim($this->scalarText($question['option_a'] ?? '')),
                trim($this->scalarText($question['option_b'] ?? '')),
                trim($this->scalarText($question['option_c'] ?? '')),
                trim($this->scalarText($question['option_d'] ?? '')),
            ];

            $correctOption = $question['correct_option'] ?? null;
            $correctIndex = is_numeric($correctOption) ? (int) $correctOption : -1;

            if ($correctIndex >= 0 && $correctIndex <= 3 && $options[$correctIndex] === '') {
                $validator->errors()->add(
                    "questions.$index.correct_option",
                    __('games.validation.correct_option'),
                );
            }
        }
    }

    public function attributes(): array
    {
        return [
            'name' => __('online-quiz.manage.subject_name'),
            'description' => __('online-quiz.manage.subject_description'),
            'cover_image' => __('games.fields.cover_image'),
            'language' => __('games.fields.language'),
            'grade_id' => __('games.fields.grade'),
            'grade_ids' => __('games.fields.grade'),
            'subject_id' => __('games.fields.subject'),
            'visibility' => __('games.fields.visibility'),
            'questions' => __('online-quiz.manage.question_list'),
            'questions.*.question_text' => __('online-quiz.manage.question_text'),
            'questions.*.option_a' => __('online-quiz.manage.option_a'),
            'questions.*.option_b' => __('online-quiz.manage.option_b'),
            'questions.*.option_c' => __('online-quiz.manage.option_c'),
            'questions.*.option_d' => __('online-quiz.manage.option_d'),
            'questions.*.correct_option' => __('online-quiz.manage.correct_option'),
            'questions.*.time_limit_sec' => __('online-quiz.manage.time_limit'),
            'questions.*.points' => __('online-quiz.manage.points'),
        ];
    }

    protected function prepareForValidation(): void
    {
        $rawGradeIds = (array) $this->input('grade_ids', $this->input('grade_id') ? [$this->input('grade_id')] : []);
        $gradeIds = $this->hasNonScalar($rawGradeIds) ? array_values($rawGradeIds) : collect($rawGradeIds)
            ->map(fn ($gradeId): int => (int) $gradeId)
            ->filter(fn (int $gradeId): bool => $gradeId > 0)
            ->unique()
            ->values()
            ->all();
        $visibility = $this->trimmedOrRaw($this->input('visibility'));
        $subjectId = $this->trimmedOrRaw($this->input('subject_id'));
        $theme = $this->input('theme', []);
        $theme = is_array($theme) ? $theme : [];

        $questions = collect((array) $this->input('questions', []))
            ->map(function ($question): array {
                $row = is_array($question) ? $question : [];

                return [
                    'question_id' => $this->positiveIdOrRaw($row['question_id'] ?? null),
                    'existing_media_uuid' => $this->mediaUuidInput($row, 'existing_media_uuid'),
                    'temp_image_uuid' => $this->mediaUuidInput($row, 'temp_image_uuid'),
                    'existing_media_id' => $this->positiveIdOrRaw($row['existing_media_id'] ?? null),
                    'temp_image_id' => $this->positiveIdOrRaw($row['temp_image_id'] ?? null),
                    'remove_image' => filter_var($row['remove_image'] ?? false, FILTER_VALIDATE_BOOLEAN),
                    'question_text' => $this->trimmedOrRaw($row['question_text'] ?? ''),
                    'option_a' => $this->trimmedOrRaw($row['option_a'] ?? ''),
                    'option_b' => $this->trimmedOrRaw($row['option_b'] ?? ''),
                    'option_c' => $this->trimmedOrRaw($row['option_c'] ?? ''),
                    'option_d' => $this->trimmedOrRaw($row['option_d'] ?? ''),
                    'correct_option' => $row['correct_option'] ?? null,
                    'time_limit_sec' => $row['time_limit_sec'] ?? null,
                    'points' => $row['points'] ?? null,
                ];
            })
            ->values()
            ->all();
        $existingCoverUuid = $this->mediaUuidInput($this->all(), 'existing_cover_media_uuid');
        $existingCoverId = $this->positiveIdOrRaw($this->input('existing_cover_media_id'));
        $purged = $this->purgedMedia([
            $existingCoverUuid,
            $existingCoverId,
            ...array_column($questions, 'existing_media_uuid'),
            ...array_column($questions, 'existing_media_id'),
        ]);
        $unlessPurged = fn (mixed $identifier): mixed => in_array($identifier, $purged, true) ? null : $identifier;
        $questions = array_map(fn (array $question): array => [
            ...$question,
            'existing_media_uuid' => $unlessPurged($question['existing_media_uuid']),
            'existing_media_id' => $unlessPurged($question['existing_media_id']),
        ], $questions);

        $this->merge([
            'revision' => $this->scalarText($this->input('revision')),
            'name' => $this->trimmedOrRaw($this->input('name')),
            'description' => $this->trimmedOrRaw($this->input('description')),
            'language' => $this->languageOrRaw($this->input('language')),
            'grade_id' => $gradeIds[0] ?? null,
            'grade_ids' => $gradeIds,
            'subject_id' => $subjectId !== '' ? $subjectId : null,
            'visibility' => in_array($visibility, [GameContentService::VISIBILITY_PRIVATE, GameContentService::VISIBILITY_PUBLIC], true)
                ? $visibility
                : (is_string($visibility) ? GameContentService::VISIBILITY_PRIVATE : $visibility),
            'theme' => [
                'preset' => trim((string) ($theme['preset'] ?? 'yellow')),
                'background_color' => strtoupper(trim((string) ($theme['background_color'] ?? ''))),
                'accent_color' => strtoupper(trim((string) ($theme['accent_color'] ?? ''))),
                'surface_color' => strtoupper(trim((string) ($theme['surface_color'] ?? ''))),
                'use_cover_image' => filter_var($theme['use_cover_image'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ],
            'existing_cover_media_uuid' => $unlessPurged($existingCoverUuid),
            'existing_cover_media_id' => $unlessPurged($existingCoverId),
            'questions' => $questions,
        ]);
    }

    /**
     * @param  array<int, mixed>  $identifiers
     * @return list<int|string>
     */
    private function purgedMedia(array $identifiers): array
    {
        $purged = [];
        $named = array_filter($identifiers, fn (mixed $identifier): bool => is_int($identifier) || (is_string($identifier) && Str::isUuid($identifier)));

        foreach (array_chunk(array_unique($named), 500) as $chunk) {
            $stored = MediaAsset::withTrashed()
                ->whereIn('uuid', array_filter($chunk, is_string(...)))
                ->orWhereIn('id', array_filter($chunk, is_int(...)))
                ->get(['id', 'uuid'])
                ->flatMap(fn (MediaAsset $asset): array => [(int) $asset->getKey(), Str::lower((string) $asset->uuid)])
                ->all();

            foreach ($chunk as $identifier) {
                if (! in_array(is_string($identifier) ? Str::lower($identifier) : $identifier, $stored, true)) {
                    $purged[] = $identifier;
                }
            }
        }

        return $purged;
    }
}
