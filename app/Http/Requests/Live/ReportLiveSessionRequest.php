<?php

namespace App\Http\Requests\Live;

use App\Models\LiveSession;
use App\Services\Live\LiveShow;
use App\Services\Live\LiveSupervisorClient;
use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

class ReportLiveSessionRequest extends FormRequest
{
    private const COUNTER_MAX = 4294967295;

    private const EARLIEST_FRAME_MS = 1000000000000;

    private const SHOW_SECONDS_MAX = 86400;

    private const SHOW_COUNT_MAX = 1000;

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
            'show' => ['nullable', 'array'],
            'show.plan' => ['nullable', 'array', $this->fitsThePlan(...)],
            ...(is_array($this->input('show.plan')) ? $this->planRules($this->input('show.plan.format')) : []),
        ];
    }

    private function fitsThePlan(string $attribute, mixed $value, Closure $fail): void
    {
        if (strlen((string) json_encode($value)) > LiveShow::PLAN_BYTES) {
            $fail('The :attribute is too long.');
        }
    }

    private function startsRise(string $attribute, mixed $value, Closure $fail): void
    {
        $before = -1;

        foreach (is_array($value) ? $value : [] as $match) {
            $start = is_array($match) ? $match[0] ?? null : null;

            if (! is_int($start) || $start <= $before) {
                $fail('The matches of :attribute do not follow each other.');

                return;
            }

            $before = $start;
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function planRules(mixed $format): array
    {
        $matches = is_string($format) ? LiveShow::MATCHES[$format] ?? null : null;
        $second = ['integer:strict', 'min:0', 'max:'.self::SHOW_SECONDS_MAX];
        $count = ['integer:strict', 'min:0', 'max:'.self::SHOW_COUNT_MAX];
        $character = ['string', Rule::in(LiveShow::CHARACTERS)];
        $isPlayed = $matches !== 0;

        return [
            'show.plan.version' => ['required', 'string', 'regex:/\A1-[0-9a-f]{12}\z/'],
            'show.plan.format' => ['required', 'string', Rule::in(array_keys(LiveShow::MATCHES))],
            'show.plan.rounds' => ['required', ...$count],
            'show.plan.used' => ['required', 'list', 'size:2'],
            'show.plan.used.*' => ['required', ...$count],
            'show.plan.matches' => ['present', 'list', $matches === null ? 'max:'.max(LiveShow::MATCHES) : 'size:'.$matches, $this->startsRise(...)],
            'show.plan.matches.*' => ['required', 'list', 'size:6'],
            'show.plan.matches.*.0' => ['required', ...$second],
            'show.plan.matches.*.1' => ['required', 'string', Rule::in(LiveShow::STAGES)],
            'show.plan.matches.*.2' => ['required', ...$character],
            'show.plan.matches.*.3' => ['required', 'different:show.plan.matches.*.2', ...$character],
            'show.plan.matches.*.4' => ['required', ...$count],
            'show.plan.matches.*.5' => ['required', ...$count],
            'show.plan.champion' => $isPlayed ? ['required', ...$character] : ['present', 'prohibited'],
            'show.plan.finalist' => $isPlayed ? ['required', 'different:show.plan.champion', ...$character] : ['present', 'prohibited'],
            'show.plan.half' => ['present', 'list', $isPlayed ? 'size:2' : 'size:0'],
            'show.plan.half.*' => ['required', 'distinct', 'different:show.plan.champion', 'different:show.plan.finalist', ...$character],
            'show.plan.final_second' => $isPlayed ? ['required', ...$second, 'gt:show.plan.matches.'.max(0, (int) $matches - 1).'.0'] : ['present', 'prohibited'],
            'show.plan.end_second' => ['required', ...$second, ...($isPlayed ? ['gte:show.plan.final_second'] : [])],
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
