<?php

namespace App\Filament\Resources\Lessons\Tables;

use App\Exceptions\LessonRefused;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\Lesson;
use App\Models\LessonRating;
use App\Services\Lessons\LessonCatalog;
use App\Services\Lessons\LessonNotation;
use App\Services\Lessons\LessonPublisher;
use App\Services\Lessons\LessonStats;
use App\Support\AdminIcon;
use App\Support\Localization;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\ColumnGroup;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Number;

class LessonsTable
{
    private const DIGEST_SIGNS = 12;

    private const COMMENTS_SHOWN = 100;

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => app(LessonStats::class)->withRecent($query
                ->withAvg('ratings', 'stars')
                ->withCount(['ratings', 'ratings as comments_count' => fn (Builder $ratings): Builder => $ratings->whereNotNull('comment')])))
            ->columns([
                TextColumn::make('language')
                    ->label(AdminIcon::label('heroicon-o-language', __('admin.lessons.fields.language')))
                    ->formatStateUsing(fn (string $state): string => self::languageName($state))
                    ->sortable(),
                TextColumn::make('grade.number')
                    ->label(AdminIcon::label('heroicon-o-academic-cap', __('admin.lessons.fields.grade')))
                    ->formatStateUsing(fn (Lesson $record): string => (string) $record->grade?->localizedName()),
                TextColumn::make('subject.name')
                    ->label(AdminIcon::label('heroicon-o-book-open', __('admin.lessons.fields.subject')))
                    ->formatStateUsing(fn (Lesson $record): string => (string) $record->subject?->localizedName()),
                TextColumn::make('quarter')
                    ->label(AdminIcon::label('heroicon-o-calendar', __('admin.lessons.fields.quarter')))
                    ->placeholder('-')
                    ->sortable(),
                TextColumn::make('position')
                    ->label(AdminIcon::label('heroicon-o-numbered-list', __('admin.lessons.fields.position')))
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('title')
                    ->label(AdminIcon::label('heroicon-o-presentation-chart-bar', __('admin.lessons.fields.title')))
                    ->searchable()
                    ->wrap()
                    ->extraCellAttributes(['style' => 'min-width: 14rem']),
                TextColumn::make('status')
                    ->label(AdminIcon::label('heroicon-o-check-circle', __('admin.lessons.fields.status')))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __('admin.lessons.statuses.'.$state))
                    ->color(fn (string $state): string => match ($state) {
                        Lesson::STATUS_PUBLISHED => 'success',
                        Lesson::STATUS_WITHDRAWN => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('slides_count')
                    ->label(AdminIcon::label('heroicon-o-hashtag', __('admin.lessons.fields.slides_count'))),
                TextColumn::make('published_at')
                    ->label(AdminIcon::label('heroicon-o-calendar-days', __('admin.lessons.fields.published_at')))
                    ->dateTime('d.m.Y H:i')
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('ratings_avg_stars')
                    ->label(AdminIcon::label('heroicon-o-star', __('admin.lessons.fields.rating')))
                    ->formatStateUsing(fn (mixed $state, Lesson $record): string => __('admin.lessons.rating.average', [
                        'average' => Number::format((float) $state, precision: 1),
                        'votes' => $record->getAttribute('ratings_count'),
                    ]))
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                ColumnGroup::make(__('admin.lessons.recent.title', ['days' => LessonStats::RECENT_DAYS]), array_map(
                    fn (string $metric): TextColumn => TextColumn::make('recent_'.$metric)
                        ->label(__('admin.lessons.recent.'.$metric))
                        ->numeric()
                        ->sortable()
                        ->toggleable(isToggledHiddenByDefault: true),
                    LessonStats::METRICS,
                )),
                TextColumn::make('updated_at')
                    ->label(AdminIcon::label('heroicon-o-clock', __('admin.lessons.fields.updated_at')))
                    ->dateTime('d.m.Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query
                ->orderByRaw('language <> ?', [LessonNotation::BASE])
                ->orderBy('language')
                ->orderBy(EducationGrade::query()->select('number')->whereColumn('education_grades.id', 'lessons.grade_id'))
                ->orderBy('quarter')
                ->orderByRaw('position is null')
                ->orderBy('position')
                ->orderBy('subject_id')
                ->orderBy('id'))
            ->striped()
            ->stackedOnMobile()
            ->paginationPageOptions([10, 25, 50])
            ->filters([
                SelectFilter::make('language')
                    ->label(__('admin.lessons.fields.language'))
                    ->options(fn (): array => Lesson::query()
                        ->distinct()
                        ->orderBy('language')
                        ->pluck('language')
                        ->mapWithKeys(static fn (string $language): array => [$language => self::languageName($language)])
                        ->all()),
                SelectFilter::make('grade_id')
                    ->label(__('admin.lessons.fields.grade'))
                    ->options(fn (): array => EducationGrade::query()
                        ->whereIn('id', Lesson::query()->select('grade_id'))
                        ->orderBy('number')
                        ->get()
                        ->mapWithKeys(static fn (EducationGrade $grade): array => [(int) $grade->getKey() => $grade->localizedName()])
                        ->all()),
                SelectFilter::make('subject_id')
                    ->label(__('admin.lessons.fields.subject'))
                    ->options(fn (): array => EducationSubject::query()
                        ->whereIn('id', Lesson::query()->select('subject_id'))
                        ->orderBy('name')
                        ->get()
                        ->mapWithKeys(static fn (EducationSubject $subject): array => [(int) $subject->getKey() => $subject->localizedName()])
                        ->all()),
                SelectFilter::make('status')
                    ->label(__('admin.lessons.fields.status'))
                    ->options(__('admin.lessons.statuses')),
            ])
            ->recordActions([
                self::publishAction(),
                self::withdrawAction(),
                self::previewAction('page', 'lessons.show', 'heroicon-o-arrow-top-right-on-square'),
                self::previewAction('present', 'lessons.present', 'heroicon-o-play'),
                self::commentsAction(),
            ]);
    }

    private static function languageName(string $language): string
    {
        return Localization::enabled()[$language]['native'] ?? $language;
    }

    private static function previewAction(string $name, string $route, string $icon): Action
    {
        return Action::make($name)
            ->label(__('admin.lessons.actions.'.$name))
            ->icon($icon)
            ->color('gray')
            ->visible(fn (Lesson $record): bool => $record->status !== Lesson::STATUS_WITHDRAWN && app(LessonCatalog::class)->enabled())
            ->url(fn (Lesson $record): string => Localization::configuredAbsoluteUrl(
                route($route, ['locale' => $record->language, 'slug' => $record->slug], false),
            ))
            ->openUrlInNewTab();
    }

    private static function commentsAction(): Action
    {
        return Action::make('comments')
            ->label(__('admin.lessons.actions.comments'))
            ->icon('heroicon-o-chat-bubble-left-right')
            ->color('gray')
            ->visible(fn (Lesson $record): bool => (int) $record->getAttribute('comments_count') > 0)
            ->modalHeading(fn (Lesson $record): string => __('admin.lessons.rating.comments_title', ['title' => $record->title]))
            ->modalDescription(__('admin.lessons.rating.comments_body', ['count' => self::COMMENTS_SHOWN]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('admin.lessons.rating.close'))
            ->schema([
                RepeatableEntry::make('comments')
                    ->hiddenLabel()
                    ->state(fn (Lesson $record): array => $record->ratings()
                        ->whereNotNull('comment')
                        ->latest('updated_at')
                        ->latest('id')
                        ->limit(self::COMMENTS_SHOWN)
                        ->get()
                        ->map(fn (LessonRating $rating): array => [
                            'stars' => $rating->stars,
                            'comment' => $rating->comment,
                            'updated_at' => $rating->updated_at,
                        ])
                        ->all())
                    ->table([
                        TableColumn::make(__('admin.lessons.fields.rating')),
                        TableColumn::make(__('admin.lessons.rating.comment')),
                        TableColumn::make(__('admin.lessons.rating.date')),
                    ])
                    ->schema([
                        TextEntry::make('stars')->icon('heroicon-o-star'),
                        TextEntry::make('comment'),
                        TextEntry::make('updated_at')->dateTime('d.m.Y H:i'),
                    ]),
            ]);
    }

    private static function publishAction(): Action
    {
        return Action::make('publish')
            ->label(__('admin.lessons.actions.publish'))
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->visible(fn (Lesson $record): bool => $record->status !== Lesson::STATUS_PUBLISHED)
            ->requiresConfirmation()
            ->modalHeading(__('admin.lessons.confirm.publish_title'))
            ->modalDescription(__('admin.lessons.confirm.publish_body'))
            ->modalSubmitActionLabel(__('admin.lessons.actions.publish'))
            ->modalCancelActionLabel(__('admin.actions.cancel'))
            ->fillForm(fn (Lesson $record): array => ['content_hash' => $record->content_hash])
            ->schema([
                TextEntry::make('title')
                    ->label(__('admin.lessons.fields.title'))
                    ->state(fn (Lesson $record): string => $record->title),
                TextEntry::make('source')
                    ->label(__('admin.lessons.fields.source'))
                    ->state(fn (Lesson $record): string => $record->source),
                TextEntry::make('digest')
                    ->label(__('admin.lessons.fields.digest'))
                    ->state(fn (Lesson $record): string => substr($record->content_hash, 0, self::DIGEST_SIGNS)),
                Hidden::make('content_hash'),
            ])
            ->action(fn (Lesson $record, array $data) => self::attempt(
                fn (LessonPublisher $publisher): Lesson => $publisher->publish($record, auth()->user(), (string) ($data['content_hash'] ?? '')),
                __('admin.lessons.notifications.published'),
            ));
    }

    private static function withdrawAction(): Action
    {
        return Action::make('withdraw')
            ->label(__('admin.lessons.actions.withdraw'))
            ->icon('heroicon-o-no-symbol')
            ->color('danger')
            ->visible(fn (Lesson $record): bool => $record->status === Lesson::STATUS_PUBLISHED)
            ->requiresConfirmation()
            ->modalHeading(__('admin.lessons.confirm.withdraw_title'))
            ->modalDescription(fn (Lesson $record): string => __('admin.lessons.confirm.withdraw_body', ['title' => $record->title])
                .(app(LessonCatalog::class)->atSectionMinimum($record->language) ? ' '.__('admin.lessons.confirm.withdraw_closes_section') : ''))
            ->modalSubmitActionLabel(__('admin.lessons.actions.withdraw'))
            ->modalCancelActionLabel(__('admin.actions.cancel'))
            ->action(fn (Lesson $record) => self::attempt(
                fn (LessonPublisher $publisher): Lesson => $publisher->withdraw($record, auth()->user()),
                __('admin.lessons.notifications.withdrawn'),
            ));
    }

    private static function attempt(Closure $change, string $done): void
    {
        try {
            $change(app(LessonPublisher::class));
        } catch (LessonRefused $refusal) {
            Notification::make()
                ->danger()
                ->persistent()
                ->title(__('admin.lessons.refusals.'.$refusal->reason))
                ->body(implode('<br>', array_map(e(...), $refusal->problems)))
                ->send();

            return;
        }

        Notification::make()->success()->title($done)->send();
    }
}
