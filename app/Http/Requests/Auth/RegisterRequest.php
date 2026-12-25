<?php

namespace App\Http\Requests\Auth;

use App\Http\Requests\Auth\Concerns\ValidatesRecaptcha;
use App\Services\Auth\UsernameService;
use App\Support\EmailTypoRefusal;
use App\Support\EmailTypoSuggester;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

class RegisterRequest extends FormRequest
{
    use ValidatesRecaptcha;

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'username' => [
                'required',
                'string',
                'min:3',
                'max:32',
                'regex:'.UsernameService::REGEX,
                ...UsernameService::reservedAliasRules(),
                Rule::notIn(UsernameService::reservedUsernames()),
                'unique:users,username',
            ],
            'email' => ['required', 'ascii', 'email:rfc', 'max:191', 'unique:users,email'],
            'password' => ['required', 'same:password2', Password::min(8)->letters()->numbers()],
            'password2' => ['required', 'string'],
            'g-recaptcha-response' => $this->recaptchaRules(config('edugames.recaptcha.actions.register', 'auth_register')),
        ];
    }

    public function authorize(): bool
    {
        return true;
    }

    public function messages(): array
    {
        return [
            'name.required' => __('auth.validation.name_required'),
            'name.max' => __('auth.validation.name_max'),
            'username.required' => __('auth.validation.username_required'),
            'username.min' => __('auth.validation.username_min'),
            'username.max' => __('auth.validation.username_max'),
            'username.regex' => __('auth.validation.username_format'),
            'username.not_in' => __('auth.validation.username_reserved'),
            'username.not_regex' => __('auth.validation.username_reserved'),
            'username.unique' => __('validation.unique', ['attribute' => __('auth.username')]),
            'email.required' => __('auth.validation.email_required'),
            'email.ascii' => __('auth.validation.email_format'),
            'email.email' => __('auth.validation.email_format'),
            'email.unique' => __('auth.validation.email_registered'),
            'password.required' => __('auth.validation.password_required'),
            'password.same' => __('auth.validation.password2_match'),
            'password.min' => __('auth.validation.password_min'),
            'password.letters' => __('auth.validation.password_letter'),
            'password.numbers' => __('auth.validation.password_number'),
            'password2.required' => __('auth.validation.password2_required'),
        ] + $this->recaptchaMessages();
    }

    public function attributes(): array
    {
        return [
            'name' => __('auth.name'),
            'username' => __('auth.username'),
            'email' => __('auth.email'),
            'password' => __('auth.password'),
            'password2' => __('auth.confirm_password'),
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

                if ($suggestion === null
                    || $this->session()->get('auth.email_typo_warned') === $email
                    || strtolower(trim((string) $this->input('email_suggestion_shown'))) === $email) {
                    return;
                }

                $this->session()->put('auth.email_typo_warned', $email);
                $validator->errors()->add('email', __('auth.validation.email_typo', ['suggestion' => $suggestion]));
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        $usernames = app(UsernameService::class);

        $this->merge([
            'username' => $usernames->normalize((string) $this->input('username')),
            'email' => strtolower(trim((string) $this->input('email'))),
        ]);
    }
}
