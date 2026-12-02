<?php

namespace App\Filament\Resources\PaymentEvents;

use App\Filament\Resources\PaymentEvents\Pages\ListPaymentEvents;
use App\Filament\Resources\PaymentEvents\Tables\PaymentEventsTable;
use App\Models\PaymentEvent;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class PaymentEventResource extends Resource
{
    protected static ?string $model = PaymentEvent::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedExclamationTriangle;

    protected static ?int $navigationSort = 50;

    public static function table(Table $table): Table
    {
        return PaymentEventsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPaymentEvents::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('provider');
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.navigation.payment_events');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.navigation.payment_events');
    }

    public static function getModelLabel(): string
    {
        return __('admin.navigation.payment_event');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.system');
    }
}
