<?php

namespace App\Filament\Resources\PromoCodes\Tables;

use App\Models\PromoCode;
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

class PromoCodesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')
                    ->label(AdminIcon::label('heroicon-o-ticket', __('admin.fields.code')))
                    ->icon('heroicon-o-ticket')
                    ->badge()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('type')
                    ->label(AdminIcon::label('heroicon-o-tag', __('admin.fields.type')))
                    ->icon('heroicon-o-tag')
                    ->formatStateUsing(fn (?string $state): string => __('admin.promocodes.types.'.($state ?: 'percent')))
                    ->badge()
                    ->sortable(),
                TextColumn::make('value_minor')
                    ->label(AdminIcon::label('heroicon-o-receipt-percent', __('admin.fields.value')))
                    ->icon('heroicon-o-receipt-percent')
                    ->formatStateUsing(fn (PromoCode $record): string => $record->type === 'fixed'
                        ? Money::format((int) $record->value_minor, (string) $record->currency)
                        : Money::fromMinor((int) $record->value_minor).'%')
                    ->sortable(),
                TextColumn::make('uses_count')
                    ->label(AdminIcon::label('heroicon-o-users', __('admin.fields.uses_count')))
                    ->icon('heroicon-o-users')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('max_uses')
                    ->label(AdminIcon::label('heroicon-o-queue-list', __('admin.fields.max_uses')))
                    ->placeholder('∞')
                    ->sortable(),
                TextColumn::make('redemptions_count')
                    ->label(AdminIcon::label('heroicon-o-check-badge', __('admin.promocodes.redemptions')))
                    ->icon('heroicon-o-check-badge')
                    ->counts('redemptions')
                    ->sortable(),
                IconColumn::make('is_active')
                    ->label(AdminIcon::label('heroicon-o-check-circle', __('admin.fields.is_active')))
                    ->boolean(),
                TextColumn::make('ends_at')
                    ->label(AdminIcon::label('heroicon-o-clock', __('admin.fields.ends_at')))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('updated_at')
                    ->label(AdminIcon::label('heroicon-o-clock', __('admin.fields.updated_at')))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('updated_at', 'desc')
            ->striped()
            ->stackedOnMobile()
            ->paginationPageOptions([10, 25, 50])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label(AdminIcon::label('heroicon-o-check-circle', __('admin.fields.is_active'))),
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
