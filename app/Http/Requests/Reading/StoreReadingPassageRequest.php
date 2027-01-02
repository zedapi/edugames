<?php

namespace App\Http\Requests\Reading;

use App\Models\ReadingPassage;
use App\Services\Reading\ReadingPassageService;
use App\Services\Reading\ReadingPassageText;
use App\Support\ContentLanguages;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreReadingPassageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $language = $this->input('language');

        if ($language === null || is_string($language)) {
            $this->merge(['language' => ContentLanguages::normalize($language)]);
        }

        $revision = $this->input('revision');
        $this->merge(['revision' => is_scalar($revision) ? (string) $revision : '']);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'revision' => ['nullable', 'string'],
            'title' => ['required', 'string', 'min:2', 'max:120'],
            'language' => ['required', 'string', Rule::in(array_keys((array) config('content_languages', [])))],
            'grade_id' => ['nullable', 'integer', Rule::exists('education_grades', 'id')],
            'body' => ['required', 'string', 'min:40', 'max:20000'],
            'syllable_split' => ['nullable', 'boolean'],
            'visibility' => ['required', Rule::in([ReadingPassage::VISIBILITY_PRIVATE, ReadingPassage::VISIBILITY_PUBLIC])],
            'cover_image' => ReadingPassageService::coverImageRules(),
            'remove_cover_image' => ['nullable', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $words = ReadingPassageText::wordCount((string) $this->input('body', ''));

            if ($words < 10) {
                $validator->errors()->add('body', (string) __('speed_reading.errors.body_too_short'));
            }

            if ($words > ReadingPassageText::MAX_WORDS) {
                $validator->errors()->add('body', (string) __('speed_reading.errors.body_too_long', [
                    'max' => ReadingPassageText::MAX_WORDS,
                ]));
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'title' => (string) __('speed_reading.fields.title'),
            'language' => (string) __('speed_reading.fields.language'),
            'grade_id' => (string) __('speed_reading.fields.grade'),
            'body' => (string) __('speed_reading.fields.body'),
            'syllable_split' => (string) __('speed_reading.fields.syllable_split'),
            'visibility' => (string) __('speed_reading.fields.visibility'),
            'cover_image' => (string) __('speed_reading.fields.cover_image'),
        ];
    }
}
