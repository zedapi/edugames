{{-- The dialog's whole body, rendered by checkout.panel and fetched on the first open. Both the
     pricing page and every surface that carries a pay action show this one body. --}}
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

    @include('pages.billing.partials.checkout-panel', ['opensOnLoad' => true])
</div>
