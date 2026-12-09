<?php

namespace App\Http\Requests\Materials;

use App\Models\EducationSubject;
use App\Support\ContentLanguages;
use App\Support\PresentationTemplates;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class GeneratePresentationRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $merge = [
            'topic' => $this->trimmed('topic'),
            'grade' => $this->trimmed('grade'),
            'subject' => $this->trimmed('subject'),
            'brief' => $this->trimmed('brief'),
        ];

        // A non-string value is left untouched so the `string` rule refuses it with a
        // field error; normalizing or casting it here answers 500 instead of 422.
        $lang = $this->input('lang');

        if ($lang === null || is_string($lang)) {
            $merge['lang'] = ContentLanguages::normalize($lang);
        }

        if (! $this->filled('theme')) {
            $merge['theme'] = PresentationTemplates::AUTO;
        } elseif (is_string($this->input('theme'))) {
            $merge['theme'] = trim((string) $this->input('theme'));
        }

        $this->merge($merge);
    }

    public function rules(): array
    {
        // The engine owns the slide-count set; both validators read the same literal.
        require_once app_path('Services/Presentation/DeckEngine.php');

        return [
            'topic' => ['required', 'string', 'min:3', 'max:200'],
            'grade_id' => ['nullable', 'integer', Rule::exists('education_grades', 'id')],
            'subject_id' => ['nullable', 'integer', Rule::exists('education_subjects', 'id')],
            'grade' => ['nullable', 'string', 'max:80', 'required_without:grade_id'],
            'subject' => ['nullable', 'string', 'max:100', 'required_without:subject_id'],
            'level' => ['required', Rule::in(['school', 'college', 'university'])],
            'lang' => ['required', 'string', Rule::in(ContentLanguages::codes())],
            'brief' => ['nullable', 'string', 'max:600'],
            'theme' => ['required', 'string', Rule::in([PresentationTemplates::AUTO, ...PresentationTemplates::ids()])],
            'slide_count' => ['required', 'integer', Rule::in(deck_slide_counts())],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $gradeId = max(0, (int) $this->input('grade_id'));
            $subjectId = max(0, (int) $this->input('subject_id'));

            if ($gradeId < 1 || $subjectId < 1) {
                return;
            }

            $matches = EducationSubject::query()
                ->whereKey($subjectId)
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

    private function trimmed(string $key): ?string
    {
        $value = $this->input($key);

        return is_string($value) ? trim($value) : null;
    }
}
