<?php

namespace App\Filament\Resources\PaymentEvents;

use App\Filament\Resources\PaymentEvents\Pages\ListPaymentEvents;
use App\Filament\Resources\PaymentEvents\Tables\PaymentEventsTable;
use App\Models\PaymentEvent;
use App\Models\User;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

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
        $query = parent::getEloquentQuery()->with('provider');
        $actor = Auth::guard('admin')->user() ?? Auth::user();

        if ($actor instanceof User && ! $actor->isSuperAdmin()) {
            $query->whereDoesntHave('user', fn (Builder $userQuery) => $userQuery
                ->withTrashed()
                ->permission(config('admin.permissions.admin_access')));
        }

        return $query;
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
