@php
    // An allowlist and not a blocklist: a route added later must not inherit this modal, and
    // three games bind keydown on document or window, so an overlay reaching one of them
    // would let the game play on underneath.
    $premiumOfferRoutes = ['dashboard', 'profile', 'games.index', 'materials.index', 'library.index'];
    // The dashboard country prompt renders on the same page and lives inside the shell this
    // modal marks inert, so only one of them can be alive. This one is ranked above it and the
    // prompt goes live the moment this closes and the seal lifts. The exception is a prompt the
    // dashboard declares required: that one may not be deferred, so the offer stands down and is
    // granted on a later visit. Closing the prompt is client-side only, so a gate on its mere
    // presence would hide the offer for good from everyone who never saves a country.
    $premiumOfferBlockedByDialog = (bool) data_get($dashboardCountryPrompt ?? null, 'required', false);
    $premiumOfferAllowed = auth()->check()
        && ! $premiumOfferBlockedByDialog
        && in_array((string) request()->route()?->getName(), $premiumOfferRoutes, true);

    // The offer is an addition to every page it appears on, never the page itself: one failure
    // inside the programme must not take the dashboard, the profile, the games hub, the
    // materials index and the library down with it.
    try {
        $offerService = app(\App\Services\Billing\PremiumOfferService::class);
        $premiumOffer = $premiumOfferAllowed ? $offerService->offerFor(auth()->user()) : null;
        $premiumAmounts = $premiumOffer === null ? null : $offerService->displayAmounts(auth()->user(), $premiumOffer);

        if ($premiumOffer && $premiumAmounts) {
            $offerService->markShown($premiumOffer);
        }
    } catch (\Throwable $premiumOfferFailure) {
        // Never getMessage(): a QueryException interpolates its bindings, one of which is the code.
        \Illuminate\Support\Facades\Log::error(
            'offer.render_failed',
            \App\Support\SafeExternalFailure::context($premiumOfferFailure),
        );

        $premiumOffer = null;
        $premiumAmounts = null;
    }
@endphp

