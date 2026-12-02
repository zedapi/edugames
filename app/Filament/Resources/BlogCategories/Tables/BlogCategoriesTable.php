<?php

namespace App\Filament\Resources\BlogCategories\Tables;

use App\Models\BlogCategory;
use App\Services\Blog\BlogManagementService;
use App\Support\AdminIcon;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Storage;
use Throwable;

class BlogCategoriesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('image_url')
                    ->label(AdminIcon::label('heroicon-o-photo', __('admin.fields.image')))
                    ->state(fn (BlogCategory $record): ?string => self::imageUrl($record))
                    ->checkFileExistence(false)
                    ->imageWidth(88)
                    ->imageHeight(50)
                    ->extraImgAttributes(['style' => 'object-fit: cover; border-radius: 10px'])
                    ->placeholder('-'),
                TextColumn::make('locale')
                    ->label(AdminIcon::label('heroicon-o-language', __('admin.fields.locale')))
                    ->icon('heroicon-o-language')
                    ->badge()
                    ->searchable(),
                TextColumn::make('title')
                    ->label(AdminIcon::label('heroicon-o-tag', __('admin.fields.title')))
                    ->icon('heroicon-o-tag')
                    ->searchable(),
                TextColumn::make('slug')
                    ->label(AdminIcon::label('heroicon-o-link', __('admin.fields.slug')))
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('posts_count')
                    ->label(AdminIcon::label('heroicon-o-newspaper', __('admin.fields.posts')))
                    ->icon('heroicon-o-newspaper')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('sort_order')
                    ->label(AdminIcon::label('heroicon-o-numbered-list', __('admin.fields.sort_order')))
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('is_active')
                    ->label(AdminIcon::label('heroicon-o-check-circle', __('admin.fields.is_active')))
                    ->boolean(),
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
                TernaryFilter::make('is_active')
                    ->label(AdminIcon::label('heroicon-o-check-circle', __('admin.fields.is_active'))),
                TrashedFilter::make(),
            ])
            ->recordActions([
                EditAction::make()
                    ->icon('heroicon-o-pencil-square'),
                DeleteAction::make()
                    ->icon('heroicon-o-trash')
                    ->using(function (BlogCategory $record): bool {
                        app(BlogManagementService::class)->deleteCategory($record);

                        return true;
                    }),
                RestoreAction::make()
                    ->icon('heroicon-o-arrow-uturn-left'),
                ForceDeleteAction::make()
                    ->icon('heroicon-o-trash')
                    ->using(function (BlogCategory $record): bool {
                        app(BlogManagementService::class)->forceDeleteCategory($record);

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

        $records->each(function (BlogCategory $record) use ($action, $service, $force, &$isFirstException): void {
            try {
                $force
                    ? $service->forceDeleteCategory($record)
                    : $service->deleteCategory($record);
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

    private static function imageUrl(BlogCategory $record): ?string
    {
        $record->loadMissing('image');
        $asset = $record->image;

        if ($asset && $asset->disk === 'public' && $asset->path) {
            return self::absoluteUrl(Storage::disk('public')->url($asset->path));
        }

        return $record->image_url ? self::absoluteUrl($record->image_url) : null;
    }

    private static function absoluteUrl(string $path): string
    {
        if (parse_url($path, PHP_URL_SCHEME)) {
            $path = (string) parse_url($path, PHP_URL_PATH);
        }

        $path = '/'.ltrim($path, '/');

        return rtrim(request()->getSchemeAndHttpHost(), '/').$path;
    }
}
