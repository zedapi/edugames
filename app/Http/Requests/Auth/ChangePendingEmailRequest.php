<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\Auth\Concerns\ValidatesRecaptcha;
use App\Support\EmailTypoRefusal;
use App\Support\EmailTypoSuggester;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ChangePendingEmailRequest extends FormRequest
{
    use ValidatesRecaptcha;

    public function rules(): array
    {
        return [
            'email' => [
                'required',
                'ascii',
                'email:rfc',
                'max:191',
                Rule::unique('users', 'email')->ignore((int) $this->session()->get('auth.pending_verification_user_id')),
            ],
            'g-recaptcha-response' => $this->recaptchaRules(config('edugames.recaptcha.actions.register_resend', 'auth_register_resend')),
        ];
    }

    public function authorize(): bool
    {
        return (int) $this->session()->get('auth.pending_verification_user_id') > 0;
    }

    public function messages(): array
    {
        return [
            'email.required' => __('auth.validation.email_required'),
            'email.ascii' => __('auth.validation.email_format'),
            'email.email' => __('auth.validation.email_format'),
            'email.unique' => __('auth.validation.email_registered'),
        ] + $this->recaptchaMessages();
    }

    public function attributes(): array
    {
        return [
            'email' => __('auth.email'),
        ] + $this->recaptchaAttributes();
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->has('email')) {
                    return;
                }

                $email = (string) $this->input('email');

                if (EmailTypoRefusal::refuse($validator, 'email', $email)) {
                    return;
                }

                $suggestion = EmailTypoSuggester::suggest($email);

                if ($suggestion === null || $this->session()->get('auth.change_email_typo_warned') === $email) {
                    return;
                }

                $this->session()->put('auth.change_email_typo_warned', $email);
                $validator->errors()->add('email', __('auth.validation.email_typo', ['suggestion' => $suggestion]));
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'email' => strtolower(trim((string) $this->input('email'))),
        ]);
    }
}
