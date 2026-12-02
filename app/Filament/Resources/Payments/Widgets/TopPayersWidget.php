<?php

namespace App\Filament\Resources\Payments\Widgets;

use App\Filament\Resources\Users\UserResource;
use App\Filament\Widgets\Dashboard\Concerns\InteractsWithDashboardAnalytics;
use App\Models\User;
use App\Support\Money;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

class TopPayersWidget extends TableWidget
{
    use InteractsWithDashboardAnalytics;

    protected static ?int $sort = 4;

    /**
     * Full width: five columns plus a row action do not fit a half-width card
     * without the amounts wrapping.
     */
    protected int|string|array $columnSpan = 'full';

    protected ?string $resolvedCurrency = null;

    /**
     * Naming a payer requires seeing both the payment and the identity behind
     * it, so this widget needs both permissions. Either one alone would leak
     * across a boundary the panel otherwise keeps: payment volume to an actor
     * with no user access, or user identities to an actor with no payment
     * access.
     */
    public static function canView(): bool
    {
        return static::canViewFinancialMetrics() && static::canViewUserMetrics();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->payersQuery())
            ->heading(__('admin.dashboard.payers.title'))
            ->description(__('admin.dashboard.payers.description'))
            ->columns([
                TextColumn::make('name')
                    ->label(__('admin.dashboard.payers.user'))
                    ->icon('heroicon-o-user-circle')
                    ->description(fn (User $record): ?string => $record->email)
                    ->wrap(),
                TextColumn::make('payments_count')
                    ->label(__('admin.dashboard.payers.payments'))
                    ->formatStateUsing(fn (mixed $state): string => number_format((int) $state, 0, '.', ' '))
                    ->weight('bold')
                    ->alignEnd(),
                TextColumn::make('total_minor')
                    ->label(__('admin.dashboard.payers.total'))
                    ->formatStateUsing(fn (mixed $state): string => Money::format((int) $state, $this->currency()))
                    ->alignEnd(),
                TextColumn::make('last_paid_at')
                    ->label(__('admin.dashboard.payers.last_payment'))
                    ->dateTime('d.m.Y')
                    ->placeholder('-')
                    ->alignEnd(),
            ])
            ->recordActions([
                ViewAction::make()
                    ->iconButton()
                    ->authorize(fn (User $record): bool => Gate::allows('view', $record))
                    ->url(fn (User $record): string => UserResource::getUrl('view', ['record' => $record])),
            ])
            ->toolbarActions([])
            ->paginated(false)
            ->striped()
            ->stackedOnMobile()
            ->emptyStateHeading(__('admin.dashboard.payers.empty'))
            ->emptyStateIcon('heroicon-o-banknotes');
    }

    /**
     * The widget renders even when the actor is gone or the aggregate fails, so
     * both paths degrade to an empty table rather than a 500.
     */
    protected function payersQuery(): Builder
    {
        $actor = static::dashboardActor();

        if ($actor === null) {
            return User::query()->whereRaw('1 = 0');
        }

        $query = $this->resolveMetric(
            fn (): Builder => $this->analytics()->topPayersQuery($this->currency()),
        );

        return $query ?? User::query()->whereRaw('1 = 0');
    }

    /**
     * Memoised: the amount column formats every row, and each call would
     * otherwise re-resolve the currency through the cache.
     */
    protected function currency(): string
    {
        if ($this->resolvedCurrency !== null) {
            return $this->resolvedCurrency;
        }

        $actor = static::dashboardActor();

        if ($actor === null) {
            return $this->resolvedCurrency = 'UZS';
        }

        return $this->resolvedCurrency = $this->resolveMetric(
            fn (): string => $this->analytics()->canonicalCurrency($actor, null),
        ) ?? 'UZS';
    }
}
