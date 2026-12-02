<?php

namespace App\Http\Requests\Materials;

use App\Models\EducationSubject;
use App\Support\Localization;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreEducationTopicRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'name' => trim((string) $this->input('name')),
            'locale' => Localization::normalize((string) ($this->input('locale') ?: app()->getLocale())),
        ]);
    }

    public function rules(): array
    {
        return [
            'grade_id' => ['required', 'integer', Rule::exists('education_grades', 'id')],
            'subject_id' => ['required', 'integer', Rule::exists('education_subjects', 'id')],
            'name' => ['required', 'string', 'max:180'],
            'quarter' => ['nullable', 'integer', 'min:1', 'max:4'],
            'week' => ['nullable', 'integer', 'min:1', 'max:36'],
            'locale' => ['required', 'string', Rule::in(Localization::enabledLocales())],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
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
        });
    }
}
