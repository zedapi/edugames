@extends('layouts.app')

@php
    use App\Support\Localization;
    use App\Support\Money;
@endphp

@section('content')
    <div class="dashboard-page space-y-6">
        <x-organization.console
            :organization="$organization"
            active="billing"
            icon="credit-card"
            :heading="__('organization.console.billing.title')"
            :description="__('organization.console.billing.description')"
            :can-manage="true"
        >
            @if ($licence)
                @if ($renewalAwaitsReview)
                    <div role="status" class="mb-5 flex items-start gap-3 rounded-2xl border border-warning-200 bg-warning-50 p-4 text-sm text-warning-700 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-200">
                        <x-menu.icon name="warning" class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                        <span class="min-w-0">{{ __('organization.console.renewal_awaiting_review') }}</span>
                    </div>
                @endif

                <x-organization.over-used :summary="$seatSummary" />

                @php
                    $period = $terms['running']->period;
                    $endsSoon = $licence->current_period_ends_at?->lessThanOrEqualTo(now()->addDays(30)) === true;
                    $seatsError = $errors->first('seats') ?: $errors->first('added_seats');
                    $seatsOffered = ! $seatsAwaitReview && $seatHeadroom > 0 && $providerOptions !== [];
                    $licenceEndsAt = $terms['running']->endsAt;
                    $nextStartsAt = $terms['next']?->period?->starts_at;
                    $nextIsBooked = $nextStartsAt !== null && $licenceEndsAt !== null && $nextStartsAt->lessThan($licenceEndsAt);
                    $seatSum = [
                        'url' => route('api.organizations.seats.quote', ['organization' => $organization->uuid], false),
                        'max' => $seatHeadroom,
                        'text' => __('organization.console.billing.add_seats_sum'),
                        'currency' => Money::currencyLabel($licence->plan?->currency),
                        'endsOn' => $licenceEndsAt?->format('d.m.Y'),
                        'nextStartsOn' => $nextIsBooked ? $nextStartsAt->format('d.m.Y') : null,
                        'seatsInNext' => $nextIsBooked ? max(0, $terms['next']->seats - $terms['running']->seats) : 0,
                    ];
                @endphp

                <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ([
                        ['label' => __('organization.console.billing.plan'), 'value' => $licence->plan?->name ?: '—', 'icon' => 'crown'],
                        ['label' => __('organization.console.billing.period'), 'value' => (($period?->starts_at ?? $licence->current_period_starts_at)?->format('d.m.Y') ?: '—').' – '.(($period?->ends_at ?? $licence->current_period_ends_at)?->format('d.m.Y') ?: '—'), 'icon' => 'calendar'],
                        ['label' => __('organization.console.billing.period_seats'), 'value' => $period === null ? (int) $licence->seats_paid : $terms['running']->seats, 'icon' => 'users'],
                        ['label' => __('organization.console.billing.unit_price'), 'value' => Money::format((int) ($period ?? $licence)->unit_price_minor, $licence->currency), 'icon' => 'banknote'],
                        ['label' => __('organization.console.billing.total_price'), 'value' => Money::format($period === null ? (int) $licence->total_price_minor : $terms['running']->totalPriceMinor, $licence->currency), 'icon' => 'credit-card'],
                    ] as $card)
                        <div class="rounded-2xl border border-gray-200 bg-gray-50/60 p-4 dark:border-gray-800 dark:bg-white/[0.03]">
                            <dt class="flex items-center gap-2 text-xs font-medium text-gray-500 dark:text-gray-400">
                                <x-menu.icon :name="$card['icon']" class="h-4 w-4 shrink-0" aria-hidden="true" />
                                {{ $card['label'] }}
                            </dt>
                            <dd class="mt-1 break-words text-sm font-bold text-gray-950 dark:text-white">{{ $card['value'] }}</dd>
                        </div>
                    @endforeach
                </dl>

                <x-organization.next-period :term="$terms['next']" class="mt-4" />

                <div class="mt-6 grid gap-4 lg:grid-cols-2">
                    <form method="POST" action="{{ Localization::path('/dashboard/organization/seats') }}" class="rounded-2xl border border-gray-200 p-4 dark:border-gray-800"
                        @if ($seatsOffered) x-data="addedSeatsSum(@js($seatSum))" x-on:visibilitychange.document="refresh()" @endif>
                        @csrf
                        <input type="hidden" name="organization" value="{{ $organization->uuid }}" />
                        <label for="added-seats" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('organization.console.billing.add_seats') }}<span class="text-error-500">*</span></label>
                        <input id="added-seats" name="added_seats" type="number" min="1" max="{{ $seatHeadroom }}" value="1"
                            @if ($seatsOffered) x-ref="seats" x-on:input="refresh(300)" @endif
                            @if ($seatHeadroom < 1 || $seatsAwaitReview) disabled @endif
                            @if ($seatsError !== '') aria-invalid="true" aria-describedby="added-seats-error" @endif
                            class="h-11 w-full rounded-xl border bg-white px-3 text-sm text-gray-900 focus:border-brand-500 focus:ring-2 focus:ring-brand-500/30 dark:bg-white/[0.03] dark:text-white {{ $seatsError !== '' ? 'border-error-300 dark:border-error-500/50' : 'border-gray-300 dark:border-gray-700' }}" />

                        @if ($seatsError !== '')
                            <p id="added-seats-error" aria-live="polite" class="mt-2 flex items-start gap-1.5 text-xs text-error-600 dark:text-error-400">
                                <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                <span>{{ $seatsError }}</span>
                            </p>
                        @endif

                        @if ($seatHeadroom < 1 && ! $seatsAwaitReview && $licence->isUsable())
                            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300" data-seats-at-limit>{{ __('organization.errors.seats_over_limit', ['max' => $maxSeats]) }}</p>
                        @endif

                        @if ($providerOptions === [])
                            <p class="mt-3 text-sm text-gray-600 dark:text-gray-300">{{ __('organization.checkout.no_provider') }}</p>
                        @else
                        <label for="seat-payment-method" class="mb-1.5 mt-3 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('organization.checkout.provider') }}<span class="text-error-500">*</span></label>
                        <select id="seat-payment-method" name="payment_method" required
                            @if ($seatHeadroom < 1 || $seatsAwaitReview) disabled @endif
                            @error('payment_method') aria-invalid="true" aria-describedby="seat-payment-method-error" @enderror
                            class="h-11 w-full rounded-xl border bg-white px-3 text-sm text-gray-900 focus:border-brand-500 focus:ring-2 focus:ring-brand-500/30 dark:bg-white/[0.03] dark:text-white @error('payment_method') border-error-300 dark:border-error-500/50 @else border-gray-300 dark:border-gray-700 @enderror">
                            @foreach ($providerOptions as $code => $provider)
                                <option value="{{ $code }}" @selected(old('payment_method', $defaultProvider) === $code)>{{ $provider['title'] }}</option>
                            @endforeach
                        </select>

                        @error('payment_method')
                            <p id="seat-payment-method-error" aria-live="polite" class="mt-2 flex items-start gap-1.5 text-xs text-error-600 dark:text-error-400">
                                <x-menu.icon name="warning" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                <span>{{ $message }}</span>
                            </p>
                        @enderror
                        @endif

                        @if ($seatsOffered)
                            <p x-cloak x-show="sum !== ''" aria-live="polite" class="mt-3 flex items-start gap-1.5 text-sm font-semibold text-gray-900 dark:text-white" data-added-seats-sum>
                                <x-menu.icon name="banknote" class="mt-0.5 h-4 w-4 shrink-0 text-brand-600 dark:text-brand-300" aria-hidden="true" />
                                <span class="min-w-0" x-text="sum"></span>
                            </p>
                            <button type="submit" class="mt-3 inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-brand-500 px-4 text-sm font-semibold text-white shadow-theme-sm transition hover:bg-brand-600">
                                <x-menu.icon name="plus" class="h-4 w-4" aria-hidden="true" />
                                {{ __('organization.console.billing.add_seats') }}
                            </button>
                        @endif

                        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('organization.console.billing.add_seats_hint') }}</p>
                    </form>

                    <form method="POST" action="{{ Localization::path('/dashboard/organization/seats') }}" class="rounded-2xl border border-gray-200 p-4 dark:border-gray-800">
                        @csrf
                        <input type="hidden" name="organization" value="{{ $organization->uuid }}" />
                        <label for="seats-next" class="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-200">{{ __('organization.console.billing.seats_next') }}<span class="text-error-500">*</span></label>
                        <div class="flex gap-2">
                            <input id="seats-next" name="seats_next" type="number" min="{{ $minNextSeats }}" max="{{ $maxSeats }}"
                                value="{{ $nextSeats }}"
                                class="h-11 w-full rounded-xl border border-gray-300 bg-white px-3 text-sm text-gray-900 focus:border-brand-500 focus:ring-2 focus:ring-brand-500/30 dark:border-gray-700 dark:bg-white/[0.03] dark:text-white" />
                            <button type="submit" class="inline-flex h-11 shrink-0 items-center gap-2 rounded-xl border border-gray-300 px-4 text-sm font-semibold text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-white/[0.06]">
                                <x-menu.icon name="check" class="h-4 w-4" aria-hidden="true" />
                                {{ __('organization.console.billing.save') }}
                            </button>
                        </div>
                        @if ($licence->seats_next !== null)
                            <p class="mt-2 flex items-start gap-1.5 text-xs font-semibold text-brand-600 dark:text-brand-300">
                                <x-menu.icon name="clock" class="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                <span>{{ __('organization.console.billing.seats_next_pending', [
                                    'seats' => (int) $licence->seats_next,
                                    'date' => $licence->current_period_ends_at?->format('d.m.Y') ?: '—',
                                ]) }}</span>
                            </p>
                        @endif

                        <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('organization.console.billing.seats_next_hint') }}</p>

                        @if ($canPayNextPeriod)
                            <a href="{{ Localization::path('/checkout/team') }}?organization={{ $organization->uuid }}" data-pay-next-period
                                class="mt-3 inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl px-4 text-sm font-semibold transition {{ $endsSoon ? 'bg-brand-500 text-white shadow-theme-sm hover:bg-brand-600' : 'border border-gray-300 text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-white/[0.06]' }}">
                                <x-menu.icon name="credit-card" class="h-4 w-4" aria-hidden="true" />
                                {{ __('organization.console.billing.pay_next_period') }}
                            </a>
                        @endif
                    </form>
                </div>
            @elseif ($renewalAwaitsReview)
                    <div role="status" class="mb-5 flex items-start gap-3 rounded-2xl border border-warning-200 bg-warning-50 p-4 text-sm text-warning-700 dark:border-warning-500/30 dark:bg-warning-500/10 dark:text-warning-200">
                        <x-menu.icon name="warning" class="mt-0.5 h-5 w-5 shrink-0" aria-hidden="true" />
                        <span class="min-w-0">{{ __('organization.console.renewal_awaiting_review') }}</span>
                    </div>
            @endif

            @if ($showInvoices)
            <h2 class="mt-8 text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ __('organization.console.billing.invoices') }}</h2>

            @if ($invoices->isEmpty())
                <div class="mt-3 flex flex-col items-center gap-3 rounded-2xl border border-dashed border-gray-300 px-6 py-10 text-center dark:border-gray-700">
                    <span class="inline-flex h-14 w-14 items-center justify-center rounded-full bg-gray-100 text-gray-500 dark:bg-white/[0.06] dark:text-gray-300">
                        <x-menu.icon name="article" class="h-7 w-7" aria-hidden="true" />
                    </span>
                    <h3 class="text-base font-semibold text-gray-900 dark:text-white">{{ __('organization.console.billing.invoices_empty') }}</h3>
                    <p class="max-w-sm text-sm text-gray-500 dark:text-gray-400">{{ __('organization.console.billing.invoices_empty_description') }}</p>
                </div>
            @else
                <div class="mt-3 overflow-x-auto">
                    <table class="w-full min-w-[44rem] text-left text-sm">
                        <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400">
                            <tr>
                                <th scope="col" class="px-3 py-2 font-semibold">{{ __('organization.console.billing.invoice_number') }}</th>
                                <th scope="col" class="px-3 py-2 font-semibold">{{ __('organization.console.billing.invoice_issued_at') }}</th>
                                <th scope="col" class="px-3 py-2 font-semibold">{{ __('organization.console.billing.invoice_due_at') }}</th>
                                <th scope="col" class="px-3 py-2 font-semibold">{{ __('organization.console.billing.invoice_total') }}</th>
                                <th scope="col" class="px-3 py-2 font-semibold">{{ __('organization.console.billing.invoice_status') }}</th>
                                <th scope="col" class="px-3 py-2"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            @foreach ($invoices as $invoice)
                                <tr>
                                    <td class="px-3 py-3 font-medium text-gray-900 dark:text-white">{{ $invoice->number }}</td>
                                    <td class="px-3 py-3 text-gray-600 dark:text-gray-300">{{ $invoice->issued_at?->format('d.m.Y') ?: '—' }}</td>
                                    <td class="px-3 py-3 text-gray-600 dark:text-gray-300">
                                        {{ $invoice->due_at?->format('d.m.Y') ?: '—' }}
                                        @if ($invoice->isOverdue())
                                            <span class="mt-1 flex items-center gap-1 text-xs font-semibold text-warning-600 dark:text-warning-300">
                                                <x-menu.icon name="warning" class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                                                {{ __('organization.console.billing.overdue') }}
                                            </span>
                                        @endif
                                    </td>
                                    <td class="px-3 py-3 text-gray-900 dark:text-white">{{ Money::format((int) $invoice->total_minor, $invoice->currency) }}</td>
                                    <td class="px-3 py-3 text-gray-600 dark:text-gray-300">{{ __('organization.invoice_statuses.'.$invoice->status->value) }}</td>
                                    <td class="px-3 py-3">
                                        <div class="flex flex-wrap justify-end gap-2">
                                            @foreach ($invoice->status === \App\Enums\OrganizationInvoiceStatus::Paid ? ['invoice', 'contract', 'act'] : ['invoice', 'contract'] as $document)
                                                <a href="{{ Localization::path('/dashboard/organization/invoices/'.$invoice->uuid).'?document='.$document }}"
                                                    class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-gray-300 px-3 text-xs font-semibold text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-white/[0.06]">
                                                    <x-menu.icon name="download" class="h-4 w-4" aria-hidden="true" />
                                                    {{ __('organization.console.billing.download_'.$document) }}
                                                </a>
                                            @endforeach
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if ($invoices->hasPages())
                    <div class="mt-4">
                        {{ $invoices->links() }}
                    </div>
                @endif
            @endif
            @endif
        </x-organization.console>
    </div>
