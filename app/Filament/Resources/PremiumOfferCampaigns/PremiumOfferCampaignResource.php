<?php

namespace App\Filament\Resources\PremiumOfferCampaigns;

use App\Filament\Resources\PremiumOfferCampaigns\Pages\CreatePremiumOfferCampaign;
use App\Filament\Resources\PremiumOfferCampaigns\Pages\EditPremiumOfferCampaign;
use App\Filament\Resources\PremiumOfferCampaigns\Pages\ListPremiumOfferCampaigns;
use App\Filament\Resources\PremiumOfferCampaigns\Schemas\PremiumOfferCampaignForm;
use App\Filament\Resources\PremiumOfferCampaigns\Tables\PremiumOfferCampaignsTable;
use App\Models\Plan;
use App\Models\PremiumOfferCampaign;
use App\Services\Billing\PlanPriceCampaignService;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

class PremiumOfferCampaignResource extends Resource
{
    protected static ?string $model = PremiumOfferCampaign::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGift;

    protected static ?string $recordTitleAttribute = 'key';

    protected static ?int $navigationSort = 52;

    public static function form(Schema $schema): Schema
    {
        return PremiumOfferCampaignForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PremiumOfferCampaignsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPremiumOfferCampaigns::route('/'),
            'create' => CreatePremiumOfferCampaign::route('/create'),
            'edit' => EditPremiumOfferCampaign::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('plan');
    }

    /**
     * The refusals the operator has to be told about here rather than find in a log. The
     * service fails closed on both anyway — it grants nothing while a price campaign runs on
     * the same plan, and refuses a stage that would price the order under the floor.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalizeFormData(array $data, ?PremiumOfferCampaign $record = null): array
    {
        $plan = Plan::query()->find((int) ($data['plan_id'] ?? 0));

        if (! $plan instanceof Plan || (int) $plan->price_minor <= 0) {
            throw ValidationException::withMessages([
                'plan_id' => __('admin.premium_offer_campaigns.errors.plan_without_price'),
            ]);
        }

        if (($data['is_active'] ?? false)
            && app(PlanPriceCampaignService::class)->liveCampaignFor($plan) !== null) {
            throw ValidationException::withMessages([
                'plan_id' => __('admin.premium_offer_campaigns.errors.price_campaign_live'),
            ]);
        }

        $minCharge = (int) ($data['min_charge_minor'] ?? 0);
        $deepest = (int) $plan->price_minor - intdiv(((int) $plan->price_minor * 7000) + 5000, 10000);

        if ($minCharge <= 0 || $minCharge > $deepest) {
            throw ValidationException::withMessages([
                'min_charge_minor' => __('admin.premium_offer_campaigns.errors.floor_above_deepest_stage'),
            ]);
        }

        $startsAt = ($data['starts_at'] ?? null) ? Carbon::parse((string) $data['starts_at']) : null;
        $endsAt = ($data['ends_at'] ?? null) ? Carbon::parse((string) $data['ends_at']) : null;

        if ($startsAt !== null && $endsAt !== null && $endsAt->lessThanOrEqualTo($startsAt)) {
            throw ValidationException::withMessages([
                'ends_at' => __('admin.premium_offer_campaigns.errors.window_backwards'),
            ]);
        }

        // Overlap, not liveness: two campaigns whose windows open later both pass a "live right
        // now" check, and the day they overlap the service sees two and grants nothing at all.
        if (($data['is_active'] ?? false)
            && PremiumOfferCampaign::query()
                ->where('is_active', true)
                ->when($record !== null, fn (Builder $query) => $query->whereKeyNot($record->getKey()))
                ->where(fn (Builder $query) => $query
                    ->whereNull('starts_at')
                    ->when($endsAt !== null, fn (Builder $inner) => $inner->orWhere('starts_at', '<=', $endsAt), fn (Builder $inner) => $inner->orWhereNotNull('starts_at')))
                ->where(fn (Builder $query) => $query
                    ->whereNull('ends_at')
                    ->when($startsAt !== null, fn (Builder $inner) => $inner->orWhere('ends_at', '>=', $startsAt), fn (Builder $inner) => $inner->orWhereNotNull('ends_at')))
                ->exists()) {
            throw ValidationException::withMessages([
                'is_active' => __('admin.premium_offer_campaigns.errors.another_live'),
            ]);
        }

        return $data;
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.navigation.premium_offer_campaigns');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.navigation.premium_offer_campaigns');
    }

    public static function getModelLabel(): string
    {
        return __('admin.navigation.premium_offer_campaign');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.billing');
    }
}
