<?php

namespace App\Http\Requests\Organizations;

use App\Http\Requests\Organizations\Concerns\NamesOrganizationAttributes;
use App\Http\Requests\Organizations\Concerns\ValidatesOrganizationAddress;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOrganizationLeadRequest extends FormRequest
{
    use NamesOrganizationAttributes;
    use ValidatesOrganizationAddress;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge([
            'organization_name' => ['required', 'string', 'max:160'],
            'organization_type' => ['required', 'string', Rule::in((array) config('organizations.types', []))],
            'contact_name' => ['required', 'string', 'max:160'],
            'contact_job_title' => ['required', 'string', 'max:120'],
            'contact_email' => ['required', 'email', 'max:255'],
            // A school answers a call far more reliably than an e-mail in this market.
            'contact_phone' => ['required', 'string', 'max:32'],
            'teacher_count' => ['required', 'integer', 'min:1', 'max:65535'],
            'student_count' => ['nullable', 'integer', 'min:0', 'max:16777215'],
            'note' => ['nullable', 'string', 'max:2000'],
            'consent' => ['accepted'],
        ], $this->addressRules());
    }

    public function isHoneypotFilled(): bool
    {
        return trim((string) $this->input('website')) !== '';
    }
}
