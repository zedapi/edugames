<?php

namespace App\Filament\Resources\BlogPosts\Tables;

use App\Models\BlogPost;
use App\Services\Blog\BlogManagementService;
use App\Support\AdminIcon;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Throwable;

class BlogPostsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('cover_url')
                    ->label(AdminIcon::label('heroicon-o-photo', __('admin.fields.cover_image')))
                    ->state(fn (BlogPost $record): ?string => $record->cover_url ? url($record->cover_url) : null)
                    ->checkFileExistence(false)
                    ->imageWidth(96)
                    ->imageHeight(54)
                    ->extraImgAttributes(['style' => 'object-fit: cover; border-radius: 10px'])
                    ->placeholder('-'),
                TextColumn::make('locale')
                    ->label(AdminIcon::label('heroicon-o-language', __('admin.fields.locale')))
                    ->icon('heroicon-o-language')
                    ->badge()
                    ->searchable(),
                TextColumn::make('title')
                    ->label(AdminIcon::label('heroicon-o-newspaper', __('admin.fields.title')))
                    ->icon('heroicon-o-newspaper')
                    ->searchable(),
                TextColumn::make('category.title')
                    ->label(AdminIcon::label('heroicon-o-tag', __('admin.fields.category')))
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('author.name')
                    ->label(AdminIcon::label('heroicon-o-user-circle', __('admin.fields.author')))
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('publication_state')
                    ->label(AdminIcon::label('heroicon-o-check-circle', __('admin.fields.status')))
                    ->icon('heroicon-o-check-circle')
                    ->state(fn (BlogPost $record): string => $record->publicationState())
                    ->formatStateUsing(fn (string $state): string => __('admin.status.'.$state))
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'published' => 'success',
                        'scheduled' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('slug')
                    ->label(AdminIcon::label('heroicon-o-link', __('admin.fields.slug')))
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('views_count')
                    ->label(AdminIcon::label('heroicon-o-eye', __('admin.fields.views')))
                    ->icon('heroicon-o-eye')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('is_featured')
                    ->label(AdminIcon::label('heroicon-o-star', __('admin.fields.is_featured')))
                    ->icon('heroicon-o-star')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? __('admin.status.featured') : __('admin.status.standard'))
                    ->color(fn (bool $state): string => $state ? 'info' : 'gray')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('published_at')
                    ->label(AdminIcon::label('heroicon-o-calendar-days', __('admin.fields.published_at')))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('reading_time_minutes')
                    ->label(AdminIcon::label('heroicon-o-clock', __('admin.fields.reading_time')))
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->label(AdminIcon::label('heroicon-o-clock', __('admin.fields.updated_at')))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('deleted_at')
                    ->label(AdminIcon::label('heroicon-o-trash', __('admin.fields.deleted_at')))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->striped()
            ->stackedOnMobile()
            ->paginationPageOptions([10, 25, 50])
            ->filters([
                SelectFilter::make('locale')
                    ->label(AdminIcon::label('heroicon-o-language', __('admin.fields.locale')))
                    ->options(collect(config('localization.enabled', []))
                        ->mapWithKeys(fn (array $locale, string $key) => [$key => $locale['native'] ?? $key])
                        ->all()),
                SelectFilter::make('category_id')
                    ->label(AdminIcon::label('heroicon-o-tag', __('admin.fields.category')))
                    ->relationship('category', 'title'),
                TernaryFilter::make('is_featured')
                    ->label(AdminIcon::label('heroicon-o-star', __('admin.fields.is_featured'))),
                TernaryFilter::make('is_published')
                    ->label(AdminIcon::label('heroicon-o-check-circle', __('admin.fields.is_published'))),
                TrashedFilter::make(),
            ])
            ->recordActions([
                Action::make('public')
                    ->label(__('admin.actions.view_public'))
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->url(fn (BlogPost $record): string => url($record->publicUrl()))
                    ->openUrlInNewTab(),
                EditAction::make()
                    ->icon('heroicon-o-pencil-square'),
                DeleteAction::make()
                    ->icon('heroicon-o-trash')
                    ->using(function (BlogPost $record): bool {
                        app(BlogManagementService::class)->deletePost($record);

                        return true;
                    }),
                RestoreAction::make()
                    ->icon('heroicon-o-arrow-uturn-left'),
                ForceDeleteAction::make()
                    ->icon('heroicon-o-trash')
                    ->using(function (BlogPost $record): bool {
                        app(BlogManagementService::class)->forceDeletePost($record);

                        return true;
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->using(fn (DeleteBulkAction $action, $records): null => self::deleteRecords($action, $records, force: false)),
                    ForceDeleteBulkAction::make()
                        ->using(fn (ForceDeleteBulkAction $action, $records): null => self::deleteRecords($action, $records, force: true)),
                    RestoreBulkAction::make(),
                ]),
            ]);
    }

    private static function deleteRecords(DeleteBulkAction|ForceDeleteBulkAction $action, $records, bool $force): null
    {
        $service = app(BlogManagementService::class);
        $isFirstException = true;

        $records->each(function (BlogPost $record) use ($action, $service, $force, &$isFirstException): void {
            try {
                $force
                    ? $service->forceDeletePost($record)
                    : $service->deletePost($record);
            } catch (Throwable $exception) {
                $action->reportBulkProcessingFailure();

                if ($isFirstException) {
                    report($exception);

                    $isFirstException = false;
                }
            }
        });

        return null;
    }
}
