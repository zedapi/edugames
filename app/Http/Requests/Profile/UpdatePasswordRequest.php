<?php

namespace App\Http\Requests\Profile;

use App\Support\RecentAuthentication;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class UpdatePasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $currentPasswordRules = $this->requiresCurrentPassword()
            ? ['required', 'string', 'current_password']
            : ['nullable', 'string'];

        return [
            'current_password' => $currentPasswordRules,
            'password' => ['required', 'different:current_password', 'same:password2', Password::min(8)->letters()->numbers()],
            'password2' => ['required', 'string'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->filled('password_confirmation') && ! $this->filled('password2')) {
            $this->merge([
                'password2' => $this->input('password_confirmation'),
            ]);
        }
    }

    protected function failedValidation(Validator $validator): void
    {
        if (isset($validator->failed()['current_password']['CurrentPassword'])) {
            RecentAuthentication::recordFailure($this, 'update_password');
        }

        parent::failedValidation($validator);
    }

    public function messages(): array
    {
        return [
            'current_password.required' => __('validation.required', ['attribute' => __('profile.current_password')]),
            'current_password.current_password' => __('profile.password_current_invalid'),
            'password.required' => __('auth.validation.password_required'),
            'password.different' => __('profile.password_must_differ'),
            'password.same' => __('auth.validation.password2_match'),
            'password.min' => __('auth.validation.password_min'),
            'password.letters' => __('auth.validation.password_letter'),
            'password.numbers' => __('auth.validation.password_number'),
            'password2.required' => __('auth.validation.password2_required'),
        ];
    }

    public function attributes(): array
    {
        return [
            'current_password' => __('profile.current_password'),
            'password' => __('auth.new_password'),
            'password2' => __('auth.confirm_password'),
        ];
    }

    private function requiresCurrentPassword(): bool
    {
        $user = $this->user();

        if (! $user) {
            return true;
        }

        return ! ($user->registered_via === 'google' && $user->password_changed_at === null);
    }
}
