@php($stats = $this->getStats())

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
            <p class="admin-dash-caption">{{ __('admin.dashboard.guest_experiment.hint') }}</p>
            <div class="admin-dash-table-scroll" role="region" tabindex="0" aria-label="{{ __('admin.dashboard.guest_experiment.table_label') }}">
                <table class="admin-dash-table">
                    <thead>
                        <tr>
                            <th scope="col" class="admin-dash-table__th">{{ __('admin.dashboard.guest_experiment.date') }}</th>
                            <th scope="col" class="admin-dash-table__th">{{ __('admin.dashboard.guest_experiment.arm') }}</th>
                            <th scope="col" class="admin-dash-table__th">{{ __('admin.dashboard.guest_experiment.guests') }}</th>
                            <th scope="col" class="admin-dash-table__th">{{ __('admin.dashboard.guest_experiment.exposed') }}</th>
                            <th scope="col" class="admin-dash-table__th">{{ __('admin.dashboard.guest_experiment.page_views') }}</th>
                            <th scope="col" class="admin-dash-table__th">{{ __('admin.dashboard.guest_experiment.rounds') }}</th>
                            <th scope="col" class="admin-dash-table__th">{{ __('admin.dashboard.guest_experiment.rounds_per_guest') }}</th>
                            <th scope="col" class="admin-dash-table__th">{{ __('admin.dashboard.guest_experiment.limit_reached') }}</th>
                            <th scope="col" class="admin-dash-table__th">{{ __('admin.dashboard.guest_experiment.refusals') }}</th>
                            <th scope="col" class="admin-dash-table__th">{{ __('admin.dashboard.guest_experiment.modal_delivered') }}</th>
                            <th scope="col" class="admin-dash-table__th">{{ __('admin.dashboard.guest_experiment.gate_google') }}</th>
                            <th scope="col" class="admin-dash-table__th">{{ __('admin.dashboard.guest_experiment.gate_register') }}</th>
                            <th scope="col" class="admin-dash-table__th">{{ __('admin.dashboard.guest_experiment.gate_login') }}</th>
                            <th scope="col" class="admin-dash-table__th">{{ __('admin.dashboard.guest_experiment.registrations') }}</th>
                            <th scope="col" class="admin-dash-table__th">{{ __('admin.dashboard.guest_experiment.registrations_per_exposed') }}</th>
                            <th scope="col" class="admin-dash-table__th">{{ __('admin.dashboard.guest_experiment.return_rate') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach (array_slice($stats['days'], 0, 14) as $day)
                            @foreach ($day['rows'] as $row)
                                <tr>
                                    <td class="admin-dash-table__td">{{ $row['date'] }}</td>
                                    <td class="admin-dash-table__td">{{ $row['variant'] }}</td>
                                    <td class="admin-dash-table__td">{{ $this->formatCount($row['guests']) }}</td>
                                    <td class="admin-dash-table__td">{{ $this->formatCount($row['exposed']) }}</td>
                                    <td class="admin-dash-table__td">{{ $this->formatCount($row['page_views']) }}</td>
                                    <td class="admin-dash-table__td">{{ $this->formatCount($row['round_starts']) }}</td>
                                    <td class="admin-dash-table__td">{{ $row['rounds_per_guest'] === null ? '—' : number_format($row['rounds_per_guest'], 2, '.', '') }}</td>
                                    <td class="admin-dash-table__td">{{ $this->formatCount($row['limit_reached']) }}</td>
                                    <td class="admin-dash-table__td">{{ $this->formatCount($row['refusals']) }}</td>
                                    <td class="admin-dash-table__td">{{ $this->formatCount($row['modal_delivered']) }}</td>
                                    <td class="admin-dash-table__td">{{ $this->formatCount($row['gate_clicks_google']) }}</td>
                                    <td class="admin-dash-table__td">{{ $this->formatCount($row['gate_clicks_register']) }}</td>
                                    <td class="admin-dash-table__td">{{ $this->formatCount($row['gate_clicks_login']) }}</td>
                                    <td class="admin-dash-table__td">{{ $this->formatCount($row['registrations']) }}</td>
                                    <td class="admin-dash-table__td">{{ $this->formatPercent($row['registrations_per_exposed']) }}</td>
                                    <td class="admin-dash-table__td">{{ $row['returned_next_day'] === null ? '—' : $this->formatPercent($row['returned_next_day'] / max(1, $row['guests'])) }}</td>
                                </tr>
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="admin-dash-caption">{{ __('admin.dashboard.guest_experiment.cumulative') }}</p>
            <ul class="admin-dash-list">
                @foreach ($stats['cumulative'] as $row)
                    <li>
                        {{ $row['variant'] }}:
                        {{ $this->formatCount($row['cumulative_guests']) }} {{ __('admin.dashboard.guest_experiment.guests') }},
                        {{ $this->formatCount($row['cumulative_exposed']) }} {{ __('admin.dashboard.guest_experiment.exposed') }},
                        {{ $this->formatCount($row['page_views']) }} {{ __('admin.dashboard.guest_experiment.page_views') }},
                        {{ $this->formatCount($row['round_starts']) }} {{ __('admin.dashboard.guest_experiment.rounds') }},
                        {{ $row['rounds_per_guest'] === null ? '—' : number_format($row['rounds_per_guest'], 2, '.', '') }} {{ __('admin.dashboard.guest_experiment.rounds_per_guest') }},
                        {{ $this->formatCount($row['limit_reached']) }} {{ __('admin.dashboard.guest_experiment.limit_reached') }},
                        {{ $this->formatCount($row['refusals']) }} {{ __('admin.dashboard.guest_experiment.refusals') }},
                        {{ $this->formatCount($row['modal_delivered']) }} {{ __('admin.dashboard.guest_experiment.modal_delivered') }},
                        {{ $this->formatCount($row['gate_clicks_google']) }}/{{ $this->formatCount($row['gate_clicks_register']) }}/{{ $this->formatCount($row['gate_clicks_login']) }} {{ __('admin.dashboard.guest_experiment.gate_clicks') }},
                        {{ $this->formatCount($row['registrations']) }} {{ __('admin.dashboard.guest_experiment.registrations') }},
                        {{ $this->formatPercent($row['registrations_per_exposed']) }} {{ __('admin.dashboard.guest_experiment.registrations_per_exposed') }}
                    </li>
                @endforeach
            </ul>
            <p class="admin-dash-caption">{{ __('admin.dashboard.guest_experiment.significance') }}</p>
            <ul class="admin-dash-list">
                @foreach ($stats['tests'] as $variant => $test)
                    <li>{{ $variant }}: {{ $this->formatPercent($test['rate']) }}, p={{ $this->formatPValue($test['p_value']) }}, {{ __('admin.dashboard.guest_experiment.threshold') }} {{ $this->formatPercent($test['threshold']) }}</li>
                @endforeach
            </ul>
        @endif
    </x-admin-dashboard.card>
</x-filament-widgets::widget>
