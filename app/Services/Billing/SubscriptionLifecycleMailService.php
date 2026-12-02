<?php

namespace App\Services\Billing;

use App\Mail\Billing\AdminSubscriptionGrantedMail;
use App\Mail\Billing\AdminSubscriptionRevokedMail;
use App\Mail\Billing\SubscriptionReminderMail;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SubscriptionLifecycleMailService
{
    public function queueGranted(User $target, Subscription $subscription, ?User $actor = null, ?Payment $payment = null): bool
    {
        if ($this->missingEmail($target)) {
            return false;
        }

        try {
            Mail::to((string) $target->email, (string) ($target->name ?: $target->username))
                ->locale($target->preferredLocale())
                ->queue(new AdminSubscriptionGrantedMail($target, $subscription, $actor, $payment));
        } catch (Throwable $e) {
            Log::warning('subscription granted mail queue failed', [
                'user_id' => $target->getKey(),
                'subscription_id' => $subscription->getKey(),
                'payment_id' => $payment?->getKey(),
                'exception' => $e::class,
            ]);

            return false;
        }

        return true;
    }

    public function queueRevoked(User $target, Subscription $subscription, ?User $actor = null): bool
    {
        if ($this->missingEmail($target)) {
            return false;
        }

        try {
            Mail::to((string) $target->email, (string) ($target->name ?: $target->username))
                ->locale($target->preferredLocale())
                ->queue(new AdminSubscriptionRevokedMail($target, $subscription, $actor));
        } catch (Throwable $e) {
            Log::warning('subscription revoked mail queue failed', [
                'user_id' => $target->getKey(),
                'subscription_id' => $subscription->getKey(),
                'exception' => $e::class,
            ]);

            return false;
        }

        return true;
    }

    public function queueReminder(Subscription $subscription, int $days): bool
    {
        $user = $subscription->user;

        if (! $user instanceof User || $this->missingEmail($user)) {
            return false;
        }

        try {
            Mail::to((string) $user->email, (string) ($user->name ?: $user->username))
                ->locale($user->preferredLocale())
                ->queue(new SubscriptionReminderMail($subscription, $days));
        } catch (Throwable $e) {
            Log::warning('subscription reminder mail queue failed', [
                'user_id' => $user->getKey(),
                'subscription_id' => $subscription->getKey(),
                'days' => $days,
                'exception' => $e::class,
            ]);

            return false;
        }

        return true;
    }

    private function missingEmail(User $user): bool
    {
        return trim((string) $user->email) === '';
    }
}
