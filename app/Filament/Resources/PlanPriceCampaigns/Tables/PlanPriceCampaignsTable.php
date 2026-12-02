<?php

namespace App\Filament\Resources\PlanPriceCampaigns\Tables;

use App\Models\PlanPriceCampaign;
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

class PlanPriceCampaignsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(AdminIcon::label('heroicon-o-megaphone', __('admin.fields.name')))
                    ->icon('heroicon-o-megaphone')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('plan.name')
                    ->label(AdminIcon::label('heroicon-o-credit-card', __('admin.navigation.plan')))
                    ->badge()
                    ->sortable(),
                TextColumn::make('amount_minor')
                    ->label(AdminIcon::label('heroicon-o-receipt-percent', __('admin.plan_price_campaigns.amount')))
                    ->formatStateUsing(fn (PlanPriceCampaign $record): string => Money::format(
                        (int) $record->amount_minor,
                        (string) ($record->plan?->currency ?: 'UZS'),
                    ))
                    ->sortable(),
                TextColumn::make('campaign_price')
                    ->label(AdminIcon::label('heroicon-o-tag', __('admin.plan_price_campaigns.campaign_price')))
                    ->state(fn (PlanPriceCampaign $record): string => Money::format(
                        max(0, (int) ($record->plan?->price_minor ?? 0) - (int) $record->amount_minor),
                        (string) ($record->plan?->currency ?: 'UZS'),
                    )),
                TextColumn::make('hold_minutes')
                    ->label(AdminIcon::label('heroicon-o-clock', __('admin.plan_price_campaigns.hold_minutes')))
                    ->numeric()
                    ->sortable(),
                IconColumn::make('is_active')
                    ->label(AdminIcon::label('heroicon-o-check-circle', __('admin.fields.is_active')))
                    ->boolean(),
                TextColumn::make('starts_at')
                    ->label(AdminIcon::label('heroicon-o-calendar-days', __('admin.fields.starts_at')))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(),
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
