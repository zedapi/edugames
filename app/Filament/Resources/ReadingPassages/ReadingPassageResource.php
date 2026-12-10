<?php

namespace App\Filament\Resources\ReadingPassages;

use App\Filament\Resources\ReadingPassages\Pages\CreateReadingPassage;
use App\Filament\Resources\ReadingPassages\Pages\EditReadingPassage;
use App\Filament\Resources\ReadingPassages\Pages\ListReadingPassages;
use App\Filament\Resources\ReadingPassages\Schemas\ReadingPassageForm;
use App\Filament\Resources\ReadingPassages\Tables\ReadingPassagesTable;
use App\Models\ReadingPassage;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ReadingPassageResource extends Resource
{
    protected static ?string $model = ReadingPassage::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static ?string $recordTitleAttribute = 'title';

    protected static ?int $navigationSort = 16;

    public static function getNavigationLabel(): string
    {
        return __('admin.reading.navigation_label');
    }

    public static function getModelLabel(): string
    {
        return __('admin.reading.model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.reading.plural_model_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.content');
    }

    public static function form(Schema $schema): Schema
    {
        return ReadingPassageForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ReadingPassagesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReadingPassages::route('/'),
            'create' => CreateReadingPassage::route('/create'),
            'edit' => EditReadingPassage::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('owner');
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()->withTrashed();
    }
}
