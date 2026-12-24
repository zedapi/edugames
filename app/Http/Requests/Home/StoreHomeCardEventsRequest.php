<?php

namespace App\Http\Requests\Home;

use App\Services\Home\HomeCardEvents;
use App\Services\Home\HomeCardExperiment;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class StoreHomeCardEventsRequest extends FormRequest
{
    private const MAX_BODY_BYTES = 65536;

    public function authorize(HomeCardExperiment $experiment, HomeCardEvents $homeCards): bool
    {
        abort_unless($experiment->enabled(), 404);

        if (strlen($this->getContent()) > self::MAX_BODY_BYTES) {
            $homeCards->recordRefusedBody($this);
            abort(413);
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'context' => ['nullable', 'string', 'max:4096'],
            'events' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'events.*' => ['array'],
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        app(HomeCardEvents::class)->recordRefusedBody($this);

        parent::failedValidation($validator);
    }
}
