@php
    $content = $this->getContent();
    $rows = $this->getRows();
@endphp

<x-filament-widgets::widget class="admin-dash-widget">
    <x-admin-dashboard.card
        id="dash-content"
        accent="amber"
        icon="heroicon-o-rectangle-group"
        :title="__('admin.dashboard.content.title')"
        :description="__('admin.dashboard.content.description')"
    >
        @if ($this->hasAnalyticsError || $content === null)
            <x-admin-dashboard.state
                variant="error"
                :message="__('admin.dashboard.states.error')"
            />
        @elseif ($content['sets'] === 0 && $content['quiz_sets'] === 0)
            <x-admin-dashboard.state
                variant="empty"
                :message="__('admin.dashboard.content.empty')"
            />
        @else
            <div class="admin-dash-summary admin-dash-summary--2">
                <div class="admin-dash-summary__item">
                    <p class="admin-dash-summary__label">{{ __('admin.dashboard.content.questions') }}</p>
                    <p class="admin-dash-summary__value">{{ $this->formatCount($content['questions']) }}</p>
                </div>
                <div class="admin-dash-summary__item">
                    <p class="admin-dash-summary__label">{{ __('admin.dashboard.content.sets') }}</p>
                    <p class="admin-dash-summary__value">{{ $this->formatCount($content['sets']) }}</p>
                </div>
            </div>

            <table class="admin-dash-table">
                <caption class="admin-dash-table__caption">{{ __('admin.dashboard.content.table_caption') }}</caption>
                <thead>
                    <tr>
                        <th scope="col" colspan="2" class="admin-dash-table__th">
                            {{ __('admin.dashboard.content.table_game') }}
                        </th>
                        <th scope="col" class="admin-dash-table__th admin-dash-table__th--meter">
                            <span class="admin-dash-sr-only">{{ __('admin.dashboard.content.table_share') }}</span>
                        </th>
                        <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">
                            {{ __('admin.dashboard.content.questions') }}
                        </th>
                        <th scope="col" class="admin-dash-table__th admin-dash-table__th--num">
                            {{ __('admin.dashboard.content.sets') }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr class="admin-dash-table__row">
                            <td class="admin-dash-table__swatch-cell">
                                <span class="admin-dash-plans__swatch" style="background-color: {{ $row['color'] }}" aria-hidden="true"></span>
                            </td>
                            <th scope="row" class="admin-dash-table__label">{{ $row['label'] }}</th>
                            <td class="admin-dash-table__meter-cell">
                                <span class="admin-dash-plans__meter" aria-hidden="true">
                                    <span class="admin-dash-plans__meter-fill" style="width: {{ $row['share'] }}%; background-color: {{ $row['color'] }}"></span>
                                </span>
                            </td>
                            <td class="admin-dash-table__num">{{ $this->formatCount($row['questions']) }}</td>
                            <td class="admin-dash-table__num admin-dash-table__num--muted">{{ $this->formatCount($row['sets']) }}</td>
                        </tr>
                    @endforeach

                    {{-- The online quiz is a separate product with its own tables;
                         its counts are shown, never added to the game totals. --}}
                    <tr class="admin-dash-table__row admin-dash-table__row--separate">
                        <td class="admin-dash-table__swatch-cell">
                            <span class="admin-dash-plans__swatch" style="background-color: #94a3b8" aria-hidden="true"></span>
                        </td>
                        <th scope="row" class="admin-dash-table__label">{{ __('admin.dashboard.content.quiz') }}</th>
                        <td class="admin-dash-table__meter-cell"></td>
                        <td class="admin-dash-table__num">{{ $this->formatCount($content['quiz_questions']) }}</td>
                        <td class="admin-dash-table__num admin-dash-table__num--muted">{{ $this->formatCount($content['quiz_sets']) }}</td>
                    </tr>
                </tbody>
            </table>
        @endif
    </x-admin-dashboard.card>
</x-filament-widgets::widget>
