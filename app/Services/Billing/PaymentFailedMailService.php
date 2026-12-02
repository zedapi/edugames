<?php

namespace App\Services\Billing;

use App\Mail\Billing\PaymentFailedMail;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class PaymentFailedMailService
{
    public function queue(Payment $payment): bool
    {
        $payment->loadMissing(['user', 'provider']);
        $user = $payment->user;

        // `payments.user_id` is NOT NULL and the owner delete path is RESTRICT, so an absent payer
        // is a broken row rather than a state: nothing is sent and nothing is claimed.
        if (! $user instanceof User || trim((string) $user->email) === '') {
            return false;
        }

        $guardKey = $this->guardKey($payment);

        try {
            $claimed = Cache::add($guardKey, true, now()->addDay());
        } catch (Throwable $e) {
            Log::warning('payment failed mail dedupe unavailable', [
                'payment_id' => $payment->getKey(),
                'user_id' => $user->getKey(),
                'exception' => $e::class,
            ]);

            return false;
        }

        if (! $claimed) {
            return false;
        }

        try {
            Mail::to((string) $user->email, (string) ($user->name ?: $user->username))
                ->locale($user->preferredLocale())
                ->queue(new PaymentFailedMail($user, $payment));
        } catch (Throwable $e) {
            try {
                Cache::forget($guardKey);
            } catch (Throwable $cacheException) {
                Log::warning('payment failed mail dedupe release failed', [
                    'payment_id' => $payment->getKey(),
                    'user_id' => $user->getKey(),
                    'exception' => $cacheException::class,
                ]);
            }

            Log::warning('payment failed mail queue failed', [
                'payment_id' => $payment->getKey(),
                'user_id' => $user->getKey(),
                'exception' => $e::class,
            ]);

            return false;
        }

        return true;
    }

    private function guardKey(Payment $payment): string
    {
        return 'payment-failed-mail:'.$payment->getKey();
    }
}
