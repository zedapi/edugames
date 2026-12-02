<?php

namespace App\Filament\Resources\Announcements\Tables;

use App\Filament\Resources\Announcements\AnnouncementResource;
use App\Models\Announcement;
use App\Support\AdminIcon;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class AnnouncementsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')
                    ->label(AdminIcon::label('heroicon-o-megaphone', __('admin.fields.title')))
                    ->icon('heroicon-o-megaphone')
                    ->formatStateUsing(fn (Announcement $record): string => $record->translate('title'))
                    ->wrap(),
                TextColumn::make('type')
                    ->label(AdminIcon::label('heroicon-o-tag', __('admin.fields.type')))
                    ->formatStateUsing(fn (?string $state): string => AnnouncementResource::typeLabel($state))
                    ->color(fn (?string $state): string => AnnouncementResource::typeColor($state))
                    ->badge()
                    ->sortable(),
                IconColumn::make('is_active')
                    ->label(AdminIcon::label('heroicon-o-check-circle', __('admin.fields.is_active')))
                    ->boolean(),
                IconColumn::make('is_dismissible')
                    ->label(AdminIcon::label('heroicon-o-x-circle', __('admin.announcements.is_dismissible')))
                    ->boolean(),
                TextColumn::make('dismissals_count')
                    ->label(AdminIcon::label('heroicon-o-users', __('admin.announcements.dismissals_count')))
                    ->counts('dismissals')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('starts_at')
                    ->label(AdminIcon::label('heroicon-o-clock', __('admin.announcements.starts_at')))
                    ->dateTime()
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('ends_at')
                    ->label(AdminIcon::label('heroicon-o-clock', __('admin.announcements.ends_at')))
                    ->dateTime()
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('author.name')
                    ->label(AdminIcon::label('heroicon-o-user-circle', __('admin.fields.author')))
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label(AdminIcon::label('heroicon-o-clock', __('admin.fields.updated_at')))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->striped()
            ->stackedOnMobile()
            ->paginationPageOptions([10, 25, 50])
            ->filters([
                SelectFilter::make('type')
                    ->label(AdminIcon::label('heroicon-o-tag', __('admin.fields.type')))
                    ->options(AnnouncementResource::typeOptions()),
                TernaryFilter::make('is_active')
                    ->label(AdminIcon::label('heroicon-o-check-circle', __('admin.fields.is_active'))),
            ])
            ->recordActions([
                EditAction::make()
                    ->icon('heroicon-o-pencil-square'),
                DeleteAction::make()
                    ->icon('heroicon-o-trash'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
