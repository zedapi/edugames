@php
    $stats = $this->getStats();
    $ranges = $this->getRangeOptions();
@endphp

<x-filament-widgets::widget class="admin-dash-widget">
    <x-admin-dashboard.card
        id="dash-registered-countries"
        accent="blue"
        icon="heroicon-o-map"
        :title="__('admin.dashboard.registered_countries.title')"
        :description="__('admin.dashboard.registered_countries.description')"
    >
        <x-slot:controls>
            <div class="admin-dash-segmented" role="group" aria-label="{{ __('admin.dashboard.registered_countries.range_group') }}">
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
            <x-admin-dashboard.state variant="empty" :message="__('admin.dashboard.registered_countries.empty')" />
        @else
            <div class="admin-dash-summary admin-dash-summary--3" aria-live="polite" aria-atomic="true">
                <div class="admin-dash-summary__item">
                    <p class="admin-dash-summary__label">{{ __('admin.dashboard.registered_countries.total') }}</p>
                    <p class="admin-dash-summary__value">{{ $this->formatCount($stats['total']) }}</p>
                </div>
                <div class="admin-dash-summary__item">
                    <p class="admin-dash-summary__label">{{ __('admin.dashboard.registered_countries.countries') }}</p>
                    <p class="admin-dash-summary__value">{{ $this->formatCount($stats['countries']) }}</p>
                </div>
                <div class="admin-dash-summary__item">
                    <p class="admin-dash-summary__label">{{ __('admin.dashboard.registered_countries.unknown') }}</p>
                    <p class="admin-dash-summary__value">{{ $this->formatCount($stats['unknown']) }}</p>
                </div>
            </div>

            <div class="admin-dash-table-scroll" role="region" tabindex="0" aria-label="{{ __('admin.dashboard.registered_countries.table_label') }}">
                <table class="admin-dash-table" aria-label="{{ __('admin.dashboard.registered_countries.table_label') }}">
                    <caption class="admin-dash-table__caption">{{ __('admin.dashboard.registered_countries.table_caption') }}</caption>
                    <thead>
                        <tr>
                            <th scope="col" class="admin-dash-table__th">#</th>
                            <th scope="col" class="admin-dash-table__th">{{ __('admin.dashboard.registered_countries.country') }}</th>
                            <th scope="col" class="admin-dash-table__th admin-dash-table__th--meter">
                                <span class="admin-dash-sr-only">{{ __('admin.dashboard.registered_countries.meter') }}</span>
                            </th>
                            <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">{{ __('admin.dashboard.registered_countries.users') }}</th>
                            <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">{{ __('admin.dashboard.registered_countries.share') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($stats['rows'] as $index => $row)
                            <tr class="admin-dash-table__row">
                                <td class="admin-dash-table__rank">{{ $index + 1 }}</td>
                                <th scope="row" class="admin-dash-table__label">
                                    @php($flag = $this->countryFlagUrl($row['code']))
                                    <span class="admin-country-cell">
                                        @if ($flag)
                                            <img src="{{ $flag }}" alt="" loading="lazy" decoding="async" class="admin-country-cell__flag">
                                        @endif
                                        <span>{{ $this->countryLabel($row['code']) }}</span>
                                    </span>
                                    <span class="admin-dash-table__sublabel admin-dash-table__sublabel--inline">{{ $row['code'] }}</span>
                                </th>
                                <td class="admin-dash-table__meter-cell">
                                    <span class="admin-dash-plans__meter" aria-hidden="true">
                                        <span class="admin-dash-plans__meter-fill" style="width: {{ $this->share($row['count'], $stats['total']) }}%; background-color: var(--admin-dash-blue)"></span>
                                    </span>
                                </td>
                                <td class="admin-dash-table__num">{{ $this->formatCount($row['count']) }}</td>
                                <td class="admin-dash-table__num admin-dash-table__num--muted">{{ $this->formatShare($row['count'], $stats['total']) }}</td>
                            </tr>
                        @endforeach

                        @if ($stats['others'] > 0)
                            <tr class="admin-dash-table__row admin-dash-table__row--separate">
                                <th scope="row" colspan="2" class="admin-dash-table__label">{{ __('admin.dashboard.registered_countries.others') }}</th>
                                <td class="admin-dash-table__meter-cell">
                                    <span class="admin-dash-plans__meter" aria-hidden="true">
                                        <span class="admin-dash-plans__meter-fill" style="width: {{ $this->share($stats['others'], $stats['total']) }}%; background-color: #94a3b8"></span>
                                    </span>
                                </td>
                                <td class="admin-dash-table__num">{{ $this->formatCount($stats['others']) }}</td>
                                <td class="admin-dash-table__num admin-dash-table__num--muted">{{ $this->formatShare($stats['others'], $stats['total']) }}</td>
                            </tr>
                        @endif

                        @if ($stats['unknown'] > 0)
                            <tr class="admin-dash-table__row admin-dash-table__row--separate">
                                <th scope="row" colspan="2" class="admin-dash-table__label">{{ __('admin.dashboard.registered_countries.unknown') }}</th>
                                <td class="admin-dash-table__meter-cell">
                                    <span class="admin-dash-plans__meter" aria-hidden="true">
                                        <span class="admin-dash-plans__meter-fill" style="width: {{ $this->share($stats['unknown'], $stats['total']) }}%; background-color: #94a3b8"></span>
                                    </span>
                                </td>
                                <td class="admin-dash-table__num">{{ $this->formatCount($stats['unknown']) }}</td>
                                <td class="admin-dash-table__num admin-dash-table__num--muted">{{ $this->formatShare($stats['unknown'], $stats['total']) }}</td>
                            </tr>
                        @endif
                    </tbody>
                </table>
            </div>

            <p class="admin-dash-caption">{{ __('admin.dashboard.registered_countries.note') }}</p>
        @endif
    </x-admin-dashboard.card>
</x-filament-widgets::widget>
