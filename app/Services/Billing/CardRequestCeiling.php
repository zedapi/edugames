<?php

namespace App\Services\Billing;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

class CardRequestCeiling
{
    private const WINDOW_SECONDS = 86400;

    public function claim(string $cardDigits, int $userId): void
    {
        $subjects = [
            'card' => [$cardDigits, (int) config('edugames.payments.click.recurring_card_daily_limit', 5)],
            'address' => [(string) (request()->ip() ?: 'unknown'), (int) config('edugames.payments.click.recurring_address_daily_limit', 200)],
        ];

        foreach ($subjects as $scope => [$value, $limit]) {
            $key = 'billing:card-request:'.$scope.':'.hash_hmac('sha256', $value, (string) config('app.key'));

            if (RateLimiter::hit($key, self::WINDOW_SECONDS) > $limit) {
                Log::warning('billing.card_token.daily_ceiling', [
                    'user_id' => $userId,
                    'scope' => $scope,
                ]);

                throw ValidationException::withMessages(['card_number' => __('billing.errors.card_request_limit_reached')]);
            }
        }
    }
}
