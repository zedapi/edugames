<?php

namespace App\Http\Requests\Organizations;

use App\Http\Requests\Organizations\Concerns\NamesOrganizationAttributes;
use App\Http\Requests\Organizations\Concerns\ValidatesOrganizationAddress;
use App\Services\Organizations\OrganizationInvoiceAvailability;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

class StoreTeamInvoiceRequest extends FormRequest
{
    use NamesOrganizationAttributes;
    use ValidatesOrganizationAddress;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $availability = app(OrganizationInvoiceAvailability::class);

        if (! $availability->isOpen()) {
            throw new HttpResponseException($availability->closedResponse($this));
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge([
            'seats' => ['required', 'integer', 'min:1', 'max:9999'],
            'name' => ['required', 'string', 'max:160'],
            'type' => ['required', 'string', Rule::in((array) config('organizations.types', []))],
            'contact_phone' => ['required', 'string', 'max:32'],
            'student_count' => ['nullable', 'integer', 'min:0', 'max:16777215'],
            'job_title' => ['nullable', 'string', 'max:120'],

            'legal_name' => ['required', 'string', 'max:255'],
            'tin' => ['required', 'string', 'regex:/^\d{9}$|^\d{14}$/'],
            'oked' => ['nullable', 'string', 'regex:/^\d{5}$/'],
            'vat_registered' => ['nullable', 'boolean'],
            'vat_code' => ['nullable', 'string', 'max:16'],
            'bank_name' => ['required', 'string', 'max:160'],
            'bank_mfo' => ['required', 'string', 'regex:/^\d{5}$/'],
            'bank_account' => ['required', 'string', 'regex:/^\d{20}$/'],
            'legal_address' => ['required', 'string', 'max:255'],
            'director_name' => ['required', 'string', 'max:160'],
            'billing_email' => ['required', 'email', 'max:255'],
            'billing_phone' => ['required', 'string', 'max:32'],
        ], $this->addressRules());
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'tin.regex' => __('organization.errors.tin_format'),
            'oked.regex' => __('organization.errors.oked_format'),
            'bank_mfo.regex' => __('organization.errors.mfo_format'),
            'bank_account.regex' => __('organization.errors.account_format'),
        ];
    }
}
