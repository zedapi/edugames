<?php

namespace App\Http\Controllers;

use App\Http\Requests\MintSpeechTokenRequest;
use App\Http\Requests\ReleaseSpeechRunRequest;
use App\Models\ReadingPassage;
use App\Models\User;
use App\Services\Billing\PaidSubscription;
use App\Services\Reading\ReadingProbeSession;
use App\Services\Speech\SpeechRefused;
use App\Services\Speech\SpeechTokenService;
use App\Support\ApiResponse;
use App\Support\OpenLessons;
use Illuminate\Http\JsonResponse;

class SpeechTokenController extends Controller
{
    public function __construct(
        private readonly SpeechTokenService $tokens,
        private readonly ReadingProbeSession $runs,
    ) {}

    public function store(string $locale, MintSpeechTokenRequest $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User || ! PaidSubscription::held($user)) {
            return ApiResponse::error('subscription_required', 'billing.subscription_required', 402);
        }

        $validated = $request->validated();
        $passage = ReadingPassage::query()->where('public_id', $validated['passage'])->first();

        if ($passage === null || (! $passage->isReadableBy($user) && ! OpenLessons::continues($request, $passage))) {
            return ApiResponse::error('passage_not_found', 'auth.messages.request_rejected', 404);
        }

        if (! in_array(strtolower((string) $passage->language), (array) config('speech.languages'), true)
            || strtolower((string) $passage->language) !== $validated['language']) {
            return ApiResponse::error('speech_language_unsupported', 'auth.messages.request_rejected', 422);
        }

        $duration = $this->runs->declaredDuration($passage, (string) $validated['play_token'], $request->session(), $user);

        if ($duration === null) {
            return ApiResponse::error('invalid_play_token', 'auth.messages.request_rejected', 403);
        }

        try {
            $minted = $this->tokens->mint($user, (string) $validated['play_token'], $duration);
        } catch (SpeechRefused $refused) {
            return ApiResponse::error(
                $refused->reason,
                'auth.messages.request_rejected',
                $refused->status,
                headers: $refused->retryAfter > 0 ? ['Retry-After' => (string) $refused->retryAfter] : [],
            );
        }

        return ApiResponse::success('speech_token_minted', 'speed_reading.messages.started', [
            'token' => $minted['token'],
            'expires_at' => $minted['expires_at'],
        ]);
    }

    public function destroy(string $locale, ReleaseSpeechRunRequest $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return ApiResponse::error('subscription_required', 'billing.subscription_required', 402);
        }

        $this->tokens->release($user, (string) $request->validated()['play_token']);

        return ApiResponse::success('speech_run_released', 'speed_reading.messages.started', []);
    }
}