@if ($premiumOffer && $premiumAmounts)
    @php
        $stage = __('premium_offer.stages.'.$premiumOffer->discountPercent());
        $premiumInterval = data_get(__('premium_offer.interval'), (int) $premiumOffer->plan->duration_months);
        $percent = $premiumOffer->discountPercent();
        $currency = $premiumAmounts['currency'];
        $titleId = 'premium-offer-title';
        $bodyId = 'premium-offer-body';
        // Rendered beside the offer and only for its holder, so the panel's quote and per-plan
        // arithmetic is paid for by the few who were offered something, not by every page view.
        $premiumOfferPanel = app(\App\Support\Billing\CheckoutPanelData::class)
            ->forUser(auth()->user(), offer: $premiumOffer);
    @endphp

    <div
        class="po-modal fixed inset-0 z-[100150] flex items-start justify-center overflow-y-auto p-4 print:hidden sm:p-6"
        data-animate="on"
        x-data="premiumOfferModal({
            dismissUrl: @js(route('premium-offer.dismiss', ['locale' => app()->getLocale()])),
            csrfToken: @js(csrf_token()),
            offerId: @js($premiumOffer->public_id),
        })"
        x-show="open"
        x-cloak
        style="display: none;"
    >
        <div class="fixed inset-0 bg-gray-950/55 backdrop-blur-sm" aria-hidden="true"></div>

        <div
            x-ref="dialog"
            role="dialog"
            aria-modal="true"
            aria-labelledby="{{ $titleId }}"
            aria-describedby="{{ $bodyId }}"
            tabindex="-1"
            class="po-modal__panel relative my-auto grid w-full max-w-[49rem] gap-0 overflow-hidden rounded-3xl shadow-theme-xl outline-none sm:grid-cols-[45%_55%]"
        >
            <button
                type="button"
                x-on:click="dismiss()"
                aria-label="{{ __('premium_offer.close') }}"
                class="absolute end-3 top-3 z-10 flex h-11 w-11 items-center justify-center rounded-xl text-[color:var(--po-muted)] transition hover:bg-black/5 focus:outline-none focus-visible:ring-2 focus-visible:ring-[color:var(--po-violet)] dark:hover:bg-white/10"
            >
                <x-menu.icon name="x" class="h-5 w-5" aria-hidden="true" />
            </button>

            <div class="po-modal__art flex items-center justify-center px-6 pb-2 pt-6 sm:px-5 sm:py-6">
                <img
                    class="po-modal__art-motion h-36 w-auto sm:h-auto sm:w-full sm:max-w-none"
                    src="{{ \App\Support\MediaAsset::url('premium-offer/gift.webp') }}"
                    width="478" height="357" alt="" aria-hidden="true" decoding="async"
                >
                <img
                    class="po-modal__art-still h-36 w-auto sm:h-auto sm:w-full sm:max-w-none"
                    src="{{ \App\Support\MediaAsset::url('premium-offer/gift-still.webp') }}"
                    width="984" height="738" alt="" aria-hidden="true" decoding="async"
                >
            </div>

            <div class="po-modal__copy flex flex-col gap-4 px-6 pb-8 pt-2 sm:px-8 sm:py-10">
                <p class="po-modal__badge inline-flex items-center gap-2 self-start rounded-full px-3 py-1.5 text-xs font-semibold uppercase tracking-wide">
                    <x-menu.icon name="gift" class="h-4 w-4 shrink-0" aria-hidden="true" />
                    {{ $stage['eyebrow'] }}
                </p>

                <h2 id="{{ $titleId }}" class="text-2xl font-semibold leading-tight sm:text-3xl">{{ $stage['headline'] }}</h2>

                <p id="{{ $bodyId }}" class="text-sm leading-6 text-[color:var(--po-muted)]">{{ $stage['body'] }}</p>

                <div class="po-modal__plate flex flex-col gap-1 rounded-2xl px-4 py-3">
                    <p class="text-sm font-semibold">{{ __('premium_offer.plan_line') }}</p>

                    <p class="flex flex-wrap items-center gap-2">
                        <span class="sr-only">{{ __('premium_offer.price_was') }}</span>
                        <s class="po-modal__strike text-sm">{{ \App\Support\Money::formatLocalized($premiumAmounts['before_minor'], $currency) }}</s>
                        <span class="po-modal__chip rounded-full px-2 py-0.5 text-xs font-semibold">{{ __('premium_offer.discount_chip', ['percent' => $percent]) }}</span>
                    </p>

                    <p class="text-3xl font-bold">
                        <span class="sr-only">{{ __('premium_offer.price_now') }}</span>
                        {{ \App\Support\Money::formatLocalized($premiumAmounts['after_minor'], $currency) }}
                        @if ($premiumInterval !== null)
                            <span class="text-base font-semibold text-[color:var(--po-muted)]">{{ $premiumInterval }}</span>
                        @endif
                    </p>

                    <p class="text-sm text-[color:var(--po-muted)]">
                        {{ __('premium_offer.per_month', ['amount' => \App\Support\Money::fromMinor($premiumAmounts['per_month_minor'], $currency)]) }}
                    </p>
                </div>

                <ul class="flex flex-col gap-2 border-t border-[color:var(--po-line)] pt-4 text-sm">
                    @foreach (__('premium_offer.features') as $feature)
                        <li class="flex items-start gap-2.5">
                            <span class="po-modal__tick mt-0.5 flex h-5 w-5 shrink-0 items-center justify-center rounded-md">
                                <x-menu.icon name="check" class="h-3.5 w-3.5" aria-hidden="true" />
                            </span>
                            <span>{{ $feature }}</span>
                        </li>
                    @endforeach
                </ul>

                <p x-show="failed" x-cloak role="alert" class="text-sm text-error-600 dark:text-error-400">
                    {{ __('premium_offer.error') }}
                </p>

                <form
                    method="POST"
                    action="{{ route('checkout.select', ['locale' => app()->getLocale()]) }}"
                    class="mt-1"
                    x-on:submit.prevent="openCheckout($event.target)"
                >
                    @csrf
                    <input type="hidden" name="plan_code" value="{{ $premiumOffer->plan->code }}">
                    <input type="hidden" name="offer" value="{{ $premiumOffer->public_id }}">
                    <button
                        type="submit"
                        data-po-initial
                        class="po-modal__cta flex w-full items-center justify-center gap-2 rounded-xl px-5 py-3 text-base font-semibold transition focus:outline-none focus-visible:ring-2 focus-visible:ring-[color:var(--po-violet)]"
                    >
                        <x-menu.icon name="gift" class="h-5 w-5 shrink-0" aria-hidden="true" />
                        <span>{{ $stage['cta'] }}</span>
                        <x-menu.icon name="arrow-right" class="h-5 w-5 shrink-0" aria-hidden="true" />
                    </button>
                </form>

            </div>
        </div>
    </div>

    <x-ui.modal
        title-id="premium-offer-checkout-title"
        initial-focus="[data-checkout-focus]"
        class="checkout-modal-dialog"
        x-on:checkout:open.window="open = true"
    >
        <div class="checkout-modal-body">
            <h2 id="premium-offer-checkout-title" class="sr-only">{{ __('billing.checkout_heading') }}</h2>
            @include('pages.billing.partials.checkout-panel', array_merge($premiumOfferPanel, ['context' => 'modal']))
        </div>
    </x-ui.modal>
@endif
