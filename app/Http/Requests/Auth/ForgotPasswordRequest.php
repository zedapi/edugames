<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\Auth\Concerns\ValidatesRecaptcha;
use Illuminate\Foundation\Http\FormRequest;

class ForgotPasswordRequest extends FormRequest
{
    use ValidatesRecaptcha;

    public function rules(): array
    {
        return [
            'email' => ['bail', 'required', 'ascii', 'email:rfc', 'max:191'],
            'g-recaptcha-response' => $this->recaptchaRules(config('edugames.recaptcha.actions.password_request', 'auth_password_request')),
        ];
    }

    public function authorize(): bool
    {
        return true;
    }

    public function messages(): array
    {
        return [
            'email.ascii' => __('auth.validation.email_format'),
        ] + $this->recaptchaMessages();
    }

    public function attributes(): array
    {
        return [
            'email' => __('auth.email'),
        ] + $this->recaptchaAttributes();
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'email' => strtolower(trim((string) $this->input('email'))),
        ]);
    }
}
