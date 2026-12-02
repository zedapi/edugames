<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\Auth\Concerns\ValidatesRecaptcha;
use Illuminate\Foundation\Http\FormRequest;

class VerifyCodeRequest extends FormRequest
{
    use ValidatesRecaptcha;

    public function rules(): array
    {
        return [
            'code' => ['required', 'digits:6'],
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
        return [
            'code' => __('auth.code'),
        ] + $this->recaptchaAttributes();
    }

    private function recaptchaAction(): string
    {
        $method = (string) $this->route()?->getActionMethod();

        return $method === 'verifyRegister'
            ? config('edugames.recaptcha.actions.register_verify', 'auth_register_verify')
            : config('edugames.recaptcha.actions.password_verify', 'auth_password_verify');
    }
}
