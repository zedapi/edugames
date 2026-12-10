@php
    $activity = $this->getActivity();
    $ranges = $this->getRangeOptions();
    $table = $activity['table'] ?? null;
    $guests = $activity['guests'] ?? null;
    $guestsShown = (bool) ($table['guests_shown'] ?? false);
    $guestsListed = $guests !== null && $guests['shown'];
    $figure = ['all' => 'combined', 'users' => 'users', 'guests' => 'guests'][$table['audience'] ?? 'users'];
    $hasData = $activity !== null && ($activity['has_data'] || ($guestsListed && $guests['has_data']));
    $available = $activity !== null && ($activity['available'] || $guestsShown);
    $playsShown = (bool) ($table['plays_shown'] ?? false);
    $summaryColumns = 2 + ($guestsListed ? 1 : 0) + 1;
@endphp

<x-filament-widgets::widget class="admin-dash-widget">
    <x-admin-dashboard.card
        id="dash-country-activity"
        accent="blue"
        icon="heroicon-o-globe-alt"
        :title="$guestsShown ? __('admin.country_activity.titles_with_guests.'.$this->range) : $this->getTitle()"
        :description="__($guestsShown ? 'admin.country_activity.description_with_guests' : 'admin.country_activity.description')"
    >
        <x-slot:controls>
            <div class="admin-dash-segmented" role="group" aria-label="{{ __('admin.country_activity.range_group') }}">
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

        @if ($this->hasAnalyticsError || $activity === null)
            <x-admin-dashboard.state
                variant="error"
                :message="__('admin.dashboard.states.error')"
            />
        @elseif (! $hasData)
            <x-admin-dashboard.state
                variant="empty"
                :message="__('admin.country_activity.no_data')"
            />
        @else
            @if ($guestsShown)
                <div class="admin-dash-segmented admin-dash-segmented--audience" role="group" aria-label="{{ __('admin.country_activity.audience_group') }}">
                    @foreach ($this->getAudienceOptions() as $option)
                        <button
                            type="button"
                            class="admin-dash-segmented__btn"
                            aria-pressed="{{ $this->audience === $option['key'] ? 'true' : 'false' }}"
                            wire:click="setAudience('{{ $option['key'] }}')"
                            wire:loading.attr="disabled"
                            wire:target="setAudience"
                        >
                            {{ $option['label'] }}
                        </button>
                    @endforeach
                </div>
            @endif

            <div class="admin-dash-summary admin-dash-summary--{{ $summaryColumns }}" aria-live="polite" aria-atomic="true">
                <div class="admin-dash-summary__item">
                    <p class="admin-dash-summary__label">{{ __($this->range === '7d' ? 'admin.country_activity.total_7d' : 'admin.country_activity.total') }}</p>
                    <p class="admin-dash-summary__value">
                        {{ $activity['available'] ? $this->formatCount($activity['total']) : '—' }}
                    </p>
                </div>
                @if ($guestsListed)
                    <div class="admin-dash-summary__item" data-metric="guests">
                        <p class="admin-dash-summary__label">{{ __($this->range === '7d' ? 'admin.country_activity.guests_7d' : 'admin.country_activity.guests') }}</p>
                        <p class="admin-dash-summary__value">
                            {{ $guestsShown ? '≈ '.$this->formatCount($guests['total']) : '—' }}
                        </p>
                    </div>
                @endif
                <div class="admin-dash-summary__item">
                    <p class="admin-dash-summary__label">{{ __('admin.country_activity.countries') }}</p>
                    <p class="admin-dash-summary__value">
                        {{ $available ? $this->formatCount($table['countries']) : '—' }}
                    </p>
                </div>
                <div class="admin-dash-summary__item" data-metric="plays">
                    <p class="admin-dash-summary__label">{{ __($this->range === '7d' ? 'admin.country_activity.plays_7d' : 'admin.country_activity.plays') }}</p>
                    <p class="admin-dash-summary__value">
                        {{ $playsShown ? $this->formatCount($activity['plays']['total']) : '—' }}
                    </p>
                </div>
            </div>

            @if (! $available)
                <x-admin-dashboard.state
                    variant="error"
                    :message="__('admin.country_activity.unavailable')"
                />
            @elseif (($table['share_total'] ?? 0) === 0)
                <x-admin-dashboard.state
                    variant="empty"
                    :message="__('admin.country_activity.empty')"
                />
            @else
                <div>
                    <p id="dash-country-caption" class="admin-dash-table__caption">{{ __($guestsShown ? 'admin.country_activity.table_captions.'.$figure : 'admin.country_activity.table_caption') }}</p>

                    <div class="admin-dash-table-scroll" role="region" tabindex="0" aria-labelledby="dash-country-caption">
                        <table class="admin-dash-table" aria-labelledby="dash-country-caption">
                            <thead>
                                <tr>
                                    <th scope="col" class="admin-dash-table__th">{{ __('admin.country_activity.columns.country') }}</th>
                                    <th scope="col" class="admin-dash-table__th admin-dash-table__th--meter">
                                        <span class="admin-dash-sr-only">{{ __('admin.country_activity.columns.meter') }}</span>
                                    </th>
                                    <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">{{ __('admin.country_activity.columns.users') }}</th>
                                    @if ($guestsShown)
                                        <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">{{ __('admin.country_activity.columns.guests') }}</th>
                                        <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">{{ __('admin.country_activity.columns.combined') }}</th>
                                    @endif
                                    <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">{{ __('admin.country_activity.columns.share') }}</th>
                                    <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">{{ __('admin.country_activity.columns.plays') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($table['rows'] as $row)
                                    <tr class="admin-dash-table__row">
                                        <th scope="row" class="admin-dash-table__label">
                                            @php($label = $this->countryLabel($row['code']))
                                            @php($flag = $this->countryFlagUrl($row['code']))
                                            <span class="admin-country-cell">
                                                @if ($flag)
                                                    <img src="{{ $flag }}" alt="" loading="lazy" decoding="async" class="admin-country-cell__flag">
                                                @endif
                                                <span>{{ $label }}</span>
                                            </span>
                                            @if ($label !== $row['code'])
                                                <span class="admin-dash-table__sublabel">{{ $row['code'] }}</span>
                                            @endif
                                        </th>
                                        <td class="admin-dash-table__meter-cell">
                                            <span class="admin-dash-plans__meter" aria-hidden="true">
                                                <span class="admin-dash-plans__meter-fill" style="width: {{ $this->share($row[$figure], $table['share_total']) }}%; background-color: var(--admin-dash-blue)"></span>
                                            </span>
                                        </td>
                                        <td class="admin-dash-table__num">{{ $this->formatCount($row['users']) }}</td>
                                        @if ($guestsShown)
                                            <td class="admin-dash-table__num">≈ {{ $this->formatCount($row['guests']) }}</td>
                                            <td class="admin-dash-table__num">≈ {{ $this->formatCount($row['combined']) }}</td>
                                        @endif
                                        <td class="admin-dash-table__num admin-dash-table__num--muted">{{ $figure === 'users' ? '' : '≈ ' }}{{ $this->formatShare($row[$figure], $table['share_total']) }}</td>
                                        <td class="admin-dash-table__num" data-column="plays">{{ $playsShown ? $this->formatCount($row['plays']) : '—' }}</td>
                                    </tr>
                                @endforeach

                                @foreach (['others' => __('admin.country_activity.others'), 'unknown' => __('admin.country_activity.unknown')] as $bucket => $label)
                                    @if ($table[$bucket][$figure] > 0 || $table[$bucket]['plays'] > 0)
                                        <tr class="admin-dash-table__row admin-dash-table__row--separate" data-bucket="{{ $bucket }}">
                                            <th scope="row" class="admin-dash-table__label">{{ $label }}</th>
                                            <td class="admin-dash-table__meter-cell">
                                                <span class="admin-dash-plans__meter" aria-hidden="true">
                                                    <span class="admin-dash-plans__meter-fill" style="width: {{ $this->share($table[$bucket][$figure], $table['share_total']) }}%; background-color: #94a3b8"></span>
                                                </span>
                                            </td>
                                            <td class="admin-dash-table__num">{{ $this->formatCount($table[$bucket]['users']) }}</td>
                                            @if ($guestsShown)
                                                <td class="admin-dash-table__num">≈ {{ $this->formatCount($table[$bucket]['guests']) }}</td>
                                                <td class="admin-dash-table__num">≈ {{ $this->formatCount($table[$bucket]['combined']) }}</td>
                                            @endif
                                            <td class="admin-dash-table__num admin-dash-table__num--muted">{{ $figure === 'users' ? '' : '≈ ' }}{{ $this->formatShare($table[$bucket][$figure], $table['share_total']) }}</td>
                                            <td class="admin-dash-table__num" data-column="plays">{{ $playsShown ? $this->formatCount($table[$bucket]['plays']) : '—' }}</td>
                                        </tr>
                                    @endif
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif

            <p class="admin-dash-caption">
                @if ($activity['as_of'] !== null)
                    <x-admin-dashboard.caption-note>
                        {{ __('admin.country_activity.as_of', ['time' => $this->formatAsOf($activity['as_of'])]) }}
                    </x-admin-dashboard.caption-note>
                @endif

                @if ($activity['unavailable_days'] > 0 && $activity['available'])
                    <x-admin-dashboard.caption-note icon="warning" stale>{{ __('admin.country_activity.incomplete') }}</x-admin-dashboard.caption-note>
                @endif

                @if ($activity['starts_at_since'])
                    <x-admin-dashboard.caption-note>
                        {{ __('admin.country_activity.since', ['date' => $this->formatDate($activity['since'])]) }}
                    </x-admin-dashboard.caption-note>
                @endif

                @if ($guestsListed && ! $guests['enabled'])
                    <x-admin-dashboard.caption-note icon="warning" stale>{{ __('admin.country_activity.guests_paused') }}</x-admin-dashboard.caption-note>
                @endif

                @if ($guestsListed && $guests['starts_at_since'])
                    <x-admin-dashboard.caption-note>
                        {{ __('admin.country_activity.guests_since', ['date' => $this->formatDate($guests['since'])]) }}
                    </x-admin-dashboard.caption-note>
                @endif

                @if ($guestsListed && $guests['unavailable_days'] > 0 && $guests['available'])
                    <x-admin-dashboard.caption-note icon="warning" stale>{{ __('admin.country_activity.guests_incomplete') }}</x-admin-dashboard.caption-note>
                @endif

                <span class="admin-dash-caption__note">{{ __('admin.country_activity.caption') }}</span>

                @if ($playsShown)
                    @if ($activity['plays']['unavailable_days'] > 0)
                        <x-admin-dashboard.caption-note icon="warning" stale>{{ __('admin.country_activity.plays_incomplete') }}</x-admin-dashboard.caption-note>
                    @endif

                    <span class="admin-dash-caption__note">{{ __('admin.country_activity.plays_caption') }}</span>
                @else
                    <x-admin-dashboard.caption-note icon="warning" stale>{{ __('admin.country_activity.plays_unavailable') }}</x-admin-dashboard.caption-note>
                @endif

                @if ($guestsListed)
                    <span class="admin-dash-caption__note">{{ __('admin.country_activity.guests_caption') }}</span>
                @endif
            </p>
        @endif
    </x-admin-dashboard.card>
</x-filament-widgets::widget>
