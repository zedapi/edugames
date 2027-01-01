@extends('layouts.app')

@php
    $states = [
        'paid' => ['icon' => 'check', 'tone' => 'success'],
        'withheld' => ['icon' => 'warning', 'tone' => 'error'],
        'licence_deferred' => ['icon' => 'warning', 'tone' => 'error'],
        'pending' => ['icon' => 'clock', 'tone' => 'brand'],
        'renewing' => ['icon' => 'refresh', 'tone' => 'brand'],
        'failed' => ['icon' => 'warning', 'tone' => 'error'],
        'cancelled' => ['icon' => 'x', 'tone' => 'error'],
        'expired' => ['icon' => 'clock', 'tone' => 'gray'],
        'overtaken' => ['icon' => 'clock', 'tone' => 'gray'],
        'not_found' => ['icon' => 'info', 'tone' => 'gray'],
    ];
    $config = $states[$state] ?? $states['not_found'];

    $toneClasses = [
        'success' => 'bg-success-50 text-success-600 shadow-none dark:bg-success-500/15 dark:text-success-400',
        'brand' => 'bg-brand-50 text-brand-600 shadow-none dark:bg-brand-500/15 dark:text-brand-300',
        'error' => 'bg-error-50 text-error-600 shadow-none dark:bg-error-500/15 dark:text-error-400',
        'gray' => 'bg-gray-100 text-gray-500 shadow-none dark:bg-white/10 dark:text-gray-300',
    ];
    $iconTone = $toneClasses[$config['tone']] ?? $toneClasses['gray'];

    $planName = $intent?->plan?->name;
    $providerTitle = $intent?->provider?->code
        ? __('billing.providers.'.$intent->provider->code.'.title')
        : null;
    // Money::fromMinor(0) is the string "0", which is falsy: a fully discounted purchase
    // used to hide its own total row rather than showing it as zero.
    $amountCurrency = (string) ($intent?->currency ?: 'UZS');
    $amount = $intent ? \App\Support\Money::nonBreaking(\App\Support\Money::formatLocalized((int) $intent->amount_minor, $amountCurrency)) : null;
    $hasAmount = $amount !== null && $amount !== '';
    $showSummary = $intent && in_array($state, ['paid', 'withheld', 'licence_deferred', 'pending', 'renewing', 'overtaken'], true);
    $stateMessage = $state === 'renewing'
        ? __('billing.errors.provider_subscription_active', ['link' => __('billing.history_title')])
        : __('billing.result.'.$state.'.message');

    $school = $school ?? null;
    $purchase = $school['purchase'] ?? null;

    if ($school !== null) {
        $stateMessage = match ($state) {
            'paid' => $purchase->message(),
            'pending' => __('billing.result.school.pending'),
            'expired' => __('billing.result.school.expired'),
            default => $stateMessage,
        };
    }

    $subscription = $subscription ?? null;
    $payment = $payment ?? null;
    $validUntil = $school === null ? $subscription?->current_period_ends_at : $purchase->endsAt;
    $paymentReference = $intent?->payment?->displayReference();
    $planFeatures = $state === 'paid' && $school === null ? ($intent?->plan?->catalogFeatures() ?? collect()) : collect();
    $featureIcons = [
        'worksheet' => 'article',
        'math_crossword' => 'calculator',
        'crossword' => 'dashboard',
        'topic' => 'edit',
        'game_set' => 'layout-grid',
        'game_free' => 'game',
        'support' => 'shield-check',
    ];
    $ctas = match ($state) {
        'paid' => [
            ['label' => __('home.hero.dashboard_cta'), 'href' => \App\Support\Localization::path('/dashboard'), 'primary' => true, 'icon' => 'sparkles'],
            ['label' => __('billing.result.cta_history'), 'href' => \App\Support\Localization::path('/payments'), 'primary' => false, 'icon' => 'clipboard-list'],
        ],
        'withheld', 'licence_deferred' => [
            ['label' => __('billing.result.cta_support'), 'href' => \App\Support\Localization::path('/support'), 'primary' => true, 'icon' => 'support'],
            ['label' => __('billing.result.cta_history'), 'href' => \App\Support\Localization::path('/payments'), 'primary' => false, 'icon' => 'clipboard-list'],
        ],
        'overtaken' => [
            ['label' => __('billing.result.cta_history'), 'href' => \App\Support\Localization::path('/payments'), 'primary' => true, 'icon' => 'clipboard-list'],
            ['label' => __('billing.result.cta_support'), 'href' => \App\Support\Localization::path('/support'), 'primary' => false, 'icon' => 'support'],
        ],
        'renewing' => [
            ['label' => __('billing.history_title'), 'href' => \App\Support\Localization::path('/payments').'#auto', 'primary' => true, 'icon' => 'clipboard-list'],
            ['label' => __('billing.result.cta_support'), 'href' => \App\Support\Localization::path('/support'), 'primary' => false, 'icon' => 'support'],
        ],
        'pending' => [
            ($restartable ?? false) && $errors->has('intent')
                ? ['label' => __('billing.result.cta_restart'), 'href' => \App\Support\Localization::path('/pricing'), 'primary' => true, 'icon' => 'tag']
                : ['label' => __('billing.result.cta_refresh'), 'href' => url()->full(), 'primary' => true, 'icon' => 'refresh'],
            ['label' => __('billing.result.cta_history'), 'href' => \App\Support\Localization::path('/payments'), 'primary' => false, 'icon' => 'clipboard-list'],
        ],
        'failed', 'cancelled' => [
            ['label' => __('billing.result.cta_retry'), 'dialog' => true, 'primary' => true, 'icon' => 'refresh'],
            ['label' => __('billing.result.cta_support'), 'href' => \App\Support\Localization::path('/support'), 'primary' => false, 'icon' => 'support'],
        ],
        'expired' => [
            ['label' => __('billing.result.cta_restart'), 'href' => \App\Support\Localization::path('/pricing'), 'primary' => true, 'icon' => 'tag'],
            ['label' => __('billing.result.cta_support'), 'href' => \App\Support\Localization::path('/support'), 'primary' => false, 'icon' => 'support'],
        ],
        default => [
            ['label' => __('billing.result.cta_history'), 'href' => \App\Support\Localization::path('/payments'), 'primary' => true, 'icon' => 'clipboard-list'],
            ['label' => __('billing.result.cta_restart'), 'href' => \App\Support\Localization::path('/pricing'), 'primary' => false, 'icon' => 'tag'],
        ],
    };

    if ($school !== null) {
        $historyCta = ['label' => __('billing.result.cta_history'), 'href' => \App\Support\Localization::path('/payments'), 'icon' => 'clipboard-list'];
        $supportCta = ['label' => __('billing.result.cta_support'), 'href' => \App\Support\Localization::path('/support'), 'icon' => 'support'];
        $schoolCta = match (true) {
            $state !== 'paid' => ['label' => __('billing.result.cta_retry'), 'href' => $school['retryHref'], 'icon' => 'refresh'],
            $purchase->kind === \App\Support\Billing\SchoolPurchase::RECEIVED => ['label' => __('organization.checkout.open_billing'), 'href' => $school['billingHref'], 'icon' => 'credit-card'],
            default => ['label' => __('billing.result.school.cta_invite'), 'href' => $school['membersHref'], 'icon' => 'users'],
        };
        $schoolCtas = match ($state) {
            'paid' => $school['billingHref'] === null ? [$historyCta, $supportCta] : [$schoolCta, $historyCta],
            'failed', 'cancelled', 'expired' => $school['retryHref'] === null ? [$supportCta] : [$schoolCta, $supportCta],
            default => null,
        };
        $ctas = $schoolCtas === null
            ? $ctas
            : array_map(fn (array $cta, int $position): array => ['primary' => $position === 0] + $cta, $schoolCtas, array_keys($schoolCtas));
    }
