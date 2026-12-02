<?php

namespace App\Http\Requests\Organizations;

use App\Enums\OrganizationRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateOrganizationMemberRequest extends FormRequest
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
            // Each field is optional on its own, but a request carrying neither reaches
            // no Gate at all and still answers with a success flash.
            'role' => ['required_without:seat_action', 'nullable', Rule::in([OrganizationRole::Teacher->value, OrganizationRole::Admin->value])],
            'seat_action' => ['required_without:role', 'nullable', 'string', 'in:suspend,resume'],
        ];
    }
}
