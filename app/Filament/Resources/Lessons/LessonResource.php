<?php

namespace App\Filament\Resources\Lessons;

use App\Filament\Resources\Lessons\Pages\ListLessons;
use App\Filament\Resources\Lessons\Tables\LessonsTable;
use App\Models\Lesson;
use App\Services\Lessons\LessonCatalog;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class LessonResource extends Resource
{
    protected static ?string $model = Lesson::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPresentationChartBar;

    protected static ?int $navigationSort = 18;

    public static function getNavigationLabel(): string
    {
        return __('admin.lessons.navigation_label');
    }

    public static function getModelLabel(): string
    {
        return __('admin.lessons.model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.lessons.plural_model_label');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.content');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return app(LessonCatalog::class)->enabled() && parent::shouldRegisterNavigation();
    }

    public static function table(Table $table): Table
    {
        return LessonsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLessons::route('/'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->select(['id', 'uuid', 'source', 'slug', 'language', 'subject_id', 'grade_id', 'quarter', 'position', 'title', 'status', 'slides_count', 'content_hash', 'published_at', 'updated_at'])
            ->with(['grade', 'subject']);
    }
}
