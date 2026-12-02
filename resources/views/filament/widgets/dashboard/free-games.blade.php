@php
    $stats = $this->getStats();
    $games = $this->getGameOptions();
    $ranges = $this->getRangeOptions();
@endphp

<x-filament-widgets::widget class="admin-dash-widget">
    <x-admin-dashboard.card
        id="dash-free-games"
        accent="green"
        icon="heroicon-o-puzzle-piece"
        :title="__('admin.dashboard.games.title')"
        :description="__('admin.dashboard.games.description')"
    >
        <x-slot:controls>
            <div class="admin-dash-select">
                <label class="admin-dash-select__label" for="free-game-select">
                    {{ __('admin.dashboard.games.select_label') }}
                </label>
                <select
                    id="free-game-select"
                    class="admin-dash-select__input"
                    wire:change="setGame($event.target.value)"
                    wire:loading.attr="disabled"
                    wire:target="setGame"
                >
                    @foreach ($games as $game)
                        <option value="{{ $game['key'] }}" @selected($this->gameKey === $game['key'])>
                            {{ $game['label'] }}
                        </option>
                    @endforeach
                </select>
            </div>
        </x-slot:controls>

        @if ($this->hasAnalyticsError || $stats === null)
            <x-admin-dashboard.state
                variant="error"
                height="360px"
                :message="__('admin.dashboard.states.error')"
            />
        @else
            <div class="admin-dash-summary admin-dash-summary--4" aria-live="polite" aria-atomic="true">
                @foreach (['total', 'today', 'week', 'month'] as $window)
                    <div class="admin-dash-summary__item">
                        <p class="admin-dash-summary__label">{{ __('admin.dashboard.games.windows.'.$window) }}</p>
                        <p class="admin-dash-summary__value">{{ $this->formatCount($stats[$window]) }}</p>
                    </div>
                @endforeach
            </div>

            <div class="admin-dash-segmented" role="group" aria-label="{{ __('admin.dashboard.games.range_group') }}">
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

            @if ($stats['total'] === 0)
                <x-admin-dashboard.state
                    variant="empty"
                    height="360px"
                    :message="__('admin.dashboard.games.empty')"
                />
            @else
                <x-admin-dashboard.chart :widget="$this" height="360px" />
            @endif

            <p class="admin-dash-caption">
                @if ($stats['peak_label'] !== null && $stats['peak_value'] > 0)
                    <span class="admin-dash-caption__peak">
                        {{ __('admin.dashboard.games.peak', [
                            'label' => $stats['peak_label'],
                            'count' => $this->formatCount($stats['peak_value']),
                        ]) }}
                    </span>
                @endif

                @if ($stats['last_played_on'] !== null)
                    <span class="admin-dash-caption__note">
                        {{ __('admin.dashboard.games.last_played', [
                            'date' => $this->formatDate($stats['last_played_on']),
                        ]) }}
                    </span>
                @endif

                @if ($stats['persisted_through'] !== null)
                    <x-admin-dashboard.caption-note stale>
                        {{ __('admin.dashboard.games.persisted_through', [
                            'date' => $this->formatDate($stats['persisted_through']),
                        ]) }}
                    </x-admin-dashboard.caption-note>
                @endif

                @if (! $stats['pending_available'])
                    <x-admin-dashboard.caption-note icon="warning" stale>
                        {{ __('admin.dashboard.games.live_unavailable') }}
                    </x-admin-dashboard.caption-note>
                @else
                    <x-admin-dashboard.caption-note stale>
                        {{ __('admin.dashboard.games.today_live') }}
                    </x-admin-dashboard.caption-note>

                    @if (count($stats['live_days']) > 1)
                        <x-admin-dashboard.caption-note stale>
                            {{ __('admin.dashboard.games.yesterday_live') }}
                        </x-admin-dashboard.caption-note>
                    @endif
                @endif
            </p>

            <x-admin-dashboard.chart-fallback
                :caption="__('admin.dashboard.games.table_caption')"
                :label-heading="__('admin.dashboard.games.table_bucket')"
                :value-heading="__('admin.dashboard.games.table_plays')"
                :labels="$stats['labels']"
                :values="array_map(fn ($value) => $this->formatCount($value), $stats['values'])"
            />
        @endif
    </x-admin-dashboard.card>
</x-filament-widgets::widget>
