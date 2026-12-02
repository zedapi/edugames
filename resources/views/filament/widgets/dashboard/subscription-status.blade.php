@php
    $subscriptions = $this->getSubscriptions();
    $segments = $this->getSegments();
    $hasData = $this->hasAnySegmentData();
@endphp

<x-filament-widgets::widget class="admin-dash-widget">
    <x-admin-dashboard.card
        id="dash-subscription-status"
        accent="green"
        icon="heroicon-o-chart-pie"
        :title="__('admin.dashboard.subscriptions.title')"
        :description="__('admin.dashboard.subscriptions.description')"
    >
        @if ($this->hasAnalyticsError || $subscriptions === null)
            <x-admin-dashboard.state
                variant="error"
                height="300px"
                :message="__('admin.dashboard.states.error')"
            />
        @elseif (! $hasData)
            <x-admin-dashboard.state
                variant="empty"
                height="300px"
                :message="__('admin.dashboard.subscriptions.empty')"
            />
        @else
            <div class="admin-dash-doughnut">
                <x-admin-dashboard.chart :widget="$this" height="300px" />

                {{-- The centre reports Active Paid + Gift and says so. It must
                     never read "Active" while Gift is plotted separately, which
                     would imply the segments overlap. --}}
                <div class="admin-dash-doughnut__centre" aria-hidden="true">
                    <p class="admin-dash-doughnut__value">
                        {{ $this->formatCount($subscriptions['active_access_total']) }}
                    </p>
                    <p class="admin-dash-doughnut__label">{{ __('admin.dashboard.subscriptions.centre_label') }}</p>
                </div>
            </div>

            <ul class="admin-dash-legend">
                @foreach ($segments as $segment)
                    <li class="admin-dash-legend__item">
                        <span class="admin-dash-legend__swatch" style="background-color: {{ $segment['color'] }}" aria-hidden="true"></span>
                        <span class="admin-dash-legend__label">{{ $segment['label'] }}</span>
                        <span class="admin-dash-legend__value">{{ $this->formatCount($segment['value']) }}</span>
                    </li>
                @endforeach
            </ul>

            <p class="admin-dash-caption">
                {{ __('admin.dashboard.subscriptions.caption', [
                    'total' => $this->formatCount($subscriptions['eligible_total']),
                ]) }}
            </p>

            <x-admin-dashboard.chart-fallback
                :caption="__('admin.dashboard.subscriptions.table_caption')"
                :label-heading="__('admin.dashboard.subscriptions.table_segment')"
                :value-heading="__('admin.dashboard.subscriptions.table_count')"
                :labels="array_column($segments, 'label')"
                :values="array_map(fn ($value) => $this->formatCount($value), array_column($segments, 'value'))"
            />
        @endif
    </x-admin-dashboard.card>
</x-filament-widgets::widget>
