@props(['plan' => null, 'autoOpen' => false])

{{-- One dialog per page, rendered outside the app shell: the offer's own dialog marks the shell
     inert, and a payment dialog opened underneath that seal would not be interactive at all. The
     @once makes a page that carries both the offer and its own pay action render one of these. --}}
@once
@push('modals')
{{-- The one pay dialog. Every surface that carries a pay action includes this component and
     dispatches `checkout:open`; the body is fetched from checkout.panel on the first open, so a
     page never carries another buyer's quote, CSRF token or unfinished payment. --}}
<div
    x-data="checkoutDialog({
        url: @js(route('checkout.panel', ['locale' => app()->getLocale()])),
        plan: @js($plan),
        autoOpen: @js((bool) $autoOpen),
    })"
    x-on:checkout:open.window="load($event.detail?.plan)"
>
    <x-ui.modal
        title-id="checkout-modal-title"
        initial-focus="[data-checkout-focus]"
        class="checkout-modal-dialog"
        x-on:checkout:open.window="open = true"
    >
        <div id="checkout-dialog-body" class="checkout-modal-shell">
            <p x-show="loading" class="checkout-modal-shell__status">{{ __('billing.messages.payment_processing') }}</p>
            <p x-show="failed" x-cloak class="checkout-modal-shell__status">{{ __('billing.errors.payment_unavailable') }}</p>
        </div>
    </x-ui.modal>
</div>
@endpush
@endonce

@include('pages.billing.partials.checkout-panel-script')

@push('scripts')
    @once
        <script nonce="{{ $cspNonce }}">
            document.addEventListener('alpine:init', () => {
                Alpine.data('checkoutDialog', (config) => ({
                    loading: false,
                    failed: false,
                    loaded: false,
                    loadedPlan: null,
                    init() {
                        if (!config.autoOpen) return;

                        // A surface may ask for the dialog on arrival — the provider's return, the
                        // retired checkout path, a sign-in that carried a plan. The event is the
                        // same one a pay button dispatches, so both readers take one path.
                        this.$nextTick(() => window.dispatchEvent(new CustomEvent('checkout:open', {
                            detail: { plan: config.plan },
                        })));
                    },
                    async load(plan) {
                        const wanted = String(plan || config.plan || '');

                        // A buyer who holds an offer sees a panel narrowed to that offer's plan,
                        // so another plan is fetched rather than refused: the server decides
                        // whether the offer follows the choice or stands down.
                        if (this.loading) return;
                        if (this.loaded && wanted === this.loadedPlan) return;

                        this.loading = true;
                        this.failed = false;

                        try {
                            const code = wanted;
                            const url = config.url + (code === '' ? '' : '?plan=' + encodeURIComponent(code));
                            const response = await fetch(url, {
                                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                                credentials: 'same-origin',
                            });

                            if (!response.ok) throw new Error(String(response.status));

                            const markup = await response.text();
                            const host = document.getElementById('checkout-dialog-body');
                            host.innerHTML = markup;
                            // Alpine's observer would reach this subtree on its own, but only
                            // while it is running: walking it here makes the panel live on this
                            // line rather than on a microtask nobody owns. Initializing an
                            // already-initialized tree is a no-op, which the dialog's spec pins.
                            window.Alpine.initTree(host);
                            this.loaded = true;
                            this.loadedPlan = wanted;
                        } catch (error) {
                            this.failed = true;
                        } finally {
                            this.loading = false;
                        }
                    },
                }));
            });
        </script>
    @endonce
@endpush
