<?php

namespace App\Filament\Resources\Roles\Schemas;

use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Spatie\Permission\Models\Role;

class RoleForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('admin.sections.access'))
                    ->icon('heroicon-o-shield-check')
                    ->columns(2)
                    ->schema([
                        Hidden::make('guard_name')
                            ->default('web'),
                        TextInput::make('name')
                            ->label(__('admin.fields.name'))
                            ->prefixIcon('heroicon-o-shield-check')
                            ->required()
                            ->maxLength(255)
                            ->unique(ignorable: fn (?Role $record): ?Role => $record)
                            ->disabled(fn (?Role $record): bool => self::isProtectedRole($record))
                            ->dehydrated(fn (?Role $record): bool => ! self::isProtectedRole($record)),
                        Select::make('permissions')
                            ->label(__('admin.fields.permissions'))
                            ->prefixIcon('heroicon-o-key')
                            ->relationship('permissions', 'name')
                            ->multiple()
                            ->preload()
                            ->searchable()
                            ->native(false)
                            ->disabled(fn (?Role $record): bool => self::isProtectedRole($record))
                            ->dehydrated(fn (?Role $record): bool => ! self::isProtectedRole($record))
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    private static function isProtectedRole(?Role $record): bool
    {
        return $record !== null
            && in_array($record->name, config('admin.protected_roles', []), true);
    }
}
