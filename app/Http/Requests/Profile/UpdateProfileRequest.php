<?php

namespace App\Http\Requests\Profile;

use App\Services\Auth\UsernameService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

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
                ...UsernameService::reservedAliasRules($this->user()?->username),
                Rule::notIn(UsernameService::reservedUsernames()),
                Rule::unique('users', 'username')->ignore($this->user()?->getAuthIdentifier()),
            ],
            'country_id' => ['nullable', 'integer', Rule::exists('countries', 'id')],
        ];
    }

    protected function prepareForValidation(): void
    {
        $countryId = $this->input('country_id');
        $usernames = app(UsernameService::class);

        $this->merge([
            'name' => trim((string) $this->input('name')),
            'username' => $usernames->normalize((string) $this->input('username')),
            'country_id' => $countryId === '' || $countryId === null ? null : $countryId,
        ]);
    }

    public function attributes(): array
    {
        return [
            'name' => __('auth.name'),
            'username' => __('auth.username'),
            'country_id' => __('profile.country'),
        ];
    }

    public function messages(): array
    {
        return [
            'username.min' => __('auth.validation.username_min'),
            'username.max' => __('auth.validation.username_max'),
            'username.regex' => __('auth.validation.username_format'),
            'username.not_in' => __('auth.validation.username_reserved'),
            'username.not_regex' => __('auth.validation.username_reserved'),
            'username.unique' => __('validation.unique', ['attribute' => __('auth.username')]),
        ];
    }
}
