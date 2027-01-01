<?php

namespace App\Http\Requests\Organizations;

use Illuminate\Foundation\Http\FormRequest;

class JoinOrganizationRequest extends FormRequest
{
    public const MAX_LENGTH = 12;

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
            'join_code' => ['required', 'string', 'min:6', 'max:'.self::MAX_LENGTH],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['join_code' => __('organization.teacher.join_code')];
    }

    public function joinCode(): string
    {
        return strtoupper(trim((string) $this->input('join_code')));
    }
}
