<?php

namespace App\Http\Requests\Chess;

use App\Services\Chess\ChessSocketService;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator as ValidationValidator;

class StoreChessResultRequest extends FormRequest
{
    public const MAX_PLIES = 6000;

    public function authorize(): bool
    {
        app(ChessSocketService::class)->authorizeInternalRequest($this);

        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $controls = array_keys((array) config('chess.controls'));

        return [
            'id' => ['required', 'uuid'],
            'mode' => ['required', 'string', Rule::in((array) config('chess.modes'))],
            'control' => ['required', 'string', Rule::in($controls)],
            'rated' => ['required', 'boolean'],
            'rating_class' => ['nullable', 'string', Rule::in(['blitz', 'rapid'])],
            'white_user_id' => ['nullable', 'integer', 'min:1'],
            'black_user_id' => ['nullable', 'integer', 'min:1'],
            'result' => ['required', 'string', Rule::in((array) config('chess.results'))],
            'reason' => ['required', 'string', Rule::in((array) config('chess.reasons'))],
            'moves' => ['present', 'array', 'max:'.self::MAX_PLIES],
            'moves.*' => ['string', 'regex:/^[a-h][1-8][a-h][1-8][qrbn]?$/'],
            'ply_count' => ['required', 'integer', 'min:0', 'max:'.self::MAX_PLIES],
            'arena_id' => ['nullable', 'uuid', Rule::exists('chess_arenas', 'public_id')],
            'started_at' => ['nullable', 'integer', 'min:0'],
            'ended_at' => ['required', 'integer', 'min:1'],
        ];
    }

    public function withValidator(ValidationValidator $validator): void
    {
        $validator->after(function (ValidationValidator $validator): void {
            $data = $validator->getData();

            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $control = (array) config('chess.controls.'.$data['control']);
            $rated = filter_var($data['rated'], FILTER_VALIDATE_BOOL);
            $white = $data['white_user_id'] ?? null;
            $black = $data['black_user_id'] ?? null;

            $checks = [
                'ply_count' => (int) $data['ply_count'] === count((array) $data['moves']),
                'players' => $white === null || $black === null || (int) $white !== (int) $black,
                'rated' => ! $rated || (
                    in_array($data['mode'], (array) config('chess.rated_modes'), true)
                    && ($data['rating_class'] ?? null) === ($control['class'] ?? null)
                    && ($control['class'] ?? null) !== null
                ),
                'arena_id' => ($data['mode'] === 'arena') === (($data['arena_id'] ?? null) !== null),
                'arena_control' => $data['mode'] !== 'arena' || in_array($data['control'], (array) config('chess.arena_controls'), true),
            ];

            foreach ($checks as $field => $valid) {
                if (! $valid) {
                    $validator->errors()->add($field, 'invalid');
                }
            }
        });
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'ok' => false,
            'error' => 'invalid_result',
            'fields' => array_keys($validator->errors()->messages()),
        ], 422));
    }
}
