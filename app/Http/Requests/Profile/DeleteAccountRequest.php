<?php

namespace App\Http\Requests\Profile;

use App\Support\RecentAuthentication;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class DeleteAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $currentPasswordRules = (string) $this->user()?->getAttribute('registered_via') === 'google'
            ? ['nullable', 'string']
            : ['required', 'string', 'current_password'];

        return [
            'current_password' => $currentPasswordRules,
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        if (isset($validator->failed()['current_password']['CurrentPassword'])) {
            RecentAuthentication::recordFailure($this, 'delete_account');
        }

        parent::failedValidation($validator);
    }

    public function messages(): array
    {
        return [
            'current_password.required' => __('validation.required', ['attribute' => __('profile.current_password')]),
            'current_password.current_password' => __('profile.password_current_invalid'),
        ];
    }

    public function attributes(): array
    {
        return [
            'current_password' => __('profile.current_password'),
        ];
    }
}
