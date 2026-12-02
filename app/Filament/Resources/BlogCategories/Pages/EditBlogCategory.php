<?php

namespace App\Filament\Resources\BlogCategories\Pages;

use App\Filament\Resources\BlogCategories\BlogCategoryResource;
use App\Services\Blog\BlogManagementService;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditBlogCategory extends EditRecord
{
    protected static string $resource = BlogCategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->icon('heroicon-o-trash')
                ->using(function (): bool {
                    app(BlogManagementService::class)->deleteCategory($this->record);

                    return true;
                }),
            ForceDeleteAction::make()
                ->icon('heroicon-o-trash')
                ->using(function (): bool {
                    app(BlogManagementService::class)->forceDeleteCategory($this->record);

                    return true;
                }),
            RestoreAction::make()
                ->icon('heroicon-o-arrow-uturn-left'),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return BlogCategoryResource::normalizeFormData($data, $this->record);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return app(BlogManagementService::class)->updateCategory($record, auth()->user(), $data);
    }
}
