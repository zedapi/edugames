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
        signInUrl: @js(route('checkout.index', ['locale' => app()->getLocale()])),
        plan: @js($plan),
        autoOpen: @js((bool) $autoOpen),
        accountMarker: @js(auth()->check() ? \App\Support\Billing\CheckoutAccountMarker::for(auth()->user()) : null),
    })"
    x-on:checkout:open.window="load($event.detail?.plan)"
    x-on:checkout:reload.window="reload($event.detail?.plan, $event.detail?.page)"
    x-on:checkout:free.window="loadWaiting()"
>
    <x-ui.modal
        title-id="checkout-modal-title"
        initial-focus="[data-checkout-focus]"
        :close-watcher="true"
        class="checkout-modal-dialog"
        x-on:checkout:open.window="open = true"
    >
        <div class="checkout-modal-shell">
            <p x-show="loading" class="checkout-modal-shell__status">{{ __('billing.panel_loading') }}</p>
            <div x-show="failed" x-cloak role="alert" class="checkout-modal-shell__status mt-6">
                <p x-show="!signedOut && !accountChanged">{{ __('billing.errors.payment_unavailable') }}</p>
                <button type="button" x-show="!signedOut && !accountChanged" x-on:click="load(requestedPlan)" class="checkout-ghost-button mt-4">
                    <x-menu.icon name="refresh" class="h-4 w-4 shrink-0" aria-hidden="true" />
                    {{ __('billing.campaign.retry') }}
                </button>
                <p x-show="signedOut" x-cloak>{{ __('billing.errors.signed_out') }}</p>
                <a x-show="signedOut" x-cloak :href="signInHref" class="checkout-ghost-button mt-4">
                    <x-menu.icon name="login" class="h-4 w-4 shrink-0" aria-hidden="true" />
                    {{ __('auth.sign_in') }}
                </a>
                <p x-show="accountChanged" x-cloak>{{ __('billing.errors.account_changed') }}</p>
                <a x-show="accountChanged" x-cloak :href="signInHref" class="checkout-ghost-button mt-4">
                    <x-menu.icon name="refresh" class="h-4 w-4 shrink-0" aria-hidden="true" />
                    {{ __('billing.reload_window') }}
                </a>
            </div>
            <div id="checkout-dialog-body" x-show="!loading && !failed"></div>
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
                    requestedPlan: String(config.plan || ''),
                    requestId: 0,
                    controller: null,
                    signedOut: false,
                    accountChanged: false,
                    waitingPlan: null,
                    init() {
                        if (!config.autoOpen) return;

                        // A surface may ask for the dialog on arrival — the provider's return, the
                        // retired checkout path, a sign-in that carried a plan. The event is the
                        // same one a pay button dispatches, so both readers take one path.
                        this.$nextTick(() => window.dispatchEvent(new CustomEvent('checkout:open', {
                            detail: { plan: config.plan },
                        })));
                    },
                    get signInHref() {
                        return config.signInUrl + (this.requestedPlan === '' ? '' : '?plan=' + encodeURIComponent(this.requestedPlan));
                    },
                    reload(plan, page = false) {
                        if (page && config.accountMarker) {
                            this.requestedPlan = String(plan || '');
                            window.location.assign(this.signInHref);
                            return;
                        }

                        this.loaded = false;

                        return this.load(plan);
                    },
                    get panel() {
                        const panel = this.loaded && document.querySelector('#checkout-dialog-body .checkout-panel');

                        return panel ? window.Alpine.$data(panel) : null;
                    },
                    get paymentRunning() {
                        const panel = this.panel;

                        return Boolean(panel?.leaving || panel?.submitting || panel?.cardLoading || panel?.resuming);
                    },
                    loadWaiting() {
                        const plan = this.waitingPlan;
                        if (plan === null || this.paymentRunning) return;

                        this.waitingPlan = null;
                        if (this.panel?.notice !== 'charge_unknown') this.reload(plan);
                    },
                    async load(plan) {
                        const wanted = String(plan || config.plan || '');

                        if (this.paymentRunning) {
                            this.waitingPlan = wanted === '' || wanted === this.panel.selectedPlan ? null : wanted;
                            return;
                        }

                        this.waitingPlan = null;
                        const requestId = ++this.requestId;

                        this.controller?.abort();
                        this.controller = null;
                        this.requestedPlan = wanted;
                        this.failed = false;
                        this.signedOut = false;
                        this.accountChanged = false;

                        // A buyer who holds an offer sees a panel narrowed to that offer's plan,
                        // so another plan is fetched rather than refused: the server decides
                        // whether the offer follows the choice or stands down.
                        if (this.loaded && wanted === this.loadedPlan) {
                            this.loading = false;
                            return;
                        }

                        const controller = new AbortController();
                        const timeoutId = window.setTimeout(() => controller.abort(), 15000);
                        this.controller = controller;
                        this.loading = true;

                        try {
                            const query = new URLSearchParams({
                                ...(wanted === '' ? {} : { plan: wanted }),
                                ...(config.accountMarker ? { account_marker: config.accountMarker } : {}),
                            }).toString();
                            const response = await fetch(config.url + (query === '' ? '' : '?' + query), {
                                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                                credentials: 'same-origin',
                                signal: controller.signal,
                            });

                            if (requestId !== this.requestId) return;

                            this.signedOut = response.status === 401;
                            this.accountChanged = response.status === 409;
                            if (this.accountChanged) {
                                this.loaded = false;
                                document.getElementById('checkout-dialog-body').replaceChildren();
                            }
                            if (!response.ok) throw new Error(String(response.status));

                            const markup = await response.text();
                            if (requestId !== this.requestId) return;

                            const host = document.getElementById('checkout-dialog-body');
                            host.innerHTML = markup;
                            // Alpine's observer would reach this subtree on its own, but only
                            // while it is running: walking it here makes the panel live on this
                            // line rather than on a microtask nobody owns. Initializing an
                            // already-initialized tree is a no-op, which the dialog's spec pins.
                            window.Alpine.initTree(host);
                            this.loaded = true;
                            this.loadedPlan = wanted;
                            this.panel?.focusMethod?.();
                        } catch (error) {
                            if (requestId === this.requestId) this.failed = true;
                        } finally {
                            window.clearTimeout(timeoutId);
                            if (requestId === this.requestId) this.loading = false;
                        }
                    },
                }));
            });
        </script>
    @endonce
@endpush
