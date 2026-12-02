@php
    $timeline = $this->getTimeline();
    $sales = $this->getSales();
    $period = $this->getSelectedPeriod();
    $filters = $this->getFilters();
@endphp

<x-filament-widgets::widget class="admin-dash-widget">
    <x-admin-dashboard.card
        id="dash-payments"
        accent="green"
        icon="heroicon-o-banknotes"
        :title="__('admin.dashboard.payments.title')"
        :description="__('admin.dashboard.payments.description')"
    >
        @if ($this->hasAnalyticsError || $timeline === null || $sales === null)
            <x-admin-dashboard.state
                variant="error"
                height="300px"
                :message="__('admin.dashboard.states.error')"
            />
        @else
            {{-- Calendar windows: measured from today, this week and this month. --}}
            <div class="admin-dash-sales" aria-live="polite" aria-atomic="true">
                <div class="admin-dash-sales__primary">
                    <p class="admin-dash-sales__label">{{ __('admin.dashboard.payments.today') }}</p>
                    <p class="admin-dash-sales__value">
                        {{ $this->formatMinor($sales['today_amount_minor'], $sales['currency']) }}
                    </p>
                    <p class="admin-dash-sales__meta">
                        {{ __('admin.dashboard.payments.payment_count', [
                            'count' => $this->formatCount($sales['today_count']),
                        ]) }}
                    </p>
                </div>

                <div class="admin-dash-sales__secondary">
                    @foreach (['week', 'month'] as $window)
                        <div class="admin-dash-sales__item">
                            <p class="admin-dash-sales__label">{{ __('admin.dashboard.payments.'.$window) }}</p>
                            <p class="admin-dash-sales__value admin-dash-sales__value--sm">
                                {{ $this->formatMinor($sales[$window.'_amount_minor'], $sales['currency']) }}
                            </p>
                            <p class="admin-dash-sales__meta">
                                {{ __('admin.dashboard.payments.payment_count', [
                                    'count' => $this->formatCount($sales[$window.'_count']),
                                ]) }}
                            </p>
                        </div>
                    @endforeach
                </div>
            </div>

            {{-- Rolling windows: the trend for whichever period is selected. --}}
            <div class="admin-dash-trend">
                <div class="admin-dash-trend__head">
                    <h3 class="admin-dash-trend__title">{{ __('admin.dashboard.payments.trend') }}</h3>

                    {{-- Segmented buttons with aria-pressed rather than partial tab
                         semantics. Every value is re-validated server-side. --}}
                    <div class="admin-dash-segmented" role="group" aria-label="{{ __('admin.dashboard.payments.period_group') }}">
                        @foreach ($filters as $value => $label)
                            <button
                                type="button"
                                class="admin-dash-segmented__btn"
                                aria-pressed="{{ $period === $value ? 'true' : 'false' }}"
                                wire:click="setPeriod('{{ $value }}')"
                                wire:loading.attr="disabled"
                                wire:target="setPeriod"
                            >
                                {{ $label }}
                            </button>
                        @endforeach
                    </div>
                </div>

                <div class="admin-dash-summary admin-dash-summary--3">
                    <div class="admin-dash-summary__item">
                        <p class="admin-dash-summary__label">{{ __('admin.dashboard.payments.revenue') }}</p>
                        <p class="admin-dash-summary__value">{{ $this->formatMoney($timeline['total_amount']) }}</p>
                    </div>
                    <div class="admin-dash-summary__item">
                        <p class="admin-dash-summary__label">{{ __('admin.dashboard.payments.count') }}</p>
                        <p class="admin-dash-summary__value">{{ $this->formatCount($timeline['total_count']) }}</p>
                    </div>
                    <div class="admin-dash-summary__item">
                        <p class="admin-dash-summary__label">{{ __('admin.dashboard.payments.average') }}</p>
                        <p class="admin-dash-summary__value">{{ $this->formatMoney($timeline['average_amount']) }}</p>
                    </div>
                </div>

                @if ($timeline['total_count'] === 0)
                    <x-admin-dashboard.state
                        variant="empty"
                        height="300px"
                        :message="__('admin.dashboard.payments.empty')"
                    />
                @else
                    <x-admin-dashboard.chart :widget="$this" height="300px" />
                @endif
            </div>

            <p class="admin-dash-caption">
                {{ __('admin.dashboard.payments.caption', [
                    'period' => $filters[$period],
                    'currency' => $timeline['currency'],
                ]) }}

                @if ($timeline['peak_label'] !== null && $timeline['peak_amount'] > 0)
                    <span class="admin-dash-caption__peak">
                        {{ __('admin.dashboard.payments.peak', [
                            'label' => $timeline['peak_label'],
                            'amount' => $this->formatMoney($timeline['peak_amount']),
                        ]) }}
                    </span>
                @endif

                @if ($timeline['truncated'])
                    <span class="admin-dash-caption__note">
                        {{ __('admin.dashboard.payments.truncated', [
                            'months' => \App\Services\Billing\AdminPaymentAnalyticsService::ALL_TIME_MAX_MONTHS,
                        ]) }}
                    </span>
                @endif
            </p>

            <x-admin-dashboard.chart-fallback
                :caption="__('admin.dashboard.payments.table_caption')"
                :label-heading="__('admin.dashboard.payments.table_period')"
                :value-heading="__('admin.dashboard.payments.table_amount')"
                :labels="$timeline['labels']"
                :values="array_map(fn ($amount) => $this->formatMoney($amount), $timeline['amounts'])"
            />
        @endif
    </x-admin-dashboard.card>
</x-filament-widgets::widget>
