<?php

namespace App\Filament\Resources\VideoLessonResource\Pages;

use App\Filament\Resources\VideoLessonResource;
use App\Models\VideoLesson;
use App\Services\VideoLesson\YouTubeOEmbedService;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditVideoLesson extends EditRecord
{
    protected static string $resource = VideoLessonResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make()
                ->icon('heroicon-o-trash'),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['schedule_enabled'] = (bool) $this->record->published_at?->isFuture();

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data = VideoLessonResource::normalizeFormData($data, $this->record);

        $data['youtube_id'] = VideoLesson::extractYoutubeId($data['youtube_url'] ?? '')
            ?? $this->record->youtube_id;

        if ($data['youtube_id'] !== $this->record->youtube_id) {
            $data = array_merge($data, app(YouTubeOEmbedService::class)->fetch($data['youtube_id']));
        }

        if ($data['is_published'] ?? false) {
            $existingPublishedAt = $this->record->published_at;

            $data['published_at'] = $data['published_at']
                ?? (($existingPublishedAt && ! $existingPublishedAt->isFuture()) ? $existingPublishedAt : now());
        } else {
            $data['published_at'] = null;
        }

        return $data;
    }
}