@endphp

@section('content')
    <div class="dashboard-page">
        <section class="dashboard-surface">
            <div class="dashboard-surface-header">
                <div class="dashboard-page-header">
                    <div class="dashboard-page-heading">
                        <span class="dashboard-page-icon {{ $iconTone }}">
                            <x-menu.icon name="{{ $config['icon'] }}" class="h-6 w-6" aria-hidden="true" />
                        </span>
                        <div class="dashboard-page-copy">
                            <h1 class="dashboard-page-title">{{ __('billing.result.'.$state.'.title') }}</h1>
                        </div>
                    </div>
                    <p class="dashboard-page-subtitle">{{ $stateMessage }}</p>
                    @if (in_array($state, ['pending', 'expired', 'overtaken'], true))
                        @error('intent')
                            <p class="mt-2 flex items-start gap-1.5 text-sm text-error-600 dark:text-error-400" role="alert">
                                <x-menu.icon name="warning" class="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
                                <span class="min-w-0">{{ $message }}</span>
                            </p>
                        @enderror
                    @endif
                </div>

                <div class="dashboard-page-actions">
                    @if ($resumable ?? false)
                        <form method="POST" action="{{ route('checkout.resume', ['locale' => app()->getLocale()]) }}">
                            @csrf
                            <input type="hidden" name="intent" value="{{ $intent->public_id }}">
                            <button type="submit" class="inline-flex h-11 items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-semibold text-white shadow-theme-sm transition hover:bg-brand-600">
                                <x-menu.icon name="credit-card" class="h-4 w-4" aria-hidden="true" />
                                {{ __('billing.pending_payment_continue') }}
                            </button>
                        </form>
                    @endif
                    @foreach ($ctas as $cta)
                        @php($ctaClass = \Illuminate\Support\Arr::toCssClasses([
                            'inline-flex h-11 items-center justify-center gap-2 rounded-xl px-4 text-sm font-semibold transition',
                            'bg-brand-500 text-white shadow-theme-sm hover:bg-brand-600' => $cta['primary'],
                            'border border-gray-200 bg-white text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/[0.06]' => ! $cta['primary'],
                        ]))
                        @if ($cta['dialog'] ?? false)
                            <button type="button" x-data x-on:click="$dispatch('checkout:open'{{ $intent?->plan ? ', '.\Illuminate\Support\Js::from(['plan' => $intent->plan->code]) : '' }})" class="{{ $ctaClass }}">
                                <x-menu.icon name="{{ $cta['icon'] }}" class="h-4 w-4" aria-hidden="true" />
                                {{ $cta['label'] }}
                            </button>
                        @else
                            <a href="{{ $cta['href'] }}" class="{{ $ctaClass }}">
                                <x-menu.icon name="{{ $cta['icon'] }}" class="h-4 w-4" aria-hidden="true" />
                                {{ $cta['label'] }}
                            </a>
                        @endif
                    @endforeach
                </div>
            </div>

            @if ($showSummary)
                <div class="dashboard-surface-body">
                    <div class="grid gap-4 lg:grid-cols-[minmax(0,22rem)_minmax(0,1fr)] lg:items-start">
                        <dl class="w-full space-y-2.5 rounded-[10px] border border-gray-200 bg-white p-4 text-sm shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
                            @if ($planName)
                                <div class="flex items-center justify-between gap-3">
                                    <dt class="flex items-center gap-1.5 text-gray-500 dark:text-gray-400"><x-menu.icon name="tag" class="h-3.5 w-3.5" aria-hidden="true" />{{ __('billing.plan') }}</dt>
                                    <dd class="font-medium text-gray-900 dark:text-white">{{ $planName }}</dd>
                                </div>
                            @endif
                            @if ($purchase?->seats)
                                <div class="flex items-center justify-between gap-3">
                                    <dt class="flex items-center gap-1.5 text-gray-500 dark:text-gray-400"><x-menu.icon name="users" class="h-3.5 w-3.5" aria-hidden="true" />{{ __('billing.result.school.paid_seats') }}</dt>
                                    <dd class="font-medium text-gray-900 dark:text-white">{{ $purchase->seats }}</dd>
                                </div>
                            @endif
                            @if ($validUntil)
                                <div class="flex items-center justify-between gap-3">
                                    <dt class="flex items-center gap-1.5 text-gray-500 dark:text-gray-400"><x-menu.icon name="calendar" class="h-3.5 w-3.5" aria-hidden="true" />{{ __('billing.result.valid_until') }}</dt>
                                    <dd class="font-medium text-gray-900 dark:text-white">{{ $validUntil->format('d.m.Y') }}</dd>
                                </div>
                            @endif
                            @if ($providerTitle)
                                <div class="flex items-center justify-between gap-3">
                                    <dt class="flex items-center gap-1.5 text-gray-500 dark:text-gray-400"><x-menu.icon name="credit-card" class="h-3.5 w-3.5" aria-hidden="true" />{{ __('billing.provider') }}</dt>
                                    <dd class="font-medium text-gray-900 dark:text-white">{{ $providerTitle }}</dd>
                                </div>
                            @endif
                            @if ($paymentReference)
                                <div class="flex items-center justify-between gap-3">
                                    <dt class="flex items-center gap-1.5 text-gray-500 dark:text-gray-400"><x-menu.icon name="clipboard-list" class="h-3.5 w-3.5" aria-hidden="true" />{{ __('billing.result.payment_id') }}</dt>
                                    <dd class="min-w-0 break-words text-right font-mono text-xs font-medium text-gray-900 dark:text-white">{{ $paymentReference }}</dd>
                                </div>
                            @endif
                            @if ($hasAmount)
                                <div class="flex items-center justify-between gap-3 border-t border-dashed border-gray-200 pt-2.5 dark:border-gray-800">
                                    <dt class="flex items-center gap-1.5 text-gray-500 dark:text-gray-400"><x-menu.icon name="banknote" class="h-3.5 w-3.5" aria-hidden="true" />{{ __('billing.total') }}</dt>
                                    <dd class="font-bold text-gray-950 dark:text-white">{{ $amount }}</dd>
                                </div>
                            @endif

                            @if ($payment && in_array($state, ['paid', 'withheld', 'licence_deferred'], true))
                                <a href="{{ route('payments.receipts.download', ['locale' => app()->getLocale(), 'payment' => $payment->public_id]) }}"
                                    class="mt-1 inline-flex h-10 w-full items-center justify-center gap-2 rounded-[10px] border border-gray-200 bg-white px-3 text-sm font-semibold text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:bg-white/[0.03] dark:text-gray-200 dark:hover:bg-white/[0.06]">
                                    <x-menu.icon name="download" class="h-4 w-4" aria-hidden="true" />
                                    {{ __('billing.receipt.download') }}
                                </a>
                            @endif
                        </dl>

                        @if ($planFeatures->isNotEmpty())
                            <div class="rounded-[10px] border border-success-200 bg-success-50/60 p-4 dark:border-success-500/25 dark:bg-success-500/10">
                                <h2 class="flex items-center gap-2 text-sm font-semibold text-success-800 dark:text-success-200">
                                    <x-menu.icon name="sparkles" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                    {{ __('billing.result.unlocked_title') }}
                                </h2>
                                <ul class="mt-3 grid gap-2 sm:grid-cols-2">
                                    @foreach ($planFeatures as $feature)
                                        @php($featureDetail = \App\Support\PlanFeatureCopy::detail($feature, $intent->plan->code))
                                        <li class="flex items-start gap-2 text-sm leading-6 text-gray-700 dark:text-gray-200">
                                            <x-menu.icon :name="\App\Support\PlanFeatureCopy::isUnlimited($feature) ? 'infinity' : ($featureIcons[$feature->feature_key] ?? 'check')" class="mt-0.5 h-4 w-4 shrink-0 text-success-600 dark:text-success-400" aria-hidden="true" />
                                            <span class="min-w-0">{{ \App\Support\PlanFeatureCopy::label($feature, $intent->plan->code) }}</span>
                                        </li>
                                        @if ($featureDetail !== null)
                                            <li class="flex items-start gap-2 text-sm leading-6 text-gray-700 dark:text-gray-200">
                                                <x-menu.icon name="check" class="mt-0.5 h-4 w-4 shrink-0 text-success-600 dark:text-success-400" aria-hidden="true" />
                                                <span class="min-w-0">{{ $featureDetail }}</span>
                                            </li>
                                        @endif
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    </div>

                    <p class="mt-4 flex items-start gap-1.5 text-xs leading-5 text-gray-500 dark:text-gray-400">
                        <x-menu.icon name="shield-check" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                        {{ __('billing.result.secure_note') }}
                    </p>
                </div>
            @endif
        </section>
    </div>

    @if (collect($ctas)->contains(fn ($cta): bool => (bool) ($cta['dialog'] ?? false)))
        <x-billing.checkout-modal />
    @endif
@endsection