@endsection

@push('scripts')
    <script nonce="{{ $cspNonce }}">
        window.addedSeatsSum = (config) => ({
            sum: '',
            timer: null,
            controller: null,

            init() {
                this.refresh();
            },

            refresh(delay = 0) {
                this.sum = '';
                this.controller?.abort();
                clearTimeout(this.timer);
                this.timer = setTimeout(() => this.load(), delay);
            },

            async load() {
                const field = this.$refs.seats.value.trim();
                const seats = Number(field);

                if (document.hidden || !/^\d+$/.test(field) || seats < 1 || seats > config.max) {
                    return;
                }

                const controller = new AbortController();
                this.controller = controller;

                try {
                    const response = await fetch(`${config.url}?seats=${seats}`, {
                        credentials: 'same-origin',
                        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                        signal: controller.signal,
                    });
                    const quote = response.ok ? (await response.json())?.data : null;

                    if (controller.signal.aborted) {
                        return;
                    }

                    const endsOn = seats <= config.seatsInNext ? config.nextStartsOn : config.endsOn;
                    const stated = quote?.added_seats === seats && Number.isInteger(quote.total_gross_minor) && endsOn;
                    const total = stated ? `${window.edugamesMoney.format(quote.total_gross_minor, quote.currency)} ${config.currency}` : '';

                    this.sum = stated ? config.text.replace(':total', total.replaceAll(' ', '\u00A0')).replace(':date', endsOn) : '';
                    this.timer = stated ? setTimeout(() => this.load(), 60000) : null;
                } catch (error) {
                    if (!controller.signal.aborted) {
                        this.sum = '';
                    }
                }
            },
        });
    </script>
@endpush
