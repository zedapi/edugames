<?php

namespace App\Http\Requests\Home;

use App\Services\Home\HomeCardExperiment;
use Illuminate\Foundation\Http\FormRequest;

class StoreHomeCardEventsRequest extends FormRequest
{
    public function authorize(HomeCardExperiment $experiment): bool
    {
        abort_unless($experiment->enabled(), 404);

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'context' => ['nullable', 'string'],
            'events' => ['required', 'array', 'list', 'min:1', 'max:20'],
            'events.*' => ['array'],
        ];
    }
}
