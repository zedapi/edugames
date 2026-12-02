<?php

namespace App\Http\Requests\Profile;

use App\Services\Auth\UsernameService;
use Illuminate\Foundation\Http\FormRequest;

class CheckUsernameAvailabilityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'username' => [
                'required',
                'string',
                'min:3',
                'max:32',
                'regex:'.UsernameService::REGEX,
            ],
        ];
    }

    protected function prepareForValidation(): void
    {
        $usernames = app(UsernameService::class);

        $this->merge([
            'username' => $usernames->normalize((string) $this->input('username')),
        ]);
    }

    public function attributes(): array
    {
        return [
            'username' => __('auth.username'),
        ];
    }

    public function messages(): array
    {
        return [
            'username.min' => __('auth.validation.username_min'),
            'username.max' => __('auth.validation.username_max'),
            'username.regex' => __('auth.validation.username_format'),
        ];
    }
}
