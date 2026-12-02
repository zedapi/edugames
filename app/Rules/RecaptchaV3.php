<?php

namespace App\Rules;

use App\Services\Security\RecaptchaVerifier;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\Request;

class RecaptchaV3 implements ValidationRule
{
    public function __construct(
        private readonly string $action,
        private readonly Request $request,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $token = is_string($value) ? $value : '';

        if (! app(RecaptchaVerifier::class)->verify($token, $this->action, $this->request)) {
            $fail(__('auth.validation.recaptcha_failed'));
        }
    }
}
