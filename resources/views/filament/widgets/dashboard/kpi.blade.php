@php
    $cards = $this->getCards();
@endphp

<x-filament-widgets::widget class="admin-dash-widget admin-dash-widget--kpi">
    {{-- Scoped to the KPI values only, so a refresh does not re-announce the
         whole dashboard. --}}
    <div class="admin-dash-kpi-grid" aria-live="polite" aria-atomic="false">
        @foreach ($cards as $card)
            <article class="admin-dash-card admin-dash-card--kpi" aria-labelledby="kpi-{{ $card['key'] }}-label">
                <span class="admin-dash-kpi__icon admin-dash-kpi__icon--{{ $card['accent'] }}" aria-hidden="true">
                    <x-filament::icon :icon="$card['icon']" class="admin-dash-kpi__icon-glyph" />
                </span>

                <p id="kpi-{{ $card['key'] }}-label" class="admin-dash-kpi__label">{{ $card['label'] }}</p>

                @if ($card['value'] === null)
                    <p class="admin-dash-kpi__value admin-dash-kpi__value--unavailable">
                        {{ __('admin.dashboard.states.unavailable_short') }}
                    </p>
                    <p class="admin-dash-kpi__secondary">{{ __('admin.dashboard.states.error') }}</p>
                @else
                    <p class="admin-dash-kpi__value">{{ $card['value'] }}</p>

                    @if (filled($card['secondary']))
                        <p class="admin-dash-kpi__secondary">{{ $card['secondary'] }}</p>
                    @endif
                @endif
            </article>
        @endforeach
    </div>
</x-filament-widgets::widget>
