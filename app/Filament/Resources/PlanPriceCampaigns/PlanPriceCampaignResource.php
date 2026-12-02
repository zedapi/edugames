<?php

namespace App\Filament\Resources\PlanPriceCampaigns;

use App\Filament\Resources\PlanPriceCampaigns\Pages\CreatePlanPriceCampaign;
use App\Filament\Resources\PlanPriceCampaigns\Pages\EditPlanPriceCampaign;
use App\Filament\Resources\PlanPriceCampaigns\Pages\ListPlanPriceCampaigns;
use App\Filament\Resources\PlanPriceCampaigns\Schemas\PlanPriceCampaignForm;
use App\Filament\Resources\PlanPriceCampaigns\Tables\PlanPriceCampaignsTable;
use App\Models\Plan;
use App\Models\PlanPriceCampaign;
use App\Services\Billing\PlanPriceCampaignService;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class PlanPriceCampaignResource extends Resource
{
    protected static ?string $model = PlanPriceCampaign::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $navigationSort = 51;

    public static function form(Schema $schema): Schema
    {
        return PlanPriceCampaignForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PlanPriceCampaignsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPlanPriceCampaigns::route('/'),
            'create' => CreatePlanPriceCampaign::route('/create'),
            'edit' => EditPlanPriceCampaign::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('plan');
    }

    /**
     * The two refusals the brief puts in the form. The service fails closed when they are
     * reached anyway — a campaign that would zero the order, or a second live one on the same
     * plan, is never applied — but the operator has to be told here, not in a silent log.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalizeFormData(array $data, ?PlanPriceCampaign $record = null): array
    {
        $planId = (int) ($data['plan_id'] ?? 0);
        $amountMinor = (int) ($data['amount_minor'] ?? 0);
        $plan = Plan::query()->find($planId);

        if (! $plan instanceof Plan || (int) $plan->price_minor <= 0) {
            throw ValidationException::withMessages([
                'plan_id' => __('admin.plan_price_campaigns.errors.plan_without_price'),
            ]);
        }

        if ($amountMinor <= 0 || $amountMinor >= (int) $plan->price_minor) {
            throw ValidationException::withMessages([
                'amount_minor' => __('admin.plan_price_campaigns.errors.amount_reaches_base'),
            ]);
        }

        $startsAt = self::toMoment($data['starts_at'] ?? null);
        $endsAt = self::toMoment($data['ends_at'] ?? null);

        if (($data['is_active'] ?? false)
            && app(PlanPriceCampaignService::class)
                ->overlappingCampaigns($planId, $startsAt, $endsAt, $record?->getKey())
                ->isNotEmpty()) {
            throw ValidationException::withMessages([
                'starts_at' => __('admin.plan_price_campaigns.errors.overlapping'),
            ]);
        }

        return [
            ...$data,
            'hold_minutes' => max(1, (int) ($data['hold_minutes'] ?? PlanPriceCampaign::DEFAULT_HOLD_MINUTES)),
        ];
    }

    private static function toMoment(mixed $value): ?Carbon
    {
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }

        $value = trim((string) $value);

        return $value === '' ? null : Carbon::parse($value);
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.navigation.plan_price_campaigns');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.navigation.plan_price_campaigns');
    }

    public static function getModelLabel(): string
    {
        return __('admin.navigation.plan_price_campaign');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.billing');
    }
}
