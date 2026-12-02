<?php

namespace App\Http\Requests\Notifications;

use Illuminate\Foundation\Http\FormRequest;

class DestroyBrowserPushSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'endpoint' => ['required', 'string', 'max:4000', 'url', 'starts_with:https://'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'endpoint' => trim((string) $this->input('endpoint')),
        ]);
    }
}
