<?php

namespace App\Http\Requests\Live;

use App\Models\LiveSession;
use App\Services\Live\LiveSupervisorClient;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

class ReportLiveSessionRequest extends FormRequest
{
    private const COUNTER_MAX = 4294967295;

    private const EARLIEST_FRAME_MS = 1000000000000;

    public function authorize(): bool
    {
        app(LiveSupervisorClient::class)->authorizeInternalRequest($this);

        return true;
    }

    protected function prepareForValidation(): void
    {
        $firstFrameAt = filter_var($this->input('first_frame_at'), FILTER_VALIDATE_INT, ['options' => [
            'min_range' => self::EARLIEST_FRAME_MS,
            'max_range' => (int) now()->addMinutes(5)->getTimestampMs(),
        ]]);

        $this->merge(['first_frame_at' => $firstFrameAt === false ? null : $firstFrameAt]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $idle = $this->input('phase') === LiveSession::PHASE_IDLE;

        return [
            'phase' => ['required', 'string', Rule::in(LiveSession::PHASES)],
            'session_id' => $idle ? ['present', 'prohibited'] : ['required', 'integer', 'min:1'],
            'revision' => [$idle ? 'nullable' : 'required', 'integer', 'min:0', 'max:'.self::COUNTER_MAX],
            'reason' => ['nullable', 'string', 'max:64', 'regex:/\A[a-z0-9_-]+\z/'],
            'shown' => ['nullable', 'string', Rule::in(LiveSession::SHOWN)],
            'room' => ['nullable', 'array'],
            'room.choice' => ['nullable', 'integer', 'min:0', 'max:'.self::COUNTER_MAX],
            'room.state' => ['nullable', 'string', 'max:32', 'regex:/\A[a-z_]+\z/'],
            'sound' => ['nullable', 'array'],
            'sound.music' => ['required_with:sound', 'boolean'],
            'sound.effects' => ['required_with:sound', 'boolean'],
            'first_frame_at' => ['nullable', 'integer'],
            'encoder' => ['nullable', 'array'],
            'encoder.fps' => ['nullable', 'numeric', 'min:0'],
            'encoder.speed' => ['nullable', 'numeric', 'min:0'],
            'encoder.dropped' => ['nullable', 'integer', 'min:0'],
            'encoder.kbps' => ['nullable', 'numeric', 'min:0'],
            'restarts' => ['nullable', 'integer', 'min:0', 'max:'.self::COUNTER_MAX],
            'supervisor_started_at' => ['nullable', 'integer', 'min:0'],
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'ok' => false,
            'error' => 'invalid_report',
            'fields' => array_keys($validator->errors()->messages()),
        ], 422));
    }
}
