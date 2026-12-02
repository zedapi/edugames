@php
    $funnel = $this->getFunnel();
    $steps = $this->getSteps();
    $pricingReach = $this->getPricingReach();
    $rejections = $this->getRejections();
    $countedSince = $this->getCountedSince();
    $countedNote = $countedSince === null
        ? __('admin.dashboard.funnel.signals_not_counted')
        : __('admin.dashboard.funnel.signals_counted_since', ['date' => $countedSince]);
@endphp

<x-filament-widgets::widget class="admin-dash-widget">
    <x-admin-dashboard.card
        id="dash-funnel"
        accent="violet"
        icon="heroicon-o-funnel"
        :title="__('admin.dashboard.funnel.title')"
        :description="__('admin.dashboard.funnel.description')"
    >
        @if ($this->hasAnalyticsError || $funnel === null)
            <x-admin-dashboard.state
                variant="error"
                :message="__('admin.dashboard.states.error')"
            />
        @elseif ($funnel['entered'] === 0)
            <x-admin-dashboard.state
                variant="empty"
                :message="__('admin.dashboard.funnel.empty')"
            />
        @else
            <ol class="admin-dash-funnel">
                @foreach ($steps as $index => $step)
                    <li class="admin-dash-funnel__step">
                        <div class="admin-dash-funnel__head">
                            <span class="admin-dash-funnel__label">
                                <span class="admin-dash-funnel__index" aria-hidden="true">{{ $index + 1 }}</span>
                                {{ $step['label'] }}
                            </span>
                            <span class="admin-dash-funnel__value">{{ $this->formatCount($step['users']) }}</span>
                        </div>

                        <span class="admin-dash-funnel__meter" aria-hidden="true">
                            <span
                                class="admin-dash-funnel__meter-fill"
                                style="width: {{ max($step['share'], 0.6) }}%; background-color: {{ $step['color'] }}"
                            ></span>
                        </span>

                        <p class="admin-dash-funnel__meta">
                            {{ __('admin.dashboard.funnel.of_entered', ['share' => $step['share']]) }}

                            @if ($index > 0)
                                <span class="admin-dash-funnel__step-share">
                                    {{ __('admin.dashboard.funnel.of_previous', ['share' => $step['step_share']]) }}
                                </span>
                            @endif
                        </p>
                    </li>
                @endforeach
            </ol>

            <p class="admin-dash-caption">
                {{ __('admin.dashboard.funnel.caption', ['days' => $funnel['days']]) }}
            </p>

            <x-admin-dashboard.chart-fallback
                :caption="__('admin.dashboard.funnel.table_caption')"
                :label-heading="__('admin.dashboard.funnel.table_step')"
                :value-heading="__('admin.dashboard.funnel.table_users')"
                :labels="array_column($steps, 'label')"
                :values="array_map(fn ($v) => $this->formatCount($v), array_column($steps, 'users'))"
            />
        @endif

        @if (! $this->hasAnalyticsError && $funnel !== null)
            <section class="admin-dash-trend">
                <h3 class="admin-dash-trend__title">{{ __('admin.dashboard.funnel.pricing_title', ['days' => $funnel['days']]) }}</h3>
                <p class="admin-dash-funnel__meta">{{ $countedNote }}</p>
                <ul class="admin-dash-funnel">
                    <li class="admin-dash-funnel__head">
                        <span class="admin-dash-funnel__label">{{ __('admin.dashboard.funnel.pricing_members') }}</span>
                        <span class="admin-dash-funnel__value">{{ $this->formatCount($pricingReach['members']) }}</span>
                    </li>
                    <li class="admin-dash-funnel__head">
                        <span class="admin-dash-funnel__label">{{ __('admin.dashboard.funnel.pricing_guest_views') }}</span>
                        <span class="admin-dash-funnel__value">{{ $this->formatCount($pricingReach['guest_views']) }}</span>
                    </li>
                </ul>
            </section>

            <section class="admin-dash-trend">
                <h3 class="admin-dash-trend__title">{{ __('admin.dashboard.funnel.rejections_title', ['days' => $funnel['days']]) }}</h3>
                @if ($rejections === [])
                    <p class="admin-dash-funnel__meta">{{ $countedSince === null ? $countedNote : __('admin.dashboard.funnel.rejections_empty', ['date' => $countedSince]) }}</p>
                @else
                    <ul class="admin-dash-funnel">
                        @foreach ($rejections as $rejection)
                            <li class="admin-dash-funnel__head">
                                <span class="admin-dash-funnel__label">{{ $rejection['label'] }}</span>
                                <span class="admin-dash-funnel__value">{{ $this->formatCount($rejection['total']) }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @endif
    </x-admin-dashboard.card>
</x-filament-widgets::widget>
