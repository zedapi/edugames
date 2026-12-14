<?php

namespace App\Http\Requests\Reading;

use App\Services\Reading\ReadingPassageText;
use App\Services\Reading\ReadingProbeScorer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SubmitReadingProbeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'play_token' => ['required', 'string', 'size:40'],
            'marks' => ['required', 'array', 'min:1', 'max:'.ReadingPassageText::MAX_WORDS],
            'marks.*.index' => ['required', 'integer', 'min:0'],
            'marks.*.state' => ['required', Rule::in([ReadingProbeScorer::STATE_CORRECT, ReadingProbeScorer::STATE_ERROR])],
            'marks.*.label' => ['nullable', Rule::in(ReadingProbeScorer::MISCUE_LABELS)],
            'reader_name' => ['nullable', 'string', 'max:80'],
        ];
    }
}
