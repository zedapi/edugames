<?php

namespace App\Filament\Resources\Payments;

use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Filament\Resources\Payments\Tables\PaymentsTable;
use App\Models\Payment;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class PaymentResource extends Resource
{
    protected static ?string $model = Payment::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?int $navigationSort = 10;

    public static function table(Table $table): Table
    {
        return PaymentsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPayments::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with(['intent', 'plan', 'subscription', 'provider', 'user', 'transactions']);
        $actor = Auth::guard('admin')->user() ?? Auth::user();

        if ($actor instanceof \App\Models\User && ! $actor->isSuperAdmin()) {
            $query->whereHas('user', fn (Builder $userQuery) => $userQuery
                ->withTrashed()
                ->withoutPermission(config('admin.permissions.admin_access')));
        }

        return $query;
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.navigation.payments');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.navigation.payments');
    }

    public static function getModelLabel(): string
    {
        return __('admin.navigation.payment');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.billing');
    }
}
