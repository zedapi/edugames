<?php

namespace App\Filament\Resources\Subscriptions;

use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Filament\Resources\Subscriptions\Tables\SubscriptionsTable;
use App\Models\Subscription;
use App\Models\User;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * The panel-wide read surface over subscriptions. It answers questions across accounts
 * — which renew this week, which the provider is ending, which lapsed. Its one write is the
 * provider cancellation, which also reaches closed accounts; every other mutation stays on
 * the user's own record, in {@see \App\Filament\Resources\Users\RelationManagers\SubscriptionsRelationManager}.
 */
class SubscriptionResource extends Resource
{
    protected static ?string $model = Subscription::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPath;

    protected static ?int $navigationSort = 20;

    public static function table(Table $table): Table
    {
        return SubscriptionsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSubscriptions::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with(['user', 'plan']);
        $actor = Auth::guard('admin')->user() ?? Auth::user();

        // Mirrors PaymentResource: a non-superadmin never reads another administrator's
        // billing state, and a subscription whose owner is gone is not shown to anyone.
        if ($actor instanceof User && ! $actor->isSuperAdmin()) {
            $query->whereHas('user', fn (Builder $owner): Builder => $owner
                ->withTrashed()
                ->withoutPermission(config('admin.permissions.admin_access')));
        }

        return $query;
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.navigation.subscriptions');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.navigation.subscriptions');
    }

    public static function getModelLabel(): string
    {
        return __('admin.navigation.subscription');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.billing');
    }
}
