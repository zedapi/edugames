<?php

use App\Filament\Resources\Payments\Widgets\PaymentOverviewWidget;
use App\Filament\Resources\Payments\Widgets\PaymentProvidersWidget;
use App\Filament\Resources\Payments\Widgets\PaymentTimelineWidget;
use App\Filament\Resources\Withdrawals\Widgets\WithdrawalOverviewWidget;
use App\Filament\Resources\Withdrawals\Widgets\WithdrawalTimelineWidget;

/**
 * Filament's CanPoll trait defaults to '5s'. Every widget here runs uncached
 * SUM/COUNT aggregates over payments or withdrawals, so inheriting that default
 * re-runs them for every open admin tab three times a minute.
 */
it('never lets an uncached aggregate widget inherit the 5s polling default', function (string $widget): void {
    $property = new ReflectionProperty($widget, 'pollingInterval');

    expect($property->getDefaultValue())->toBeNull();
})->with([
    PaymentOverviewWidget::class,
    PaymentProvidersWidget::class,
    PaymentTimelineWidget::class,
    WithdrawalOverviewWidget::class,
    WithdrawalTimelineWidget::class,
]);
