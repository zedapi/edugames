<?php

namespace App\Filament\Resources\Subscriptions\Pages;

use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Filament\Resources\Subscriptions\Tables\SubscriptionsTable;
use App\Services\Billing\FreeSubscriptionService;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListSubscriptions extends ListRecords
{
    public const TAB_SUBSCRIPTIONS = 'subscriptions';

    public const TAB_PAYMENTS = 'payments';

    public const TAB_FREE = 'free';

    public const TAB_ALL = 'all';

    protected static string $resource = SubscriptionResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }

    public function getTabs(): array
    {
        return [
            self::TAB_SUBSCRIPTIONS => Tab::make(__('admin.subscriptions.tabs.subscriptions'))
                ->icon('heroicon-o-sparkles')
                ->modifyQueryUsing(fn (Builder $query): Builder => self::excludingFreePlan($query))
                ->badge(fn (): int => self::excludingFreePlan(SubscriptionResource::getEloquentQuery())->count()),
            self::TAB_PAYMENTS => Tab::make(__('admin.subscriptions.tabs.payments'))
                ->icon('heroicon-o-banknotes')
                ->modifyQueryUsing(fn (Builder $query): Builder => self::bought($query))
                ->badge(fn (): int => self::bought(SubscriptionResource::getEloquentQuery())->count()),
            self::TAB_FREE => Tab::make(__('admin.subscriptions.tabs.free'))
                ->icon('heroicon-o-gift')
                ->modifyQueryUsing(fn (Builder $query): Builder => self::onFreePlan($query)),
            self::TAB_ALL => Tab::make(__('admin.subscriptions.tabs.all'))
                ->icon('heroicon-o-queue-list'),
        ];
    }

    public function getDefaultActiveTab(): string
    {
        return self::TAB_SUBSCRIPTIONS;
    }

    private static function excludingFreePlan(Builder $query): Builder
    {
        return $query->whereHas('plan', fn (Builder $plan): Builder => $plan->where('code', '!=', FreeSubscriptionService::PLAN_CODE));
    }

    private static function onFreePlan(Builder $query): Builder
    {
        return $query->whereHas('plan', fn (Builder $plan): Builder => $plan->where('code', FreeSubscriptionService::PLAN_CODE));
    }

    private static function bought(Builder $query): Builder
    {
        return SubscriptionsTable::purchased($query);
    }
}
