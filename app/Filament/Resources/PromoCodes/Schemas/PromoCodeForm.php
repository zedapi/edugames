<?php

namespace App\Filament\Resources\PromoCodes\Schemas;

use App\Filament\Resources\PromoCodes\PromoCodeResource;
use App\Models\PromoCode;
use App\Support\Money;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class PromoCodeForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('admin.sections.promocode'))
                    ->icon('heroicon-o-ticket')
                    ->columns(2)
                    ->schema([
                        TextInput::make('code')
                            ->label(__('admin.fields.code'))
                            ->prefixIcon('heroicon-o-ticket')
                            ->required()
                            ->minLength(5)
                            ->maxLength(15)
                            ->rule('regex:/^[A-Za-z0-9_-]+$/')
                            ->extraInputAttributes([
                                'minlength' => 5,
                                'maxlength' => 15,
                                'pattern' => '[A-Za-z0-9_-]{5,15}',
                                'oninput' => "this.value = this.value.toUpperCase().replace(/[^A-Z0-9_-]/g, '').slice(0, 15)",
                            ])
                            ->unique(ignorable: fn (?PromoCode $record): ?PromoCode => $record)
                            ->helperText(__('admin.promocodes.code_help')),
                        Select::make('type')
                            ->label(__('admin.fields.type'))
                            ->prefixIcon('heroicon-o-tag')
                            ->options(PromoCodeResource::typeOptions())
                            ->default('percent')
                            ->required()
                            ->native(false)
                            ->live(),
                        TextInput::make('value_minor')
                            ->label(__('admin.fields.value'))
                            ->prefixIcon('heroicon-o-receipt-percent')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(fn (Get $get): ?int => $get('type') === 'percent' ? 100 : null)
                            ->formatStateUsing(fn (mixed $state): int|float => Money::major((int) $state))
                            ->dehydrateStateUsing(fn (mixed $state): int => Money::toMinor($state))
                            ->required(),
                        Select::make('currency')
                            ->label(__('admin.fields.currency'))
                            ->prefixIcon('heroicon-o-currency-dollar')
                            ->options(['UZS' => 'UZS'])
                            ->default('UZS')
                            ->required()
                            ->native(false),
                        TextInput::make('max_uses')
                            ->label(__('admin.fields.max_uses'))
                            ->prefixIcon('heroicon-o-users')
                            ->numeric()
                            ->minValue(1)
                            ->nullable(),
                        TextInput::make('per_user_limit')
                            ->label(__('admin.fields.per_user_limit'))
                            ->prefixIcon('heroicon-o-user-circle')
                            ->numeric()
                            ->minValue(1)
                            ->default(1)
                            ->required(),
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
                        Select::make('plans')
                            ->label(__('admin.navigation.plans'))
                            ->prefixIcon('heroicon-o-credit-card')
                            ->relationship('plans', 'name')
                            ->multiple()
                            ->preload()
                            ->searchable()
                            ->helperText(__('admin.promocodes.plans_help'))
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
