<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\Auth\Concerns\ValidatesRecaptcha;
use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
{
    use ValidatesRecaptcha;

    public function rules(): array
    {
        return [
            'username' => ['required', 'string', 'max:191'],
            'password' => ['required', 'string'],
            'remember' => ['nullable', 'boolean'],
            'g-recaptcha-response' => $this->recaptchaRules(config('edugames.recaptcha.actions.login', 'auth_login')),
        ];
    }

    public function authorize(): bool
    {
        return true;
    }

    public function messages(): array
    {
        return [
            'username.required' => __('auth.validation.username_required'),
            'password.required' => __('auth.validation.password_required'),
        ] + $this->recaptchaMessages();
    }

    public function attributes(): array
    {
        return [
            'username' => __('auth.username'),
            'password' => __('auth.password'),
            'remember' => __('auth.keep_logged_in'),
        ] + $this->recaptchaAttributes();
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'username' => strtolower(trim((string) $this->input('username'))),
            'remember' => $this->boolean('remember'),
        ]);
    }
}
