<?php

namespace App\Http\Requests\Materials;

use App\Models\EducationSubject;
use App\Models\EducationTopic;
use App\Support\TopicLanguages;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class GenerateTopicRequest extends FormRequest
{
    private const MAX_TASK_COUNT = 100;

    private const ALLOWED_TASK_TYPES = ['single_choice', 'short_answer', 'fill_blank'];

    /** Per-type task-count bounds: single_choice is always generated (min 3). */
    private const TASK_TYPE_BOUNDS = [
        'single_choice' => ['min' => 3, 'max' => 50],
        'short_answer' => ['min' => 0, 'max' => 25],
        'fill_blank' => ['min' => 0, 'max' => 25],
    ];

    protected function prepareForValidation(): void
    {
        $topicId = $this->normalizedTopicId();

        $this->merge([
            'topic_id' => $topicId,
            'task_type_counts' => $this->normalizedTaskTypeCounts(),
        ]);
    }

    public function rules(): array
    {
        return [
            'grade_id' => ['required', 'integer', Rule::exists('education_grades', 'id')],
            'grade_label' => ['nullable', 'string', 'max:80'],
            'subject_id' => ['required', 'integer', Rule::exists('education_subjects', 'id')],
            'subject_name' => ['nullable', 'string', 'max:120'],
            'topic_id' => ['nullable', 'integer'],
            'topic_name' => ['required', 'string', 'max:180'],
            'language' => ['required', 'string', Rule::in(TopicLanguages::codes())],
            'difficulty' => ['required', Rule::in(['easy', 'medium', 'mixed', 'hard'])],
            'task_count' => ['required', 'integer', 'min:'.self::TASK_TYPE_BOUNDS['single_choice']['min'], 'max:'.self::MAX_TASK_COUNT],
            'task_types' => ['required', 'array', 'min:1', 'max:'.count(self::ALLOWED_TASK_TYPES)],
            'task_types.*' => ['required', Rule::in(self::ALLOWED_TASK_TYPES)],
            'task_type_counts' => ['required', 'array'],
            'task_type_counts.single_choice' => ['required', 'integer', 'min:'.self::TASK_TYPE_BOUNDS['single_choice']['min'], 'max:'.self::TASK_TYPE_BOUNDS['single_choice']['max']],
            'task_type_counts.short_answer' => ['required', 'integer', 'min:'.self::TASK_TYPE_BOUNDS['short_answer']['min'], 'max:'.self::TASK_TYPE_BOUNDS['short_answer']['max']],
            'task_type_counts.fill_blank' => ['required', 'integer', 'min:'.self::TASK_TYPE_BOUNDS['fill_blank']['min'], 'max:'.self::TASK_TYPE_BOUNDS['fill_blank']['max']],
            'save_generated' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $this->validateSubjectForGrade($validator);
            $this->validateTopicForSelection($validator);
            $this->validateTaskCounts($validator);
        });
    }

    private function validateSubjectForGrade(Validator $validator): void
    {
        $gradeId = max(0, (int) $this->input('grade_id'));
        $subjectId = trim((string) $this->input('subject_id'));

        if ($gradeId < 1 || $subjectId === '' || ! ctype_digit($subjectId)) {
            return;
        }

        $matches = EducationSubject::query()
            ->whereKey((int) $subjectId)
            ->where(function ($query) use ($gradeId): void {
                $query
                    ->where('grade_id', $gradeId)
                    ->orWhereHas('grades', fn ($gradeQuery) => $gradeQuery->where('education_grades.id', $gradeId));
            })
            ->exists();

        if (! $matches) {
            $validator->errors()->add('subject_id', __('games.validation.subject_grade'));
        }
    }

    private function validateTopicForSelection(Validator $validator): void
    {
        $topicId = trim((string) $this->input('topic_id'));
        $gradeId = max(0, (int) $this->input('grade_id'));
        $subjectId = max(0, (int) $this->input('subject_id'));

        if ($topicId === '' || ! preg_match('/^-?\d+$/', $topicId) || $gradeId < 1 || $subjectId < 1) {
            return;
        }

        if (! $this->topicSelectionExists((int) $topicId, $gradeId, $subjectId)) {
            $validator->errors()->add('topic_id', __('validation.exists', ['attribute' => __('materials.topic')]));
        }
    }

    private function normalizedTopicId(): ?int
    {
        $topicId = trim((string) $this->input('topic_id'));
        $gradeId = max(0, (int) $this->input('grade_id'));
        $subjectId = max(0, (int) $this->input('subject_id'));

        if ($topicId === '' || ! preg_match('/^-?\d+$/', $topicId)) {
            return null;
        }

        $resolvedTopicId = (int) $topicId;

        if ($gradeId < 1 || $subjectId < 1) {
            return null;
        }

        return $this->topicSelectionExists($resolvedTopicId, $gradeId, $subjectId)
            ? $resolvedTopicId
            : null;
    }

    private function topicSelectionExists(int $topicId, int $gradeId, int $subjectId): bool
    {
        if ($topicId === 0 || $gradeId < 1 || $subjectId < 1) {
            return false;
        }

        return $topicId > 0
            ? EducationTopic::query()
                ->catalog()
                ->whereKey($topicId)
                ->where('subject_id', $subjectId)
                ->where('grade_id', $gradeId)
                ->exists()
            : EducationTopic::query()
                ->ownedBy($this->user()?->getAuthIdentifier())
                ->whereKey(abs($topicId))
                ->where('subject_id', $subjectId)
                ->where('grade_id', $gradeId)
                ->exists();
    }

    private function validateTaskCounts(Validator $validator): void
    {
        $counts = $this->normalizedTaskTypeCounts();
        $taskCount = max(0, (int) $this->input('task_count'));
        $selectedTypes = array_values(array_filter(
            (array) $this->input('task_types', []),
            fn ($type): bool => in_array($type, self::ALLOWED_TASK_TYPES, true),
        ));
        $selectedLookup = array_fill_keys($selectedTypes, true);
        $total = array_sum($counts);

        if ($total < 1) {
            $validator->errors()->add('task_type_counts', __('materials.errors.task_required'));

            return;
        }

        if ($total > self::MAX_TASK_COUNT) {
            $validator->errors()->add('task_type_counts', __('materials.errors.task_count_mismatch'));

            return;
        }

        if ($taskCount !== $total) {
            $validator->errors()->add('task_type_counts', __('materials.errors.task_count_mismatch'));
        }

        foreach ($counts as $type => $count) {
            if ($count > 0 && ! isset($selectedLookup[$type])) {
                $validator->errors()->add('task_types', __('materials.errors.task_type_missing_count'));

                return;
            }
        }

        foreach ($selectedTypes as $type) {
            if (($counts[$type] ?? 0) < 1) {
                $validator->errors()->add('task_type_counts', __('materials.errors.task_type_missing_count'));

                return;
            }
        }
    }

    private function normalizedTaskTypeCounts(): array
    {
        $counts = array_fill_keys(self::ALLOWED_TASK_TYPES, 0);
        $rawCounts = $this->input('task_type_counts');

        if (is_array($rawCounts)) {
            foreach (self::ALLOWED_TASK_TYPES as $type) {
                $counts[$type] = max(0, (int) ($rawCounts[$type] ?? 0));
            }

            return $counts;
        }

        $taskTypes = array_values(array_filter(
            (array) $this->input('task_types', []),
            fn ($type): bool => in_array($type, self::ALLOWED_TASK_TYPES, true),
        ));

        if ($taskTypes === []) {
            return $counts;
        }

        $taskCount = max(1, min(self::MAX_TASK_COUNT, (int) $this->input('task_count', count($taskTypes))));

        for ($index = 0; $index < $taskCount; $index++) {
            $type = $taskTypes[$index % count($taskTypes)];
            $counts[$type]++;
        }

        return $counts;
    }
}
