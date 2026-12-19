<?php

namespace App\Filament\Resources\ReadingPassages\Tables;

use App\Models\EducationGrade;
use App\Models\ReadingPassage;
use App\Support\AdminIcon;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;

class ReadingPassagesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->striped()
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('title')
                    ->label(AdminIcon::label('heroicon-o-book-open', __('admin.reading.fields.title')))
                    ->searchable()
                    ->sortable()
                    ->wrap(),
                TextColumn::make('language')
                    ->label(AdminIcon::label('heroicon-o-language', __('admin.reading.fields.language')))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => strtoupper($state))
                    ->sortable(),
                TextColumn::make('grade.name')
                    ->label(AdminIcon::label('heroicon-o-academic-cap', __('admin.reading.fields.grade')))
                    ->placeholder('-'),
                TextColumn::make('word_count')
                    ->label(AdminIcon::label('heroicon-o-hashtag', __('admin.reading.fields.word_count')))
                    ->sortable(),
                TextColumn::make('visibility')
                    ->label(AdminIcon::label('heroicon-o-eye', __('admin.reading.fields.visibility')))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __('admin.reading.visibility.'.$state)),
                TextColumn::make('source')
                    ->label(AdminIcon::label('heroicon-o-sparkles', __('admin.reading.fields.source')))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __('admin.reading.sources.'.$state)),
                TextColumn::make('owner.name')
                    ->label(AdminIcon::label('heroicon-o-user', __('admin.reading.fields.owner')))
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label(AdminIcon::label('heroicon-o-calendar', __('admin.reading.fields.created_at')))
                    ->dateTime('d.m.Y H:i')
                    ->sortable()
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('visibility')
                    ->label(__('admin.reading.fields.visibility'))
                    ->options([
                        ReadingPassage::VISIBILITY_PUBLIC => __('admin.reading.visibility.public'),
                        ReadingPassage::VISIBILITY_PRIVATE => __('admin.reading.visibility.private'),
                    ]),
                SelectFilter::make('grade_id')
                    ->label(__('admin.reading.fields.grade'))
                    ->options(fn (): array => EducationGrade::query()
                        ->whereNotNull('number')
                        ->orderBy('number')
                        ->get()
                        ->mapWithKeys(static fn (EducationGrade $grade): array => [
                            (int) $grade->getKey() => $grade->localizedName(),
                        ])
                        ->all()),
                SelectFilter::make('source')
                    ->label(__('admin.reading.fields.source'))
                    ->options([
                        ReadingPassage::SOURCE_MANUAL => __('admin.reading.sources.manual'),
                        ReadingPassage::SOURCE_AI => __('admin.reading.sources.ai'),
                    ]),
                TrashedFilter::make(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
                RestoreAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
