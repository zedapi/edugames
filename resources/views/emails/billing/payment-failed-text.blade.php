@php
    $locale = $locale ?? ($user->locale ?? app()->getLocale());
    $supportUrl = $supportUrl ?? \App\Support\Localization::appAbsoluteUrl(\App\Support\Localization::path('/support', $locale));
    $retryUrl = $retryUrl ?? \App\Support\Localization::appAbsoluteUrl(\App\Support\Localization::path('/pricing', $locale));
@endphp

{!! __('billing.failure.email_subject', [], $locale) !!}

{!! __('billing.failure.email_intro', ['name' => $user->name ?? __('notifications.senders.user', [], $locale)], $locale) !!}

{!! __('billing.failure.payment_id', [], $locale) !!}: {!! $payment?->displayReference() ?? '-' !!}
{!! __('billing.failure.payment_method', [], $locale) !!}: {!! $payment->provider?->displayName($locale) ?? __('billing.unknown_provider', [], $locale) !!}

{!! __('billing.failure.retry_note', [], $locale) !!}

{!! __('billing.failure.retry_cta', [], $locale) !!}: {!! $retryUrl !!}
{!! __('billing.receipt.support', [], $locale) !!}: {!! $supportUrl !!}
