<?php

namespace App\Filament\Resources\Permissions\Schemas;

use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Spatie\Permission\Models\Permission;

class PermissionForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('admin.sections.access'))
                    ->icon('heroicon-o-key')
                    ->columns(2)
                    ->schema([
                        Hidden::make('guard_name')
                            ->default('web'),
                        TextInput::make('name')
                            ->label(__('admin.fields.name'))
                            ->prefixIcon('heroicon-o-key')
                            ->required()
                            ->maxLength(255)
                            ->unique(ignorable: fn (?Permission $record): ?Permission => $record)
                            ->disabled(fn (?Permission $record): bool => self::isProtectedPermission($record)),
                        Select::make('roles')
                            ->label(__('admin.fields.roles'))
                            ->prefixIcon('heroicon-o-shield-check')
                            ->relationship('roles', 'name')
                            ->multiple()
                            ->preload()
                            ->searchable()
                            ->native(false)
                            ->disabled(fn (?Permission $record): bool => self::isProtectedPermission($record))
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    private static function isProtectedPermission(?Permission $record): bool
    {
        return $record !== null
            && in_array($record->name, config('admin.protected_permissions', []), true);
    }
}
