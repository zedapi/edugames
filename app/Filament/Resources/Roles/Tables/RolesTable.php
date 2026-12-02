<?php

namespace App\Filament\Resources\Roles\Tables;

use App\Support\AdminIcon;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class RolesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(AdminIcon::label('heroicon-o-shield-check', __('admin.fields.name')))
                    ->icon('heroicon-o-shield-check')
                    ->badge()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('permissions_count')
                    ->label(AdminIcon::label('heroicon-o-key', __('admin.fields.permissions')))
                    ->icon('heroicon-o-key')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('users_count')
                    ->label(AdminIcon::label('heroicon-o-users', __('admin.fields.users')))
                    ->icon('heroicon-o-users')
                    ->numeric()
                    ->sortable(),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                EditAction::make()
                    ->icon('heroicon-o-pencil-square'),
                DeleteAction::make()
                    ->icon('heroicon-o-trash'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->authorizeIndividualRecords('delete'),
                ]),
            ]);
    }
}
