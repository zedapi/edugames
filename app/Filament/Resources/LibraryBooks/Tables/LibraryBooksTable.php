<?php

namespace App\Filament\Resources\LibraryBooks\Tables;

use App\Enums\LibraryAccessLevel;
use App\Filament\Resources\LibraryBooks\LibraryBookTakedownActions;
use App\Filament\Resources\LibraryBooks\Schemas\LibraryBookForm;
use App\Models\LibraryBook;
use App\Services\Library\LibraryBookManagementService;
use App\Support\AdminIcon;
use App\Support\MediaAssetUrl;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;

class LibraryBooksTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->striped()
            ->defaultSort('created_at', 'desc')
            ->columns([
                ImageColumn::make('cover')
                    ->label(AdminIcon::label('heroicon-o-photo', __('admin.library.fields.cover')))
                    ->state(fn (LibraryBook $record): ?string => app(LibraryBookManagementService::class)->coverUrl($record))
                    ->checkFileExistence(false)
                    ->imageWidth(48)
                    ->imageHeight(64)
                    ->extraImgAttributes(['style' => 'object-fit: cover; border-radius: 8px'])
                    ->placeholder('-'),
                TextColumn::make('title')
                    ->label(AdminIcon::label('heroicon-o-book-open', __('admin.library.fields.title')))
                    ->searchable()
                    ->sortable()
                    ->wrap()
                    ->description(fn (LibraryBook $record): ?string => $record->subject?->name),
                TextColumn::make('language')
                    ->label(AdminIcon::label('heroicon-o-language', __('admin.library.fields.language')))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => strtoupper($state))
                    ->sortable(),
                TextColumn::make('book_type')
                    ->label(AdminIcon::label('heroicon-o-tag', __('admin.library.fields.book_type')))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __('library.types.'.$state)),
                TextColumn::make('access_level')
                    ->label(AdminIcon::label('heroicon-o-lock-closed', __('admin.library.fields.access_level')))
                    ->badge()
                    // Read through the enum, never the raw column: an unreadable level is
                    // paid, and the table must not show it as free.
                    ->state(fn (LibraryBook $record): string => $record->accessLevel()->value)
                    ->color(fn (string $state): string => $state === LibraryAccessLevel::Free->value ? 'success' : 'warning')
                    ->formatStateUsing(fn (string $state): string => __('library.access.'.$state)),
                TextColumn::make('pages_count')
                    ->label(AdminIcon::label('heroicon-o-document-text', __('admin.library.fields.pages_count')))
                    ->placeholder(__('admin.library.fields.pages_unknown'))
                    ->sortable(),
                IconColumn::make('is_active')
                    ->label(AdminIcon::label('heroicon-o-eye', __('admin.library.fields.is_active')))
                    ->boolean()
                    ->sortable(),
                TextColumn::make('takedown_outcome')
                    ->label(__('admin.library.fields.takedown_outcome'))
                    ->formatStateUsing(fn (?string $state): string => filled($state)
                        ? __('admin.library.takedown.'.$state)
                        : ''),
                TextColumn::make('cdn_blocked')
                    ->label(__('admin.library.fields.blocked'))
                    ->state(function (LibraryBook $record): string {
                        $record->loadMissing('pdfMedia');
                        $reason = MediaAssetUrl::cdnTerminalUnusable((array) data_get($record->pdfMedia?->metadata, 'cdn'));

                        return $reason === 'blocked'
                            ? __('admin.library.fields.blocked_yes')
                            : __('admin.library.fields.blocked_no');
                    }),
                TextColumn::make('views_count')
                    ->label(AdminIcon::label('heroicon-o-chart-bar', __('admin.library.fields.views_count')))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label(AdminIcon::label('heroicon-o-calendar', __('admin.library.fields.created_at')))
                    ->dateTime('d.m.Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('language')
                    ->label(__('admin.library.fields.language'))
                    ->options(LibraryBookForm::languageOptions()),
                SelectFilter::make('book_type')
                    ->label(__('admin.library.fields.book_type'))
                    ->options(LibraryBookForm::typeOptions()),
                SelectFilter::make('access_level')
                    ->label(__('admin.library.fields.access_level'))
                    ->options(LibraryBookForm::accessOptions()),
                TernaryFilter::make('is_active')
                    ->label(__('admin.library.fields.is_active')),
                TrashedFilter::make(),
            ])
            ->recordActions([
                EditAction::make(),
                LibraryBookTakedownActions::deleteAction(),
                LibraryBookTakedownActions::liftAction(),
                RestoreAction::make()->using(function (LibraryBook $record): LibraryBook {
                    return app(LibraryBookManagementService::class)->restore($record);
                }),
                LibraryBookTakedownActions::forceDeleteAction(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    LibraryBookTakedownActions::bulkDelete(),
                    RestoreBulkAction::make()->using(function ($records): void {
                        $service = app(LibraryBookManagementService::class);

                        foreach ($records as $record) {
                            $service->restore($record);
                        }
                    }),
                    LibraryBookTakedownActions::bulkForceDelete(),
                ]),
            ]);
    }
}
