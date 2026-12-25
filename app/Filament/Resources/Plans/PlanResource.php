<?php

namespace App\Filament\Resources\Plans;

use App\Filament\Resources\Plans\Pages\CreatePlan;
use App\Filament\Resources\Plans\Pages\EditPlan;
use App\Filament\Resources\Plans\Pages\ListPlans;
use App\Filament\Resources\Plans\Schemas\PlanForm;
use App\Filament\Resources\Plans\Tables\PlansTable;
use App\Models\Plan;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class PlanResource extends Resource
{
    protected static ?string $model = Plan::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCreditCard;

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $navigationSort = 10;

    public static function form(Schema $schema): Schema
    {
        return PlanForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PlansTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPlans::route('/'),
            'create' => CreatePlan::route('/create'),
            'edit' => EditPlan::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('features')
            ->withCount([
                'features',
                'subscriptions',
                'payments',
                'paymentIntents',
                'priceCampaigns',
                'premiumOfferCampaigns',
                'premiumOffers',
            ]);
    }

    public static function normalizeFormData(array $data): array
    {
        return [
            ...$data,
            'code' => strtolower(trim((string) ($data['code'] ?? ''))),
            'name' => trim((string) ($data['name'] ?? '')),
            'currency' => strtoupper(trim((string) ($data['currency'] ?? 'UZS'))),
            'duration_months' => max(0, (int) ($data['duration_months'] ?? 0)),
            'sort_order' => blank($data['sort_order'] ?? null) ? self::nextSortOrder() : max(0, (int) $data['sort_order']),
        ];
    }

    public static function nextSortOrder(): int
    {
        return ((int) Plan::query()->max('sort_order')) + 10;
    }

    /**
     * A gap, an overlap or a rising price silently mis-quotes a licence, so the form
     * refuses the ladder before it reaches the database.
     *
     * @param  array<int|string, array<string, mixed>>  $bands
     */
    public static function validateSeatLadder(array $bands, \Closure $fail): void
    {
        $rows = collect($bands)
            ->map(fn (array $band): array => [
                'min' => (int) ($band['min_seats'] ?? 0),
                'max' => ($band['max_seats'] ?? null) === null || $band['max_seats'] === ''
                    ? null
                    : (int) $band['max_seats'],
                'price' => (int) \App\Support\Money::toMinor($band['unit_price_minor'] ?? 0),
            ])
            ->sortBy('min')
            ->values();

        if ($rows->isEmpty()) {
            return;
        }

        $previous = null;

        foreach ($rows as $row) {
            if ($row['max'] !== null && $row['max'] < $row['min']) {
                $fail(__('admin.plans.seat_ladder_inverted'));

                return;
            }

            if ($previous !== null) {
                if ($previous['max'] === null || $row['min'] !== $previous['max'] + 1) {
                    $fail(__('admin.plans.seat_ladder_not_contiguous'));

                    return;
                }

                if ($row['price'] > $previous['price']) {
                    $fail(__('admin.plans.seat_ladder_increasing'));

                    return;
                }
            }

            $previous = $row;
        }
    }

    public static function billingPeriodOptions(): array
    {
        return collect(config('plans.billing_periods', []))
            ->mapWithKeys(fn (string $period): array => [$period => __('pricing.periods.'.$period)])
            ->all();
    }

    public static function featureOptions(): array
    {
        return collect(config('plans.feature_keys', []))
            ->mapWithKeys(fn (string $feature): array => [$feature => __('pricing.feature_names.'.$feature)])
            ->all();
    }

    public static function periodOptions(): array
    {
        return collect(['monthly', 'subscription', 'lifetime'])
            ->mapWithKeys(fn (string $period): array => [$period => __('pricing.periods.'.$period)])
            ->all();
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.navigation.plans');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.navigation.plans');
    }

    public static function getModelLabel(): string
    {
        return __('admin.navigation.plan');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.system');
    }
}
