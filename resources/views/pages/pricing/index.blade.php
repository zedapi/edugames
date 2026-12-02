@extends('layouts.app')

@section('content')
    <div class="dashboard-page">
        @include('pages.pricing.partials.pricing-card', [
            'facts' => $facts,
            'activePlanCode' => $activePlanCode,
            'checkoutModal' => ($checkoutPanel ?? null) !== null,
        ])
    </div>

    @if (($checkoutPanel ?? null) !== null)
        <x-ui.modal
            title-id="checkout-modal-title"
            initial-focus="[data-checkout-focus]"
            class="checkout-modal-dialog"
            x-on:checkout:open.window="open = true"
        >
            <div class="checkout-modal-body">
                <header class="dashboard-page-heading checkout-modal-heading">
                    <span class="dashboard-page-icon">
                        <x-menu.icon name="lock" class="h-6 w-6" aria-hidden="true" />
                    </span>
                    <div class="dashboard-page-copy">
                        <h2 id="checkout-modal-title" class="dashboard-page-title">{{ __('billing.checkout_heading') }}</h2>
                        <p class="dashboard-page-subtitle">{{ __('billing.checkout_tagline') }}</p>
                    </div>
                </header>

                @include('pages.billing.partials.checkout-panel', array_merge($checkoutPanel, ['context' => 'modal']))
            </div>
        </x-ui.modal>
    @endif
@endsection
