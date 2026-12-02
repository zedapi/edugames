<?php

namespace App\Filament\Resources\Payments\Pages;

use App\Filament\Resources\Payments\PaymentResource;
use App\Filament\Resources\Payments\Widgets\PaymentOverviewWidget;
use App\Filament\Resources\Payments\Widgets\PaymentProvidersWidget;
use App\Filament\Resources\Payments\Widgets\PaymentTimelineWidget;
use App\Filament\Resources\Payments\Widgets\TopPayersWidget;
use Filament\Pages\Concerns\ExposesTableToWidgets;
use Filament\Resources\Pages\ListRecords;

class ListPayments extends ListRecords
{
    use ExposesTableToWidgets;

    protected static string $resource = PaymentResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function getHeaderWidgets(): array
    {
        return [
            PaymentOverviewWidget::class,
            PaymentProvidersWidget::class,
            PaymentTimelineWidget::class,
            TopPayersWidget::class,
        ];
    }

    public function getHeaderWidgetsColumns(): int|array
    {
        return [
            'md' => 2,
            'xl' => 4,
        ];
    }
}
