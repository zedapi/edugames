<?php

namespace App\Filament\Resources\PlanPriceCampaigns\Schemas;

use App\Models\Plan;
use App\Models\PlanPriceCampaign;
use App\Support\Money;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class PlanPriceCampaignForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('admin.sections.plan_price_campaign'))
                    ->icon('heroicon-o-receipt-percent')
                    ->description(__('admin.plan_price_campaigns.providers_note'))
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')
                            ->label(__('admin.fields.name'))
                            ->prefixIcon('heroicon-o-megaphone')
                            ->required()
                            ->maxLength(120),
                        Select::make('plan_id')
                            ->label(__('admin.navigation.plan'))
                            ->prefixIcon('heroicon-o-credit-card')
                            ->options(fn (): array => Plan::query()
                                ->where('is_active', true)
                                ->where('is_team', false)
                                ->where('price_minor', '>', 0)
                                ->orderBy('sort_order')
                                ->pluck('name', 'id')
                                ->all())
                            ->required()
                            ->native(false)
                            ->live(),
                        TextInput::make('amount_minor')
                            ->label(__('admin.plan_price_campaigns.amount'))
                            ->prefixIcon('heroicon-o-receipt-percent')
                            ->numeric()
                            ->minValue(1)
                            ->required()
                            ->formatStateUsing(fn (mixed $state): int|float => Money::major((int) $state))
                            ->dehydrateStateUsing(fn (mixed $state): int => Money::toMinor($state))
                            ->helperText(fn (Get $get): string => self::amountHelp($get))
                            ->live(onBlur: true),
                        TextInput::make('hold_minutes')
                            ->label(__('admin.plan_price_campaigns.hold_minutes'))
                            ->prefixIcon('heroicon-o-clock')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(1440)
                            ->default(PlanPriceCampaign::DEFAULT_HOLD_MINUTES)
                            ->required()
                            ->helperText(__('admin.plan_price_campaigns.hold_help')),
                        DateTimePicker::make('starts_at')
                            ->label(__('admin.fields.starts_at'))
                            ->prefixIcon('heroicon-o-calendar-days'),
                        DateTimePicker::make('ends_at')
                            ->label(__('admin.fields.ends_at'))
                            ->prefixIcon('heroicon-o-clock'),
                        Toggle::make('is_active')
                            ->label(__('admin.fields.is_active'))
                            ->default(true)
                            ->inline(false),
                    ]),
            ]);
    }

    private static function amountHelp(Get $get): string
    {
        $plan = Plan::query()->find((int) $get('plan_id'));
        $amountMinor = Money::toMinor($get('amount_minor'));

        if (! $plan instanceof Plan || (int) $plan->price_minor <= 0 || $amountMinor <= 0) {
            return __('admin.plan_price_campaigns.amount_help');
        }

        $priceMinor = (int) $plan->price_minor - $amountMinor;

        if ($priceMinor <= 0) {
            return __('admin.plan_price_campaigns.errors.amount_reaches_base');
        }

        return __('admin.plan_price_campaigns.campaign_price').': '
            .Money::format($priceMinor, (string) ($plan->currency ?: 'UZS'));
    }
}
