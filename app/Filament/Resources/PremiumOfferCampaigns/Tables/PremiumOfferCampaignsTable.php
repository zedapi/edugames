<?php

namespace App\Filament\Resources\PremiumOfferCampaigns\Tables;

use App\Models\PremiumOffer;
use App\Models\PremiumOfferCampaign;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class PremiumOfferCampaignsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('key')
                    ->label(__('admin.premium_offer_campaigns.key'))
                    ->searchable(),
                TextColumn::make('plan.name')
                    ->label(__('admin.navigation.plan')),
                IconColumn::make('is_active')
                    ->label(__('admin.premium_offer_campaigns.kill_switch'))
                    ->boolean(),
                TextColumn::make('rollout_percentage')
                    ->label(__('admin.premium_offer_campaigns.rollout'))
                    ->suffix('%'),
                TextColumn::make('granted_count')
                    ->label(__('admin.premium_offer_campaigns.granted'))
                    ->formatStateUsing(fn (mixed $state, PremiumOfferCampaign $record): string => $state.' / '.$record->granted_cap),
                TextColumn::make('id')
                    ->label(__('admin.premium_offer_campaigns.counts'))
                    ->formatStateUsing(fn (PremiumOfferCampaign $record): string => self::counts($record)),
                TextColumn::make('ends_at')
                    ->label(__('admin.fields.ends_at'))
                    ->dateTime()
                    ->placeholder('—'),
            ])
            ->defaultSort('id', 'desc')
            ->recordActions([
                EditAction::make()->icon('heroicon-o-pencil-square'),
            ]);
    }

    private static function counts(PremiumOfferCampaign $record): string
    {
        $rows = PremiumOffer::query()
            ->where('campaign_id', $record->getKey())
            ->selectRaw('stage, status, count(*) as total')
            ->groupBy('stage', 'status')
            ->get();

        if ($rows->isEmpty()) {
            return '—';
        }

        return $rows
            ->groupBy('stage')
            ->sortKeys()
            ->map(fn ($group, $stage): string => $stage.': '.$group
                ->map(fn ($row): string => $row->status.' '.$row->total)
                ->implode(', '))
            ->implode(' · ');
    }
}
