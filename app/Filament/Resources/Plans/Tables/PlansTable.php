<?php

namespace App\Filament\Resources\Plans\Tables;

use App\Models\Plan;
use App\Support\AdminIcon;
use App\Support\Money;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class PlansTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')
                    ->label(AdminIcon::label('heroicon-o-hashtag', __('admin.fields.code')))
                    ->icon('heroicon-o-hashtag')
                    ->badge()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('name')
                    ->label(AdminIcon::label('heroicon-o-credit-card', __('admin.fields.name')))
                    ->icon('heroicon-o-credit-card')
                    ->searchable(),
                TextColumn::make('price_minor')
                    ->label(AdminIcon::label('heroicon-o-banknotes', __('admin.fields.price')))
                    ->icon('heroicon-o-banknotes')
                    ->formatStateUsing(fn (Plan $record): string => (int) $record->price_minor <= 0
                        ? __('pricing.free_price')
                        : Money::format((int) $record->price_minor, (string) $record->currency))
                    ->sortable(),
                TextColumn::make('billing_period')
                    ->label(AdminIcon::label('heroicon-o-calendar-days', __('admin.fields.billing_period')))
                    ->icon('heroicon-o-calendar-days')
                    ->formatStateUsing(fn (?string $state): string => __('pricing.periods.'.($state ?: 'monthly')))
                    ->badge()
                    ->sortable(),
                TextColumn::make('duration_months')
                    ->label(AdminIcon::label('heroicon-o-clock', __('admin.fields.duration_months')))
                    ->icon('heroicon-o-clock')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('features_count')
                    ->label(AdminIcon::label('heroicon-o-sparkles', __('admin.navigation.plan_features')))
                    ->icon('heroicon-o-sparkles')
                    ->counts('features')
                    ->sortable(),
                IconColumn::make('is_public')
                    ->label(AdminIcon::label('heroicon-o-globe-alt', __('admin.fields.is_public')))
                    ->boolean(),
                IconColumn::make('is_active')
                    ->label(AdminIcon::label('heroicon-o-check-circle', __('admin.fields.is_active')))
                    ->boolean(),
                IconColumn::make('is_recommended')
                    ->label(AdminIcon::label('heroicon-o-star', __('admin.fields.is_recommended')))
                    ->boolean(),
                TextColumn::make('sort_order')
                    ->label(AdminIcon::label('heroicon-o-numbered-list', __('admin.fields.sort_order')))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label(AdminIcon::label('heroicon-o-clock', __('admin.fields.updated_at')))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('sort_order')
            ->striped()
            ->stackedOnMobile()
            ->paginationPageOptions([10, 25, 50])
            ->filters([
                TernaryFilter::make('is_public')
                    ->label(AdminIcon::label('heroicon-o-globe-alt', __('admin.fields.is_public'))),
                TernaryFilter::make('is_active')
                    ->label(AdminIcon::label('heroicon-o-check-circle', __('admin.fields.is_active'))),
                TernaryFilter::make('is_recommended')
                    ->label(AdminIcon::label('heroicon-o-star', __('admin.fields.is_recommended'))),
            ])
            ->recordActions([
                EditAction::make()
                    ->icon('heroicon-o-pencil-square'),
                DeleteAction::make()
                    ->icon('heroicon-o-trash')
                    ->authorizationTooltip(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->authorizeIndividualRecords(),
                ]),
            ]);
    }
}
