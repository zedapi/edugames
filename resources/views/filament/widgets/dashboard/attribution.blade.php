@php
    $stats = $this->getStats();
    $ranges = $this->getRangeOptions();
    $models = $this->getModelOptions();
    $showRevenue = $this->canSeeRevenue();
@endphp

<x-filament-widgets::widget class="admin-dash-widget">
    <x-admin-dashboard.card
        id="dash-attribution"
        accent="violet"
        icon="heroicon-o-megaphone"
        :title="__('admin.dashboard.attribution.title')"
        :description="__('admin.dashboard.attribution.description')"
    >
        <x-slot:controls>
            <div class="admin-dash-segmented" role="group" aria-label="{{ __('admin.dashboard.attribution.model_group') }}">
                @foreach ($models as $option)
                    <button
                        type="button"
                        class="admin-dash-segmented__btn"
                        aria-pressed="{{ $this->model === $option['key'] ? 'true' : 'false' }}"
                        wire:click="setModel('{{ $option['key'] }}')"
                        wire:loading.attr="disabled"
                        wire:target="setModel"
                    >
                        {{ $option['label'] }}
                    </button>
                @endforeach
            </div>
            <div class="admin-dash-segmented" role="group" aria-label="{{ __('admin.dashboard.attribution.range_group') }}">
                @foreach ($ranges as $option)
                    <button
                        type="button"
                        class="admin-dash-segmented__btn"
                        aria-pressed="{{ $this->range === $option['key'] ? 'true' : 'false' }}"
                        wire:click="setRange('{{ $option['key'] }}')"
                        wire:loading.attr="disabled"
                        wire:target="setRange"
                    >
                        {{ $option['label'] }}
                    </button>
                @endforeach
            </div>
        </x-slot:controls>

        @if ($this->hasAnalyticsError || $stats === null)
            <x-admin-dashboard.state variant="error" :message="__('admin.dashboard.states.error')" />
        @elseif ($stats['total'] === 0)
            <x-admin-dashboard.state variant="empty" :message="__('admin.dashboard.attribution.empty')" />
        @else
            <div class="admin-dash-summary admin-dash-summary--3" aria-live="polite" aria-atomic="true">
                <div class="admin-dash-summary__item">
                    <p class="admin-dash-summary__label">{{ __('admin.dashboard.attribution.total') }}</p>
                    <p class="admin-dash-summary__value">{{ $this->formatCount($stats['total']) }}</p>
                </div>
                <div class="admin-dash-summary__item">
                    <p class="admin-dash-summary__label">{{ __('admin.dashboard.attribution.groups') }}</p>
                    <p class="admin-dash-summary__value">{{ $this->formatCount($stats['groups']) }}</p>
                </div>
                <div class="admin-dash-summary__item">
                    <p class="admin-dash-summary__label">{{ __('admin.dashboard.attribution.paying') }}</p>
                    <p class="admin-dash-summary__value">{{ $this->formatCount((int) array_sum(array_column($stats['rows'], 'paying')) + $stats['others']['paying']) }}</p>
                </div>
            </div>

            <div class="admin-dash-table-scroll" role="region" tabindex="0" aria-label="{{ __('admin.dashboard.attribution.table_label') }}">
                <table class="admin-dash-table" aria-label="{{ __('admin.dashboard.attribution.table_label') }}">
                    <caption class="admin-dash-table__caption">{{ __('admin.dashboard.attribution.table_caption') }}</caption>
                    <thead>
                        <tr>
                            <th scope="col" class="admin-dash-table__th">#</th>
                            <th scope="col" class="admin-dash-table__th">{{ __('admin.dashboard.attribution.source') }}</th>
                            <th scope="col" class="admin-dash-table__th">{{ __('admin.dashboard.attribution.campaign') }}</th>
                            <th scope="col" class="admin-dash-table__th admin-dash-table__th--meter">
                                <span class="admin-dash-sr-only">{{ __('admin.dashboard.attribution.meter') }}</span>
                            </th>
                            <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">{{ __('admin.dashboard.attribution.registrations') }}</th>
                            <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">{{ __('admin.dashboard.attribution.paying') }}</th>
                            <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">{{ __('admin.dashboard.attribution.conversion') }}</th>
                            @if ($showRevenue)
                                <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">{{ __('admin.dashboard.attribution.revenue') }}</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($stats['rows'] as $index => $row)
                            <tr class="admin-dash-table__row">
                                <td class="admin-dash-table__rank">{{ $index + 1 }}</td>
                                <th scope="row" class="admin-dash-table__label">
                                    <span>{{ $row['source'] }}</span>
                                    <span class="admin-dash-table__sublabel admin-dash-table__sublabel--inline">{{ $row['medium'] }}</span>
                                </th>
                                <td class="admin-dash-table__label">{{ $row['campaign'] ?? __('admin.dashboard.attribution.no_campaign') }}</td>
                                <td class="admin-dash-table__meter-cell">
                                    <span class="admin-dash-plans__meter" aria-hidden="true">
                                        <span class="admin-dash-plans__meter-fill" style="width: {{ $this->share($row['registrations'], $stats['total']) }}%; background-color: var(--admin-dash-violet)"></span>
                                    </span>
                                </td>
                                <td class="admin-dash-table__num">{{ $this->formatCount($row['registrations']) }}</td>
                                <td class="admin-dash-table__num">{{ $this->formatCount($row['paying']) }}</td>
                                <td class="admin-dash-table__num admin-dash-table__num--muted">{{ $this->formatConversion($row['paying'], $row['registrations']) }}</td>
                                @if ($showRevenue)
                                    <td class="admin-dash-table__num">{{ $this->formatMoney($row['revenue_minor'], $stats['currency']) }}</td>
                                @endif
                            </tr>
                        @endforeach

                        @if ($stats['others']['registrations'] > 0)
                            <tr class="admin-dash-table__row admin-dash-table__row--separate">
                                <th scope="row" colspan="3" class="admin-dash-table__label">{{ __('admin.dashboard.attribution.others') }}</th>
                                <td class="admin-dash-table__meter-cell">
                                    <span class="admin-dash-plans__meter" aria-hidden="true">
                                        <span class="admin-dash-plans__meter-fill" style="width: {{ $this->share($stats['others']['registrations'], $stats['total']) }}%; background-color: #94a3b8"></span>
                                    </span>
                                </td>
                                <td class="admin-dash-table__num">{{ $this->formatCount($stats['others']['registrations']) }}</td>
                                <td class="admin-dash-table__num">{{ $this->formatCount($stats['others']['paying']) }}</td>
                                <td class="admin-dash-table__num admin-dash-table__num--muted">{{ $this->formatConversion($stats['others']['paying'], $stats['others']['registrations']) }}</td>
                                @if ($showRevenue)
                                    <td class="admin-dash-table__num">{{ $this->formatMoney($stats['others']['revenue_minor'], $stats['currency']) }}</td>
                                @endif
                            </tr>
                        @endif
                    </tbody>
                </table>
            </div>

            <p class="admin-dash-caption">
                <x-admin-dashboard.caption-note icon="clock">
                {{ __('admin.dashboard.attribution.note', ['since' => config('edugames.attribution.available_since')]) }}
                </x-admin-dashboard.caption-note>
            </p>

            <p class="admin-dash-caption">{{ __('admin.dashboard.attribution.caveat') }}</p>

            @if ($showRevenue)
                <p class="admin-dash-caption">{{ __('admin.dashboard.attribution.revenue_note', ['currency' => $stats['currency']]) }}</p>
            @endif
        @endif
    </x-admin-dashboard.card>
</x-filament-widgets::widget>
