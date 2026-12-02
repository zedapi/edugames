<?php

namespace App\Filament\Support;

use App\Enums\SubscriptionStatus;
use App\Models\PaymentProvider;
use App\Models\Subscription;
use App\Models\WebhookEvent;

class BillingPresentation
{
    public static function providerColor(?string $code): string
    {
        return match ($code) {
            'paynet' => 'success',
            'click', 'click_card' => 'info',
            'lemon_squeezy' => 'warning',
            default => 'gray',
        };
    }

    public static function providerLabel(?string $code, ?string $fallback = null): string
    {
        $key = 'billing.providers.'.($code ?: 'unknown').'.title';

        if (__($key) !== $key) {
            return __($key);
        }

        return filled($fallback) ? $fallback : __('billing.unknown_provider');
    }

    /**
     * @return array<int, string>
     */
    public static function providerOptions(): array
    {
        return PaymentProvider::query()
            ->get(['id', 'code', 'name'])
            ->mapWithKeys(fn (PaymentProvider $provider): array => [(int) $provider->getKey() => self::providerLabel($provider->code, $provider->name)])
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)
            ->all();
    }

    public static function subscriptionStatusColor(mixed $status): string
    {
        return match (SubscriptionStatus::normalize($status)) {
            SubscriptionStatus::Trialing => 'info',
            SubscriptionStatus::Active => 'success',
            SubscriptionStatus::PastDue => 'warning',
            SubscriptionStatus::Cancelled => 'warning',
            SubscriptionStatus::Refunded => 'danger',
            SubscriptionStatus::Expired => 'gray',
        };
    }

    public static function renewalColor(string $state): string
    {
        return match ($state) {
            Subscription::RENEWAL_PROVIDER_RENEWING, Subscription::RENEWAL_CARD_AUTO => 'success',
            Subscription::RENEWAL_PROVIDER_ENDING => 'warning',
            Subscription::RENEWAL_ORGANIZATION => 'info',
            default => 'gray',
        };
    }

    public static function renewalLabel(string $state): string
    {
        return __('admin.subscriptions.renewal_states.'.$state);
    }

    /**
     * `received` is the one that matters: the delivery arrived, the handler did not
     * finish it, and nothing else in the panel says so. `ignored` is an answered
     * delivery this rail deliberately does not act on, so it reads as neutral rather
     * than as an alert. `refused` was answered too and applied nothing it carried, so
     * it stays visible for a look without borrowing the colour of a failure.
     */
    public static function webhookStatusColor(?string $status): string
    {
        return match ($status) {
            WebhookEvent::STATUS_PROCESSED => 'success',
            WebhookEvent::STATUS_IGNORED => 'gray',
            WebhookEvent::STATUS_REFUSED => 'info',
            default => 'warning',
        };
    }
}
