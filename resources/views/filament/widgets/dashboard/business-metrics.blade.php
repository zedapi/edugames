@php
    $revenue = $this->getRevenue();
    $engagement = $this->getEngagement();
    $activeGuests = $engagement === null ? null : $this->getActiveGuests();

    $money = $revenue === null ? [] : [
        ['key' => 'mrr', 'value' => $this->formatMoney($revenue['mrr_minor'], $revenue['currency'])],
        ['key' => 'arr', 'value' => $this->formatMoney($revenue['arr_minor'], $revenue['currency'])],
        ['key' => 'arppu', 'value' => $this->formatMoney($revenue['arppu_minor'], $revenue['currency'])],
        ['key' => 'payers', 'value' => $this->formatCount($revenue['payers'])],
    ];

    $activity = $engagement === null ? [] : [
        ['key' => 'dau', 'value' => $engagement['dau'] === null ? '—' : $this->formatCount($engagement['dau'])],
        ['key' => 'mau', 'value' => $this->formatCount($engagement['mau']), 'hint' => $engagement['includes_today'] ? null : 'mau_hint_without_today'],
        ['key' => 'stickiness', 'value' => $engagement['stickiness'] === null ? '—' : $engagement['stickiness'].'%'],
    ];

    if ($activeGuests !== null) {
        $activity[] = ['key' => 'active_guests', 'value' => '≈ '.$this->formatCount($activeGuests)];
    }
@endphp

<x-filament-widgets::widget class="admin-dash-widget">
    <x-admin-dashboard.card
        id="dash-business"
        accent="indigo"
        icon="heroicon-o-presentation-chart-line"
        :title="__('admin.dashboard.business.title')"
        :description="__('admin.dashboard.business.description')"
    >
        @if ($this->hasAnalyticsError)
            <x-admin-dashboard.state
                variant="error"
                :message="__('admin.dashboard.states.error')"
            />
        @else
            <div class="admin-dash-summary admin-dash-summary--2" aria-live="polite" aria-atomic="true">
                @foreach ([...$money, ...$activity] as $metric)
                    <div class="admin-dash-summary__item">
                        <p class="admin-dash-summary__label">{{ __('admin.dashboard.business.'.$metric['key']) }}</p>
                        <p class="admin-dash-summary__value">{{ $metric['value'] }}</p>
                        <p class="admin-dash-summary__hint">{{ __('admin.dashboard.business.'.($metric['hint'] ?? $metric['key'].'_hint')) }}</p>
                    </div>
                @endforeach
            </div>

            @if ($revenue !== null)
                <p class="admin-dash-caption">{{ $revenue['currency'] }}</p>
            @endif
        @endif
    </x-admin-dashboard.card>
</x-filament-widgets::widget>
