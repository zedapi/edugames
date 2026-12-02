<?php

namespace App\Filament\Resources\Notifications\Pages;

use App\Filament\Resources\Notifications\NotificationResource;
use App\Models\Notification;
use App\Services\Blog\BlogContentSanitizer;
use App\Support\NotificationLink;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class EditNotification extends EditRecord
{
    protected static string $resource = NotificationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->icon('heroicon-o-trash')
                ->using(fn (Notification $record): bool => NotificationResource::deleteNotification($record)),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Notification $record */
        $record = $this->record;

        return [
            ...$data,
            'template_key' => (string) data_get($record->params, 'template.key', 'general'),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        /** @var Notification $record */
        $record = $this->record;
        $availableTemplates = array_keys(NotificationResource::templateOptions());
        $templateKey = in_array((string) ($data['template_key'] ?? 'general'), $availableTemplates, true)
            ? (string) $data['template_key']
            : 'general';
        if (array_key_exists('message', $data)) {
            $message = app(BlogContentSanitizer::class)->sanitize($data['message']);

            if ($message === '') {
                throw ValidationException::withMessages([
                    'message' => __('admin.validation.message_required'),
                ]);
            }

            $data['message'] = $message;
        }

        $link = NotificationLink::normalize($data['link'] ?? null);

        if (! NotificationLink::isValid($link)) {
            throw ValidationException::withMessages([
                'link' => __('admin.validation.notification_link_invalid'),
            ]);
        }

        unset($data['recipient_mode'], $data['recipient_user_id']);

        return [
            ...$data,
            'link' => $link,
            'params' => [
                ...((array) $record->params),
                'template' => [
                    'key' => $templateKey,
                    'label' => NotificationResource::templateLabel($templateKey),
                ],
                'audience' => [
                    ...((array) data_get($record->params, 'audience', [])),
                    'label' => NotificationResource::recipientModeLabel(NotificationResource::audienceMode($record)),
                ],
            ],
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $record->fill($data);
        $record->save();

        return $record;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->record]);
    }
}
