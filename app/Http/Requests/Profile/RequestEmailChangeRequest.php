<?php

namespace App\Http\Requests\Profile;

use App\Support\EmailTypoRefusal;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class RequestEmailChangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'email' => [
                'bail',
                'required',
                'ascii',
                'email:rfc',
                'max:191',
                Rule::unique('users', 'email')->ignore($this->user()?->getAuthIdentifier()),
            ],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->has('email')) {
                    return;
                }

                EmailTypoRefusal::refuse($validator, 'email', (string) $this->input('email'));
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'email' => strtolower(trim((string) $this->input('email'))),
        ]);
    }

    public function messages(): array
    {
        return [
            'email.ascii' => __('auth.validation.email_format'),
        ];
    }

    public function attributes(): array
    {
        return [
            'email' => __('auth.email'),
        ];
    }
}
