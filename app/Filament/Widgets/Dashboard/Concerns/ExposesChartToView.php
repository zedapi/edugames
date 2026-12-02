<?php

namespace App\Filament\Widgets\Dashboard\Concerns;

use Filament\Support\RawJs;

/**
 * ChartWidget keeps its data, options and type protected. The shared chart
 * partial receives the widget as a prop rather than as $this, so it needs a
 * public read surface.
 */
trait ExposesChartToView
{
    /**
     * @return array<string, mixed>
     */
    public function chartData(): array
    {
        return $this->getCachedData();
    }

    public function chartOptions(): array|RawJs|null
    {
        return $this->getOptions();
    }

    public function chartType(): string
    {
        return $this->getType();
    }
}
