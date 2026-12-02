<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\Auth\Concerns\ValidatesRecaptcha;
use Illuminate\Foundation\Http\FormRequest;

class ResendVerificationCodeRequest extends FormRequest
{
    use ValidatesRecaptcha;

    public function rules(): array
    {
        return [
            'g-recaptcha-response' => $this->recaptchaRules($this->recaptchaAction()),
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
        return $this->recaptchaAttributes();
    }

    private function recaptchaAction(): string
    {
        $method = (string) $this->route()?->getActionMethod();

        return $method === 'resendRegisterCode'
            ? config('edugames.recaptcha.actions.register_resend', 'auth_register_resend')
            : config('edugames.recaptcha.actions.password_request', 'auth_password_request');
    }
}
