@php
    $subscriptions = $this->getSubscriptions();
    $rows = $this->getRows();
@endphp

<x-filament-widgets::widget class="admin-dash-widget">
    <x-admin-dashboard.card
        id="dash-plans"
        accent="indigo"
        icon="heroicon-o-rectangle-stack"
        :title="__('admin.dashboard.plans.title')"
        :description="__('admin.dashboard.plans.description')"
    >
        @if ($this->hasAnalyticsError || $subscriptions === null)
            <x-admin-dashboard.state
                variant="error"
                :message="__('admin.dashboard.states.error')"
            />
        @elseif ($subscriptions['eligible_total'] === 0)
            <x-admin-dashboard.state
                variant="empty"
                :message="__('admin.dashboard.plans.empty')"
            />
        @else
            <ul class="admin-dash-plans">
                @foreach ($rows as $row)
                    <li class="admin-dash-plans__row">
                        <span class="admin-dash-plans__swatch" style="background-color: {{ $row['color'] }}" aria-hidden="true"></span>
                        <span class="admin-dash-plans__label">{{ $row['label'] }}</span>

                        <span class="admin-dash-plans__meter" aria-hidden="true">
                            <span class="admin-dash-plans__meter-fill" style="width: {{ $row['share'] }}%; background-color: {{ $row['color'] }}"></span>
                        </span>

                        <span class="admin-dash-plans__value">
                            {{ $this->formatCount($row['value']) }}
                            <span class="admin-dash-plans__share">{{ $row['share'] }}%</span>
                        </span>
                    </li>
                @endforeach
            </ul>

            <p class="admin-dash-caption">
                {{ __('admin.dashboard.plans.caption', [
                    'total' => $this->formatCount($subscriptions['eligible_total']),
                ]) }}

                @if ($subscriptions['has_unknown_plans'])
                    <span class="admin-dash-caption__note">{{ __('admin.dashboard.plans.partial') }}</span>
                @endif
            </p>
        @endif
    </x-admin-dashboard.card>
</x-filament-widgets::widget>
