@php
    $traffic = $this->getTraffic();
    $metrics = $traffic['metrics'] ?? $this->getMetricKeys();
@endphp

<x-filament-widgets::widget class="admin-dash-widget">
    <x-admin-dashboard.card
        id="dash-traffic"
        accent="blue"
        icon="heroicon-o-presentation-chart-line"
        :title="__('admin.dashboard.traffic.title')"
        :description="__('admin.dashboard.traffic.description')"
    >
        <x-slot:controls>
            <div class="admin-dash-select">
                <label class="admin-dash-select__label" for="traffic-country-select">
                    {{ __('admin.dashboard.traffic.country_label') }}
                </label>
                <select
                    id="traffic-country-select"
                    class="admin-dash-select__input"
                    wire:change="setCountry($event.target.value)"
                >
                    @foreach ($this->getCountryOptions() as $option)
                        <option value="{{ $option['key'] }}" @selected($this->country === $option['key'])>
                            {{ $option['label'] }}
                        </option>
                    @endforeach
                </select>
                <span class="admin-dash-select__hint" wire:loading.inline-flex wire:target="setCountry">
                    <x-filament::icon icon="heroicon-m-arrow-path" class="admin-dash-select__hint-icon" />
                    {{ __('admin.dashboard.states.retrying') }}
                </span>
            </div>
        </x-slot:controls>
        @if ($this->hasAnalyticsError || $traffic === null)
            <x-admin-dashboard.state
                variant="error"
                :message="__('admin.dashboard.states.error')"
            />
        @else
            <div>
                <p id="dash-traffic-caption" class="admin-dash-table__caption" aria-live="polite" aria-atomic="true">
                    {{ __('admin.dashboard.traffic.table_caption', ['days' => $traffic['days'], 'country' => $this->selectedCountryLabel()]) }}
                </p>

                <div
                    class="admin-dash-table-scroll"
                    role="region"
                    tabindex="0"
                    aria-labelledby="dash-traffic-caption"
                    wire:loading.attr="aria-busy"
                    wire:target="setCountry"
                >
                    <table class="admin-dash-table admin-dash-table--traffic" aria-labelledby="dash-traffic-caption">

                        <thead>
                            <tr>
                                <th scope="col" class="admin-dash-table__th">{{ __('admin.dashboard.traffic.columns.day') }}</th>

                                @foreach ($metrics as $metric)
                                    <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">
                                        {{ __('admin.dashboard.traffic.columns.'.$metric) }}
                                    </th>
                                @endforeach
                            </tr>
                        </thead>

                        <tbody>
                            @foreach ($traffic['rows'] as $row)
                                <tr class="admin-dash-table__row">
                                    <th scope="row" class="admin-dash-table__label">
                                        {{ $row['label'] }}
                                        <span class="admin-dash-table__sublabel">{{ $row['weekday'] }}</span>

                                        {{-- One status line per row, so a day that is both incomplete
                                             and partial reads as one sentence under one glyph rather
                                             than two notes, one of them iconless. An unavailable day
                                             already says nothing was counted, so the partial half is
                                             dropped there. --}}
                                        @php($partialNote = $this->partialNote($row))

                                        @if (! $row['complete'] || $partialNote !== null)
                                            <span class="admin-dash-table__status">
                                                <x-filament::icon :icon="$row['available'] ? 'heroicon-m-clock' : 'heroicon-m-exclamation-triangle'" class="admin-dash-table__status-icon" />
                                                @if (! $row['available'])
                                                    {{ __('admin.dashboard.traffic.unavailable') }}
                                                @elseif (! $row['complete'] && $row['is_today'])
                                                    {{ __('admin.dashboard.traffic.in_progress', ['time' => $this->formatAsOf($row['as_of'])]) }}
                                                @elseif (! $row['complete'])
                                                    {{ __('admin.dashboard.traffic.not_finalized', ['time' => $this->formatAsOf($row['as_of'])]) }}
                                                @endif

                                                @if ($partialNote !== null)
                                                    {{ ! $row['complete'] ? '· '.$partialNote : $partialNote }}
                                                @endif
                                            </span>
                                        @endif
                                    </th>

                                    @foreach ($metrics as $metric)
                                        @php($cell = $row['metrics'][$metric])
                                        <td class="admin-dash-table__num">
                                            {{ $this->formatValue($metric, $cell['value']) }}

                                            {{-- The direction is written out as a sign, so colour
                                                 is never the only signal that a day fell. --}}
                                            <span class="admin-dash-delta admin-dash-delta--{{ $this->deltaTone($cell['delta']) }}">
                                                {{ $this->formatDelta($metric, $cell['delta']) }}
                                                <span class="admin-dash-delta__share">{{ $this->formatPercent($cell['delta_percent']) }}</span>
                                            </span>
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>

                        <tfoot>
                            <tr class="admin-dash-table__row admin-dash-table__row--separate">
                                <th scope="row" class="admin-dash-table__label">{{ __('admin.dashboard.traffic.per_day') }}</th>

                                @foreach ($metrics as $metric)
                                    @php($total = $traffic['totals'][$metric])
                                    <td class="admin-dash-table__num admin-dash-table__num--muted">
                                        {{ $this->formatPerDay($metric, $total['per_day']) }}

                                        @if ($total['total'] !== null)
                                            <span class="admin-dash-delta admin-dash-delta--flat">
                                                {{ __('admin.dashboard.traffic.window_total', [
                                                    'total' => $this->formatValue($metric, $total['total']),
                                                ]) }}
                                            </span>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>

            <p class="admin-dash-caption">
                @if (collect($traffic['rows'])->contains(fn (array $row): bool => $row['guests_paused']))
                    <x-admin-dashboard.caption-note icon="warning" stale>{{ __('admin.dashboard.traffic.guests_paused') }}</x-admin-dashboard.caption-note>
                @endif

                <span class="admin-dash-caption__note">{{ __('admin.dashboard.traffic.unique_visitors_hint') }}</span>

                @if ($traffic['country'] !== \App\Services\Admin\AdminDashboardAnalyticsService::TRAFFIC_ALL_COUNTRIES)
                    <span class="admin-dash-caption__note">{{ __('admin.dashboard.traffic.country_caption') }}</span>
                @endif

                <span class="admin-dash-caption__note">{{ __('admin.dashboard.traffic.caption', ['metrics' => $this->partialMetricsLabel()]) }}</span>
            </p>
        @endif
    </x-admin-dashboard.card>
</x-filament-widgets::widget>
