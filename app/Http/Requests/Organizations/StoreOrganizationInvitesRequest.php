<?php

namespace App\Http\Requests\Organizations;

use App\Enums\OrganizationRole;
use App\Support\EmailTypoRefusal;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreOrganizationInvitesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * The console textarea is split into `emails[]` by Alpine. Splitting the raw value
     * here too keeps the form working when that script never runs, instead of failing
     * with "emails is required" against a field the person cannot see.
     */
    protected function prepareForValidation(): void
    {
        if (filled($this->input('emails')) || blank($this->input('emails_raw'))) {
            return;
        }

        $this->merge([
            'emails' => array_values(array_filter(
                preg_split('/[\s,;]+/', (string) $this->input('emails_raw')) ?: [],
                static fn (string $email): bool => $email !== '',
            )),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'emails' => ['required', 'array', 'min:1', 'max:50'],
            'emails.*' => ['required', 'email', 'max:255'],
            'role' => ['nullable', Rule::in([OrganizationRole::Teacher->value, OrganizationRole::Admin->value])],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'emails' => __('organization.console.members.email'),
            'emails.*' => __('organization.console.members.email'),
            'role' => __('organization.console.members.role'),
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                foreach ((array) $this->input('emails', []) as $index => $email) {
                    if ($validator->errors()->has("emails.{$index}")) {
                        continue;
                    }

                    EmailTypoRefusal::refuse($validator, "emails.{$index}", (string) $email);
                }
            },
        ];
    }

    public function role(): OrganizationRole
    {
        return OrganizationRole::normalize($this->input('role', OrganizationRole::Teacher->value));
    }

    /**
     * @return array<int, string>
     */
    public function emails(): array
    {
        return array_map(static fn (mixed $email): string => (string) $email, (array) $this->input('emails', []));
    }
}
