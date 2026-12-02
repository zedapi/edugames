<?php

namespace App\Filament\Resources\BlogPosts\Pages;

use App\Filament\Resources\BlogPosts\BlogPostResource;
use App\Services\Blog\BlogManagementService;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditBlogPost extends EditRecord
{
    protected static string $resource = BlogPostResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->icon('heroicon-o-trash')
                ->using(function (): bool {
                    app(BlogManagementService::class)->deletePost($this->record);

                    return true;
                }),
            ForceDeleteAction::make()
                ->icon('heroicon-o-trash')
                ->using(function (): bool {
                    app(BlogManagementService::class)->forceDeletePost($this->record);

                    return true;
                }),
            RestoreAction::make()
                ->icon('heroicon-o-arrow-uturn-left'),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return BlogPostResource::normalizeFormData($data, $this->record);
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return app(BlogManagementService::class)->updatePost($record, auth()->user(), $data);
    }
}
