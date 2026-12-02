<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\Auth\Concerns\ValidatesRecaptcha;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class ResetPasswordRequest extends FormRequest
{
    use ValidatesRecaptcha;

    public function rules(): array
    {
        return [
            'email' => ['nullable', 'required_with:token', 'email:rfc', 'max:191'],
            'password' => ['required', 'same:password2', Password::min(8)->letters()->numbers()],
            'password2' => ['required', 'string'],
            'token' => ['nullable', 'required_with:email', 'string'],
            'g-recaptcha-response' => $this->recaptchaRules(config('edugames.recaptcha.actions.password_reset', 'auth_password_reset')),
        ];
    }

    public function authorize(): bool
    {
        return true;
    }

    public function messages(): array
    {
        return $this->recaptchaMessages();
    }

    public function attributes(): array
    {
        return [
            'email' => __('auth.email'),
            'password' => __('auth.password'),
            'password2' => __('auth.confirm_password'),
            'token' => __('auth.code'),
        ] + $this->recaptchaAttributes();
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'email' => strtolower(trim((string) $this->input('email'))),
            'token' => trim((string) $this->input('token')),
        ]);
    }
}
