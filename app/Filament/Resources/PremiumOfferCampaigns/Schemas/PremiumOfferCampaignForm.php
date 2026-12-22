<?php

namespace App\Filament\Resources\PremiumOfferCampaigns\Schemas;

use App\Models\Plan;
use App\Models\PremiumOfferCampaign;
use App\Support\Money;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

class PremiumOfferCampaignForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('admin.sections.premium_offer_campaign'))
                    ->icon('heroicon-o-gift')
                    ->description(__('admin.premium_offer_campaigns.ladder_note'))
                    ->columns(2)
                    ->schema([
                        TextInput::make('key')
                            ->label(__('admin.premium_offer_campaigns.key'))
                            ->prefixIcon('heroicon-o-hashtag')
                            ->required()
                            ->maxLength(64)
                            ->helperText(__('admin.premium_offer_campaigns.key_help')),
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
                            ->native(false),
                        Toggle::make('is_active')
                            ->label(__('admin.premium_offer_campaigns.kill_switch'))
                            ->helperText(__('admin.premium_offer_campaigns.kill_switch_help'))
                            ->default(false)
                            ->inline(false),
                        TextInput::make('rollout_percentage')
                            ->label(__('admin.premium_offer_campaigns.rollout'))
                            ->prefixIcon('heroicon-o-user-group')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(100)
                            ->default(0)
                            ->required()
                            ->helperText(__('admin.premium_offer_campaigns.rollout_help')),
                        TextInput::make('rollout_salt')
                            ->label(__('admin.premium_offer_campaigns.rollout_salt'))
                            ->prefixIcon('heroicon-o-lock-closed')
                            ->maxLength(64)
                            ->default(fn (): string => Str::random(24))
                            ->disabled(fn (?PremiumOfferCampaign $record): bool => $record !== null)
                            ->dehydrated()
                            ->helperText(__('admin.premium_offer_campaigns.rollout_salt_help')),
                        TextInput::make('granted_cap')
                            ->label(__('admin.premium_offer_campaigns.cap'))
                            ->prefixIcon('heroicon-o-stop-circle')
                            ->numeric()
                            ->minValue(1)
                            ->required()
                            ->helperText(__('admin.premium_offer_campaigns.cap_help')),
                        TextInput::make('min_charge_minor')
                            ->label(__('admin.premium_offer_campaigns.min_charge'))
                            ->prefixIcon('heroicon-o-banknotes')
                            ->numeric()
                            ->minValue(1)
                            ->required()
                            ->formatStateUsing(fn (mixed $state): int|float => Money::major((int) $state))
                            ->dehydrateStateUsing(fn (mixed $state): int => Money::toMinor($state))
                            ->helperText(__('admin.premium_offer_campaigns.min_charge_help')),
                        TextInput::make('offer_lifetime_hours')
                            ->label(__('admin.premium_offer_campaigns.lifetime'))
                            ->prefixIcon('heroicon-o-clock')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(720)
                            ->default(72)
                            ->required()
                            ->helperText(__('admin.premium_offer_campaigns.lifetime_help')),
                        TextInput::make('stage_gap_days')
                            ->label(__('admin.premium_offer_campaigns.gap'))
                            ->prefixIcon('heroicon-o-arrow-long-right')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(365)
                            ->default(7)
                            ->required(),
                        TextInput::make('cooldown_days')
                            ->label(__('admin.premium_offer_campaigns.cooldown'))
                            ->prefixIcon('heroicon-o-moon')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(365)
                            ->default(30)
                            ->required()
                            ->helperText(__('admin.premium_offer_campaigns.cooldown_help')),
                        DateTimePicker::make('starts_at')
                            ->label(__('admin.fields.starts_at'))
                            ->prefixIcon('heroicon-o-calendar-days'),
                        DateTimePicker::make('ends_at')
                            ->label(__('admin.fields.ends_at'))
                            ->prefixIcon('heroicon-o-clock'),
                    ]),
            ]);
    }
}
