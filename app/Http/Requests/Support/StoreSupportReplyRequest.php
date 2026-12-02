<?php

namespace App\Http\Requests\Support;

use App\Models\SupportTicket;
use App\Support\UploadPolicy;
use Illuminate\Foundation\Http\FormRequest;

class StoreSupportReplyRequest extends FormRequest
{
    public function authorize(): bool
    {
        $ticket = $this->route('ticket');

        return $ticket instanceof SupportTicket
            && ($this->user()?->can('reply', $ticket) ?? false);
    }

    public function rules(): array
    {
        $maxFiles = (int) config('support.attachments.max_files', 5);
        $maxSizeKb = (int) config('support.attachments.max_size_kb', UploadPolicy::DEFAULT_IMAGE_MAX_KB);
        $extensions = implode(',', (array) config('support.attachments.extensions', []));
        $mimetypes = implode(',', (array) config('support.attachments.mimetypes', []));

        return [
            'message' => ['nullable', 'required_without:attachments', 'string', 'max:'.$this->messageMaxLength()],
            'reply_to_id' => ['nullable', 'integer'],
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

    public function messageMaxLength(): int
    {
        return (int) config('support.messages.max_length', 8000);
    }

    public function attributes(): array
    {
        return [
            'message' => __('support.fields.message'),
            'attachments' => __('support.fields.attachments'),
            'attachments.*' => __('support.fields.attachment'),
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'message' => trim((string) $this->input('message')),
        ]);
    }
}
