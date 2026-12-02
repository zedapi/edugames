<?php

namespace App\Http\Requests\Notifications;

use App\Rules\PublicHttpsEndpoint;
use Illuminate\Foundation\Http\FormRequest;

class StoreBrowserPushSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'endpoint' => ['required', 'string', 'max:4000', 'url', 'starts_with:https://', new PublicHttpsEndpoint],
            'expirationTime' => ['nullable', 'numeric'],
            'contentEncoding' => ['nullable', 'string', 'in:aesgcm,aes128gcm'],
            'keys' => ['required', 'array'],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $keys = $this->input('keys');

        $this->merge([
            'endpoint' => trim((string) $this->input('endpoint')),
            'contentEncoding' => trim((string) $this->input('contentEncoding')),
            'keys' => is_array($keys) ? [
                'p256dh' => trim((string) ($keys['p256dh'] ?? '')),
                'auth' => trim((string) ($keys['auth'] ?? '')),
            ] : [],
        ]);
    }
}
