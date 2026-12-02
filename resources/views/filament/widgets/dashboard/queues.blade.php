@php
    $queues = $this->getQueues();
@endphp

<x-filament-widgets::widget class="admin-dash-widget">
    <x-admin-dashboard.card
        id="dash-queues"
        accent="amber"
        icon="heroicon-o-inbox-stack"
        :title="__('admin.dashboard.queues.title')"
        :description="__('admin.dashboard.queues.description')"
    >
        @if ($this->hasAnalyticsError || $queues === [])
            <x-admin-dashboard.state
                variant="error"
                :message="__('admin.dashboard.states.error')"
            />
        @else
            <ul class="admin-dash-queues" aria-live="polite" aria-atomic="true">
                @foreach ($queues as $queue)
                    <li class="admin-dash-queues__item admin-dash-queues__item--{{ $queue['tone'] }}">
                        <span class="admin-dash-queues__icon" aria-hidden="true">
                            <x-filament::icon :icon="$queue['icon']" class="admin-dash-queues__icon-glyph" />
                        </span>

                        <span class="admin-dash-queues__text">
                            <span class="admin-dash-queues__label">{{ $queue['label'] }}</span>

                            {{-- Tone is also stated in words, so colour is never
                                 the only signal that a queue is overdue. --}}
                            <span class="admin-dash-queues__meta">
                                @if ($queue['count'] === 0)
                                    {{ __('admin.dashboard.queues.clear') }}
                                @elseif ($queue['oldest_days'] !== null)
                                    {{ __('admin.dashboard.queues.oldest', ['days' => $queue['oldest_days']]) }}
                                @endif
                            </span>
                        </span>

                        <span class="admin-dash-queues__value">{{ $this->formatCount($queue['count']) }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-admin-dashboard.card>
</x-filament-widgets::widget>
