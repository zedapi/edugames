@php
    $registrations = $this->getRegistrations();
    $timeline = $this->getTimeline();
    $period = $this->getSelectedPeriod();
    $filters = $this->getFilters();
@endphp

<x-filament-widgets::widget class="admin-dash-widget">
    <x-admin-dashboard.card
        id="dash-registrations"
        accent="blue"
        icon="heroicon-o-user-plus"
        :title="__('admin.dashboard.registrations.title')"
        :description="__('admin.dashboard.registrations.description')"
    >
        @if ($this->hasAnalyticsError || $registrations === null || $timeline === null)
            <x-admin-dashboard.state
                variant="error"
                height="300px"
                :message="__('admin.dashboard.states.error')"
            />
        @else
            {{-- Calendar windows: today, yesterday, this week and this month. --}}
            <div class="admin-dash-summary admin-dash-summary--4" aria-live="polite" aria-atomic="true">
                @foreach (['today', 'yesterday', 'week', 'month'] as $window)
                    <div class="admin-dash-summary__item">
                        <p class="admin-dash-summary__label">{{ __('admin.dashboard.registrations.'.$window) }}</p>
                        <p class="admin-dash-summary__value">{{ $this->formatCount($registrations[$window]) }}</p>
                    </div>
                @endforeach
            </div>

            {{-- Rolling windows: the trend for whichever period is selected. --}}
            <div class="admin-dash-trend">
                <div class="admin-dash-trend__head">
                    <h3 class="admin-dash-trend__title">{{ __('admin.dashboard.registrations.trend') }}</h3>

                    <div class="admin-dash-segmented" role="group" aria-label="{{ __('admin.dashboard.registrations.period_group') }}">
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

                <div class="admin-dash-summary admin-dash-summary--2">
                    <div class="admin-dash-summary__item">
                        <p class="admin-dash-summary__label">{{ __('admin.dashboard.registrations.period_total') }}</p>
                        <p class="admin-dash-summary__value">{{ $this->formatCount($timeline['total']) }}</p>
                    </div>
                    <div class="admin-dash-summary__item">
                        <p class="admin-dash-summary__label">{{ __('admin.dashboard.registrations.period_average') }}</p>
                        <p class="admin-dash-summary__value">{{ $this->formatAverage($timeline['average']) }}</p>
                    </div>
                </div>

                @if ($timeline['total'] === 0)
                    <x-admin-dashboard.state
                        variant="empty"
                        height="300px"
                        :message="__('admin.dashboard.registrations.empty')"
                    />
                @else
                    <x-admin-dashboard.chart :widget="$this" height="300px" />
                @endif
            </div>

            <p class="admin-dash-caption">
                {{ __('admin.dashboard.registrations.caption', ['period' => $filters[$period]]) }}

                @if ($timeline['peak_label'] !== null && $timeline['peak_count'] > 0)
                    <span class="admin-dash-caption__peak">
                        {{ __('admin.dashboard.registrations.peak', [
                            'label' => $timeline['peak_label'],
                            'count' => $this->formatCount($timeline['peak_count']),
                        ]) }}
                    </span>
                @endif

                @if ($timeline['truncated'])
                    <span class="admin-dash-caption__note">
                        {{ __('admin.dashboard.registrations.truncated', [
                            'months' => \App\Services\Billing\AdminPaymentAnalyticsService::ALL_TIME_MAX_MONTHS,
                        ]) }}
                    </span>
                @endif
            </p>

            <x-admin-dashboard.chart-fallback
                :caption="__('admin.dashboard.registrations.table_caption')"
                :label-heading="__('admin.dashboard.registrations.table_window')"
                :value-heading="__('admin.dashboard.registrations.table_count')"
                :labels="$timeline['labels']"
                :values="array_map(fn ($count) => $this->formatCount($count), $timeline['counts'])"
            />
        @endif
    </x-admin-dashboard.card>
</x-filament-widgets::widget>
