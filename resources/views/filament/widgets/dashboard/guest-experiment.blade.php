@php
    $stats = $this->getStats();
    $variantLabels = [
        'control' => __('admin.dashboard.guest_experiment.arms.control'),
        'soft' => __('admin.dashboard.guest_experiment.arms.soft'),
        'hard' => __('admin.dashboard.guest_experiment.arms.hard'),
    ];
@endphp

<x-filament-widgets::widget class="admin-dash-widget">
    <x-admin-dashboard.card
        id="dash-guest-experiment"
        accent="violet"
        icon="heroicon-o-beaker"
        :title="__('admin.dashboard.guest_experiment.title')"
        :description="__('admin.dashboard.guest_experiment.description')"
    >
        @if ($this->hasAnalyticsError || $stats === null)
            <x-admin-dashboard.state variant="error" :message="__('admin.dashboard.states.error')" />
        @elseif ($stats['days'] === [])
            <x-admin-dashboard.state variant="empty" :message="__('admin.dashboard.guest_experiment.empty')" />
        @else
            <div class="admin-dash-callout admin-dash-callout--violet">
                <strong>{{ __('admin.dashboard.guest_experiment.experiment') }}:</strong> {{ $stats['experiment'] }}
                <span>{{ __('admin.dashboard.guest_experiment.hint') }}</span>
                @if ($stats['cutoverPending'])
                    <span>{{ __('admin.dashboard.guest_experiment.hint_before_cutover', ['date' => $stats['countingFrom']]) }}</span>
                @endif
            </div>

            <div class="admin-dash-experiment-summary" aria-label="{{ __('admin.dashboard.guest_experiment.summary_label') }}">
                @foreach ($stats['cumulative'] as $row)
                    <div class="admin-dash-experiment-summary__item">
                        <div class="admin-dash-experiment-summary__head">
                            <span class="admin-dash-experiment-summary__arm">{{ $variantLabels[$row['variant']] ?? $row['variant'] }}</span>
                            <span class="admin-dash-experiment-summary__code">{{ strtoupper($row['variant']) }}</span>
                        </div>
                        <div class="admin-dash-experiment-summary__metrics">
                            <div>
                                <span class="admin-dash-summary__label">{{ __('admin.dashboard.guest_experiment.guests') }}</span>
                                <strong>{{ $this->formatCount($row['cumulative_guests']) }}</strong>
                            </div>
                            <div>
                                <span class="admin-dash-summary__label">{{ __('admin.dashboard.guest_experiment.registrations') }}</span>
                                <strong>{{ $this->formatCount($row['registrations']) }}</strong>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>

            <div class="admin-dash-trend">
                <div class="admin-dash-trend__head">
                    <h3 class="admin-dash-trend__title">{{ __('admin.dashboard.guest_experiment.daily_title') }}</h3>
                    <span class="admin-dash-caption__note">{{ __('admin.dashboard.guest_experiment.daily_hint') }}</span>
                </div>

                <div class="admin-dash-table-scroll" role="region" tabindex="0" aria-label="{{ __('admin.dashboard.guest_experiment.table_label') }}">
                    <table class="admin-dash-table">
                        <caption class="admin-dash-table__caption">{{ __('admin.dashboard.guest_experiment.table_caption') }}</caption>
                        <thead>
                            <tr>
                                <th scope="col" class="admin-dash-table__th">{{ __('admin.dashboard.guest_experiment.date') }}</th>
                                <th scope="col" class="admin-dash-table__th">{{ __('admin.dashboard.guest_experiment.arm') }}</th>
                                <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">{{ __('admin.dashboard.guest_experiment.guests') }}</th>
                                <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">{{ __('admin.dashboard.guest_experiment.page_views') }}</th>
                                <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">{{ __('admin.dashboard.guest_experiment.rounds') }}</th>
                                <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">{{ __('admin.dashboard.guest_experiment.rounds_per_guest') }}</th>
                                <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">{{ __('admin.dashboard.guest_experiment.limit_reached') }}</th>
                                <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">{{ __('admin.dashboard.guest_experiment.registrations') }}</th>
                                <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">{{ __('admin.dashboard.guest_experiment.registrations_exposed') }}</th>
                                <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">{{ __('admin.dashboard.guest_experiment.return_rate') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach (array_slice($stats['days'], 0, 14) as $day)
                                @foreach ($day['rows'] as $row)
                                    <tr>
                                        <td class="admin-dash-table__td">{{ $row['date'] }}</td>
                                        <th scope="row" class="admin-dash-table__label">{{ $variantLabels[$row['variant']] ?? $row['variant'] }}</th>
                                        <td class="admin-dash-table__num">{{ $this->formatCount($row['guests']) }}</td>
                                        <td class="admin-dash-table__num">{{ $this->formatCount($row['page_views']) }}</td>
                                        <td class="admin-dash-table__num">{{ $this->formatCount($row['round_starts']) }}</td>
                                        <td class="admin-dash-table__num">{{ $row['rounds_per_guest'] === null ? '—' : number_format($row['rounds_per_guest'], 2, '.', '') }}</td>
                                        <td class="admin-dash-table__num">{{ $this->formatCount($row['limit_reached']) }}</td>
                                        <td class="admin-dash-table__num">{{ $this->formatCount($row['registrations']) }}</td>
                                        <td class="admin-dash-table__num">{{ $row['date'] < $stats['countingFrom'] ? '—' : $this->formatCount($row['registrations_exposed']) }}</td>
                                        <td class="admin-dash-table__num">{{ $this->formatPercent($row['return_rate']) }}</td>
                                    </tr>
                                @endforeach
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            <details class="admin-dash-details">
                <summary>{{ __('admin.dashboard.guest_experiment.details_title') }}</summary>
                <div class="admin-dash-details__body">
                    <div class="admin-dash-table-scroll" role="region" tabindex="0" aria-label="{{ __('admin.dashboard.guest_experiment.details_label') }}">
                        <table class="admin-dash-table">
                            <caption class="admin-dash-table__caption">{{ __('admin.dashboard.guest_experiment.cumulative', ['date' => $stats['countingFrom']]) }}</caption>
                            <thead>
                                <tr>
                                    <th scope="col" class="admin-dash-table__th">{{ __('admin.dashboard.guest_experiment.arm') }}</th>
                                    <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">{{ __('admin.dashboard.guest_experiment.exposed') }}</th>
                                    <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">{{ __('admin.dashboard.guest_experiment.registrations_exposed') }}</th>
                                    <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">{{ __('admin.dashboard.guest_experiment.modal_delivered') }}</th>
                                    <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">{{ __('admin.dashboard.guest_experiment.gate_clicks') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($stats['cumulative'] as $row)
                                    <tr>
                                        <th scope="row" class="admin-dash-table__label">{{ $variantLabels[$row['variant']] ?? $row['variant'] }}</th>
                                        <td class="admin-dash-table__num">{{ $this->formatCount($row['cumulative_exposed']) }}</td>
                                        <td class="admin-dash-table__num">{{ $this->formatCount($row['registrations_exposed']) }}</td>
                                        <td class="admin-dash-table__num">{{ $this->formatCount($row['modal_delivered']) }}</td>
                                        <td class="admin-dash-table__num">{{ $this->formatCount($row['gate_clicks_google']) }}/{{ $this->formatCount($row['gate_clicks_register']) }}/{{ $this->formatCount($row['gate_clicks_login']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </details>

            <div class="admin-dash-callout admin-dash-callout--neutral">
                <strong>{{ __('admin.dashboard.guest_experiment.comparison_unavailable') }}</strong>
                <small>{{ __('admin.dashboard.guest_experiment.comparison_reason', ['date' => $stats['countingFrom']]) }}</small>
            </div>
        @endif
    </x-admin-dashboard.card>
</x-filament-widgets::widget>
