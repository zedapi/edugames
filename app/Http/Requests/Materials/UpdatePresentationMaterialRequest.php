<?php

namespace App\Http\Requests\Materials;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePresentationMaterialRequest extends FormRequest
{
    /** The generated maximum; an edit may shorten a deck but never grow one past it. */
    private const MAX_SLIDES = 15;

    /** Bytes. A deck of 15 normalized slides is two orders of magnitude below this. */
    private const MAX_BODY_BYTES = 262144;

    /**
     * PHP has the whole body in memory before the application runs, so `post_max_size`
     * and nginx's `client_max_body_size` are the only pre-read bounds; this one refuses
     * ahead of the field rules, so an oversized payload is never walked.
     */
    protected function prepareForValidation(): void
    {
        if ((int) $this->header('Content-Length') > self::MAX_BODY_BYTES
            || strlen((string) $this->getContent()) > self::MAX_BODY_BYTES) {
            abort(413, (string) __('materials.errors.invalid_presentation_payload'));
        }
    }

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'payload' => ['required', 'array'],
            'payload.data.deck.slides' => ['sometimes', 'array', 'max:'.self::MAX_SLIDES],
            'updated_at' => ['required', 'date'],
        ];
    }
}
