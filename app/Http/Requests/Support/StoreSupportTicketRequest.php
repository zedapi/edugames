<?php

namespace App\Http\Requests\Support;

use App\Models\SupportTicket;
use App\Support\UploadPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSupportTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', SupportTicket::class) ?? false;
    }

    public function rules(): array
    {
        $maxFiles = (int) config('support.attachments.max_files', 5);
        $maxSizeKb = (int) config('support.attachments.max_size_kb', UploadPolicy::DEFAULT_IMAGE_MAX_KB);
        $extensions = implode(',', (array) config('support.attachments.extensions', []));
        $mimetypes = implode(',', (array) config('support.attachments.mimetypes', []));

        return [
            'category' => ['required', 'string', Rule::in(SupportTicket::categories())],
            'subject' => ['required', 'string', 'min:3', 'max:200'],
            'message' => ['required', 'string', 'min:3', 'max:'.(int) config('support.messages.max_length', 8000)],
            'attachments' => ['nullable', 'array', 'max:'.$maxFiles],
            'attachments.*' => [
                'file',
                'max:'.$maxSizeKb,
                'extensions:'.$extensions,
                'mimes:'.$extensions,
                'mimetypes:'.$mimetypes,
            ],
        ];
    }

    public function attributes(): array
    {
        return [
            'category' => __('support.fields.category'),
            'subject' => __('support.fields.subject'),
            'message' => __('support.fields.message'),
            'attachments' => __('support.fields.attachments'),
            'attachments.*' => __('support.fields.attachment'),
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'category' => trim((string) $this->input('category')),
            'subject' => trim((string) $this->input('subject')),
            'message' => trim((string) $this->input('message')),
        ]);
    }
}
