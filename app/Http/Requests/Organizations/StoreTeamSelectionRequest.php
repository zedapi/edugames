<?php

namespace App\Http\Requests\Organizations;

use Illuminate\Foundation\Http\FormRequest;

class StoreTeamSelectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // The seat count is a hint: OrganizationQuoteService re-derives every
            // amount server-side and clamps the range again.
            'seats' => ['required', 'integer', 'min:1', 'max:9999'],
            'channel' => ['nullable', 'string', 'in:card,invoice'],
            'organization' => ['nullable', 'uuid'],
        ];
    }
}
