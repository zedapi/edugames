<?php

namespace App\Http\Requests\Organizations;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DecideJoinRequestRequest extends FormRequest
{
    private const APPROVE = 'approve';

    private const REFUSE = 'refuse';

    private const REFUSE_ON_OLD_PAGE = 'reject';

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'decision' => ['bail', 'required', 'string', Rule::in([self::APPROVE, self::REFUSE, self::REFUSE_ON_OLD_PAGE])],
            'version' => ['nullable', 'integer'],
        ];
    }

    public function approves(): bool
    {
        return $this->validated('decision') === self::APPROVE;
    }

    public function version(): ?int
    {
        return $this->filled('version') ? (int) $this->validated('version') : null;
    }
}
