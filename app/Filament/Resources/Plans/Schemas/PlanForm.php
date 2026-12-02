<?php

namespace App\Filament\Resources\Plans\Schemas;

use App\Filament\Resources\Plans\PlanResource;
use App\Models\Plan;
use App\Support\Money;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class PlanForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('admin.sections.pricing'))
                    ->icon('heroicon-o-credit-card')
                    ->columns(2)
                    ->schema([
                        TextInput::make('code')
                            ->label(__('admin.fields.code'))
                            ->prefixIcon('heroicon-o-hashtag')
                            ->required()
                            ->maxLength(32)
                            ->rule('regex:/^[a-z0-9_]+$/')
                            ->unique(ignorable: fn (?Plan $record): ?Plan => $record)
                            ->helperText(__('admin.plans.code_help')),
                        TextInput::make('name')
                            ->label(__('admin.fields.name'))
                            ->prefixIcon('heroicon-o-credit-card')
                            ->required()
                            ->maxLength(255)
                            ->helperText(__('admin.plans.name_help')),
                        Textarea::make('description')
                            ->label(__('admin.fields.description'))
                            ->rows(3)
                            ->columnSpanFull(),
                        TextInput::make('price_minor')
                            ->label(__('admin.fields.price'))
                            ->prefixIcon('heroicon-o-banknotes')
                            ->required()
                            ->numeric()
                            ->minValue(0)
                            ->default(0)
                            ->formatStateUsing(fn (mixed $state): int|float => Money::major((int) $state))
                            ->dehydrateStateUsing(fn (mixed $state): int => Money::toMinor($state)),
                        Select::make('currency')
                            ->label(__('admin.fields.currency'))
                            ->prefixIcon('heroicon-o-currency-dollar')
                            ->options(['UZS' => 'UZS'])
                            ->default('UZS')
                            ->required()
                            ->native(false),
                        Select::make('billing_period')
                            ->label(__('admin.fields.billing_period'))
                            ->prefixIcon('heroicon-o-calendar-days')
                            ->options(PlanResource::billingPeriodOptions())
                            ->default('monthly')
                            ->required()
                            ->native(false),
                        TextInput::make('duration_months')
                            ->label(__('admin.fields.duration_months'))
                            ->prefixIcon('heroicon-o-clock')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(120)
                            ->default(1),
                        Hidden::make('sort_order')
                            ->default(fn (?Plan $record): int => $record?->sort_order ?? PlanResource::nextSortOrder()),
                        Toggle::make('is_public')
                            ->label(__('admin.fields.is_public'))
                            ->default(true)
                            ->inline(false),
                        Toggle::make('is_active')
                            ->label(__('admin.fields.is_active'))
                            ->default(true)
                            ->inline(false),
                        Toggle::make('is_recommended')
                            ->label(__('admin.fields.is_recommended'))
                            ->default(false)
                            ->inline(false),
                        Toggle::make('is_team')
                            ->label(__('admin.fields.is_team'))
                            ->helperText(__('admin.plans.is_team_help'))
                            ->live()
                            ->default(false)
                            ->inline(false),
                    ]),
                Section::make(__('admin.sections.seats'))
                    ->icon('heroicon-o-user-group')
                    ->columns(2)
                    ->visible(fn (Get $get): bool => (bool) $get('is_team'))
                    ->schema([
                        TextInput::make('seat_min')
                            ->label(__('admin.fields.seat_min'))
                            ->prefixIcon('heroicon-o-hashtag')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(9999)
                            ->default(3),
                        TextInput::make('seat_max')
                            ->label(__('admin.fields.seat_max'))
                            ->prefixIcon('heroicon-o-hashtag')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(9999)
                            ->nullable()
                            ->default(99),
                        Repeater::make('seatPrices')
                            ->label(__('admin.plans.seat_prices'))
                            ->relationship()
                            ->columns(3)
                            ->defaultItems(0)
                            ->orderColumn('min_seats')
                            ->addActionLabel(__('admin.plans.add_seat_band'))
                            ->helperText(__('admin.plans.seat_prices_help'))
                            ->columnSpanFull()
                            ->rules([
                                fn (): \Closure => static function (string $attribute, mixed $value, \Closure $fail): void {
                                    PlanResource::validateSeatLadder(is_array($value) ? $value : [], $fail);
                                },
                            ])
                            ->schema([
                                TextInput::make('min_seats')
                                    ->label(__('admin.fields.min_seats'))
                                    ->numeric()
                                    ->minValue(1)
                                    ->required(),
                                TextInput::make('max_seats')
                                    ->label(__('admin.fields.max_seats'))
                                    ->numeric()
                                    ->minValue(1)
                                    ->nullable(),
                                TextInput::make('unit_price_minor')
                                    ->label(__('admin.fields.unit_price'))
                                    ->prefixIcon('heroicon-o-banknotes')
                                    ->numeric()
                                    ->minValue(0)
                                    ->required()
                                    ->formatStateUsing(fn (mixed $state): int|float => Money::major((int) $state))
                                    ->dehydrateStateUsing(fn (mixed $state): int => Money::toMinor($state)),
                            ]),
                    ]),
                Section::make(__('admin.sections.features'))
                    ->icon('heroicon-o-sparkles')
                    ->schema([
                        Repeater::make('features')
                            ->label(__('admin.navigation.plan_features'))
                            ->relationship()
                            ->columns(4)
                            ->defaultItems(0)
                            ->addActionLabel(__('admin.plans.add_feature'))
                            ->helperText(__('admin.plans.features_help'))
                            ->schema([
                                Select::make('feature_key')
                                    ->label(__('admin.fields.feature_key'))
                                    ->prefixIcon('heroicon-o-sparkles')
                                    ->options(PlanResource::featureOptions())
                                    ->required()
                                    ->native(false),
                                Toggle::make('unlimited')
                                    ->label(__('admin.fields.unlimited'))
                                    ->live()
                                    ->default(false)
                                    ->inline(false),
                                TextInput::make('limit_value')
                                    ->label(__('admin.fields.limit_value'))
                                    ->prefixIcon('heroicon-o-hashtag')
                                    ->numeric()
                                    ->minValue(0)
                                    ->required(fn (Get $get): bool => ! (bool) $get('unlimited'))
                                    ->visible(fn (Get $get): bool => ! (bool) $get('unlimited')),
                                Select::make('period')
                                    ->label(__('admin.fields.period'))
                                    ->prefixIcon('heroicon-o-calendar-days')
                                    ->options(PlanResource::periodOptions())
                                    ->default('month')
                                    ->required()
                                    ->native(false),
                            ]),
                    ]),
            ]);
    }
}
