<?php

namespace App\Filament\Resources\PromoCodes;

use App\Filament\Resources\PromoCodes\Pages\CreatePromoCode;
use App\Filament\Resources\PromoCodes\Pages\EditPromoCode;
use App\Filament\Resources\PromoCodes\Pages\ListPromoCodes;
use App\Filament\Resources\PromoCodes\Schemas\PromoCodeForm;
use App\Filament\Resources\PromoCodes\Tables\PromoCodesTable;
use App\Models\PromoCode;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class PromoCodeResource extends Resource
{
    protected static ?string $model = PromoCode::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTicket;

    protected static ?string $recordTitleAttribute = 'code';

    protected static ?int $navigationSort = 50;

    public static function form(Schema $schema): Schema
    {
        return PromoCodeForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PromoCodesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPromoCodes::route('/'),
            'create' => CreatePromoCode::route('/create'),
            'edit' => EditPromoCode::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('plans')->withCount('redemptions');
    }

    public static function normalizeFormData(array $data): array
    {
        return [
            ...$data,
            'code' => PromoCode::normalizeCode((string) ($data['code'] ?? '')),
            'currency' => strtoupper(trim((string) ($data['currency'] ?? 'UZS'))),
            'per_user_limit' => max(1, (int) ($data['per_user_limit'] ?? 1)),
        ];
    }

    public static function typeOptions(): array
    {
        return [
            'percent' => __('admin.promocodes.types.percent'),
            'fixed' => __('admin.promocodes.types.fixed'),
        ];
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.navigation.promocodes');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.navigation.promocodes');
    }

    public static function getModelLabel(): string
    {
        return __('admin.navigation.promocode');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.billing');
    }
}
