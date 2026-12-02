<?php

namespace App\Http\Requests\Auth\Concerns;

use App\Rules\RecaptchaV3;

trait ValidatesRecaptcha
{
    protected function recaptchaRules(string $action): array
    {
        if (! (bool) config('edugames.recaptcha.enabled', false)) {
            return ['nullable', 'string'];
        }

        return ['bail', 'required', 'string', new RecaptchaV3($action, $this)];
    }

    protected function recaptchaMessages(): array
    {
        return [
            'g-recaptcha-response.required' => __('auth.validation.recaptcha_required'),
            'g-recaptcha-response.string' => __('auth.validation.recaptcha_failed'),
        ];
    }

    protected function recaptchaAttributes(): array
    {
        return [
            'g-recaptcha-response' => __('auth.security_check'),
        ];
    }
}
