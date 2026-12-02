@props([
    'widget',
    'height' => '300px',
])

@php
    use Filament\Support\Facades\FilamentAsset;
    use Filament\Widgets\View\Components\ChartWidgetComponent;
    use Illuminate\View\ComponentAttributeBag;

    $type = $widget->chartType();
    $data = $widget->chartData();

    // Chart.js fixes the chart type at construction, and the canvas lives
    // behind wire:ignore. Keying the wrapper on the type and the resolved
    // dataset makes Livewire replace the node so Alpine rebuilds the chart
    // whenever the actor changes a filter.
    $chartKey = md5($type.json_encode($data));
@endphp

<div class="admin-dash-chart" style="--admin-dash-chart-height: {{ $height }}" wire:key="{{ $chartKey }}">
    <div
        x-load
        x-load-src="{{ FilamentAsset::getAlpineComponentSrc('chart', 'filament/widgets') }}"
        wire:ignore
        data-chart-type="{{ $type }}"
        x-data="chart({
                    cachedData: @js($data),
                    options: @js($widget->chartOptions()),
                    type: @js($type),
                })"
        {{
            (new ComponentAttributeBag)
                ->color(ChartWidgetComponent::class, 'primary')
                ->class([
                    'fi-wi-chart-canvas-ctn',
                    'fi-wi-chart-canvas-ctn-no-aspect-ratio',
                    'admin-dash-chart__canvas',
                ])
        }}
    >
        <canvas x-ref="canvas" aria-hidden="true" style="width: 100%; max-height: {{ $height }}"></canvas>

        <span x-ref="backgroundColorElement" class="fi-wi-chart-bg-color"></span>
        <span x-ref="borderColorElement" class="fi-wi-chart-border-color"></span>
        <span x-ref="gridColorElement" class="fi-wi-chart-grid-color"></span>
        <span x-ref="textColorElement" class="fi-wi-chart-text-color"></span>
    </div>
</div>
