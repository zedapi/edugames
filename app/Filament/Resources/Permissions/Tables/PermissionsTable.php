<?php

namespace App\Filament\Resources\Permissions\Tables;

use App\Support\AdminIcon;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class PermissionsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(AdminIcon::label('heroicon-o-key', __('admin.fields.name')))
                    ->icon('heroicon-o-key')
                    ->badge()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('roles_count')
                    ->label(AdminIcon::label('heroicon-o-shield-check', __('admin.fields.roles')))
                    ->icon('heroicon-o-shield-check')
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
