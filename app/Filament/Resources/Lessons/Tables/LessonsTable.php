<?php

namespace App\Filament\Resources\Lessons\Tables;

use App\Exceptions\LessonRefused;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\Lesson;
use App\Services\Lessons\LessonCatalog;
use App\Services\Lessons\LessonPublisher;
use App\Support\AdminIcon;
use App\Support\Localization;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class LessonsTable
{
    private const DIGEST_SIGNS = 12;

    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('grade.number')
                    ->label(AdminIcon::label('heroicon-o-academic-cap', __('admin.lessons.fields.grade')))
                    ->formatStateUsing(fn (Lesson $record): string => (string) $record->grade?->localizedName()),
                TextColumn::make('subject.name')
                    ->label(AdminIcon::label('heroicon-o-book-open', __('admin.lessons.fields.subject')))
                    ->formatStateUsing(fn (Lesson $record): string => (string) $record->subject?->localizedName()),
                TextColumn::make('quarter')
                    ->label(AdminIcon::label('heroicon-o-calendar', __('admin.lessons.fields.quarter')))
                    ->sortable(),
                TextColumn::make('position')
                    ->label(AdminIcon::label('heroicon-o-numbered-list', __('admin.lessons.fields.position')))
                    ->placeholder('-')
                    ->sortable(),
                TextColumn::make('title')
                    ->label(AdminIcon::label('heroicon-o-presentation-chart-bar', __('admin.lessons.fields.title')))
                    ->searchable()
                    ->wrap(),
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
                    ->sortable(),
                TextColumn::make('updated_at')
                    ->label(AdminIcon::label('heroicon-o-clock', __('admin.lessons.fields.updated_at')))
                    ->dateTime('d.m.Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query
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
                self::previewAction('page', 'lessons.show', 'heroicon-o-arrow-top-right-on-square'),
                self::previewAction('present', 'lessons.present', 'heroicon-o-play'),
                self::publishAction(),
                self::withdrawAction(),
            ]);
    }

    private static function previewAction(string $name, string $route, string $icon): Action
    {
        return Action::make($name)
            ->label(__('admin.lessons.actions.'.$name))
            ->icon($icon)
            ->color('gray')
            ->visible(fn (Lesson $record): bool => $record->status !== Lesson::STATUS_WITHDRAWN && app(LessonCatalog::class)->enabled())
            ->url(fn (Lesson $record): string => Localization::configuredAbsoluteUrl(
                route($route, ['locale' => LessonCatalog::LANGUAGE, 'slug' => $record->slug], false),
            ))
            ->openUrlInNewTab();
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
            ->modalDescription(fn (Lesson $record): string => __('admin.lessons.confirm.withdraw_body', ['title' => $record->title]))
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
