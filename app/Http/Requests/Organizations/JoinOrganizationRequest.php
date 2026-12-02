<?php

namespace App\Http\Requests\Organizations;

use Illuminate\Foundation\Http\FormRequest;

class JoinOrganizationRequest extends FormRequest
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
            'join_code' => ['required', 'string', 'min:6', 'max:12'],
        ];
    }

    public function joinCode(): string
    {
        return strtoupper(trim((string) $this->input('join_code')));
    }
}
