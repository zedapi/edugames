<?php

namespace App\Http\Requests\Reading;

use App\Services\Reading\ReadingPassageGenerator;
use App\Support\ContentLanguages;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GenerateReadingPassageRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $language = $this->input('language');

        if ($language === null || is_string($language)) {
            $this->merge(['language' => ContentLanguages::normalize($language)]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'topic' => ['required', 'string', 'min:3', 'max:200'],
            'language' => ['required', 'string', Rule::in(ContentLanguages::codes())],
            'grade_label' => ['nullable', 'string', 'max:32'],
            'word_count' => [
                'required',
                'integer',
                'min:'.ReadingPassageGenerator::MIN_WORDS,
                'max:'.ReadingPassageGenerator::MAX_WORDS,
            ],
        ];
    }
}
