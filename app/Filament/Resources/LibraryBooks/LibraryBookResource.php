<?php

namespace App\Filament\Resources\LibraryBooks;

use App\Filament\Resources\LibraryBooks\Pages\CreateLibraryBook;
use App\Filament\Resources\LibraryBooks\Pages\EditLibraryBook;
use App\Filament\Resources\LibraryBooks\Pages\ListLibraryBooks;
use App\Filament\Resources\LibraryBooks\Schemas\LibraryBookForm;
use App\Filament\Resources\LibraryBooks\Tables\LibraryBooksTable;
use App\Models\LibraryBook;
use App\Support\LibrarySupport;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class LibraryBookResource extends Resource
{
    protected static ?string $model = LibraryBook::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static ?string $recordTitleAttribute = 'title';

    protected static ?int $navigationSort = 15;

    public static function getNavigationLabel(): string
    {
        return __('admin.library.navigation_label');
    }

    public static function getModelLabel(): string
    {
        return __('admin.library.model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.library.plural_model_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.content');
    }

    /**
     * The tables are additive and may not exist yet on a host that has not migrated;
     * a resource that queries a missing table takes the whole panel down with it.
     *
     * The gate is access, not navigation: `shouldRegisterNavigation()` only hides the
     * sidebar entry, while the route stays registered, so a bookmarked or typed URL
     * still reached the list and every query on it failed. `OrganizationResource` gates
     * its own feature switch the same way.
     */
    public static function canAccess(): bool
    {
        return LibrarySupport::isReady() && parent::canAccess();
    }

    public static function shouldRegisterNavigation(): bool
    {
        return LibrarySupport::isReady() && parent::shouldRegisterNavigation();
    }

    public static function form(Schema $schema): Schema
    {
        return LibraryBookForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return LibraryBooksTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLibraryBooks::route('/'),
            'create' => CreateLibraryBook::route('/create'),
            'edit' => EditLibraryBook::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['subject', 'grades.grade', 'coverMedia', 'pdfMedia']);
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()->withTrashed();
    }
}
