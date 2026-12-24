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
            ...self::markRules(),
            'clock_lost' => ['sometimes', 'boolean'],
            'reader_name' => ['nullable', 'string', 'max:80'],

            // The client's report of what the recognizer produced, not a server fact. The
            // cap is the passage's own word ceiling at a generous bytes-per-word.
            'transcript' => ['sometimes', 'nullable', 'string', 'max:'.(ReadingPassageText::MAX_WORDS * 32)],

            // The id the recognizer's ready frame carried: uuid4().hex on the service
            // (speech-api app/requestid.py), so exactly 32 lowercase hex characters.
            'speech_request_id' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9a-f]{32}$/'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function markRules(): array
    {
        return [
            'marks' => ['required', 'array', 'min:1', 'max:'.ReadingPassageText::MAX_WORDS],
            'marks.*.index' => ['required', 'integer', 'min:0'],
            'marks.*.state' => ['required', Rule::in([ReadingProbeScorer::STATE_CORRECT, ReadingProbeScorer::STATE_ERROR])],
            'marks.*.label' => ['nullable', Rule::in(ReadingProbeScorer::MISCUE_LABELS)],
        ];
    }
}
