<?php

namespace App\Filament\Resources\Notifications\Pages;

use App\Enums\EmailNotificationCategory;
use App\Filament\Resources\Notifications\NotificationResource;
use App\Jobs\FanOutNotificationRecipientsJob;
use App\Models\User;
use App\Services\Blog\BlogContentSanitizer;
use App\Services\Notifications\EmailNotificationDeliveryService;
use App\Support\NotificationLink;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

class CreateNotification extends CreateRecord
{
    protected static string $resource = NotificationResource::class;

    private string $recipientMode = 'broadcast';

    private ?int $recipientUserId = null;

    private string $templateKey = 'general';

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $availableModes = array_keys(NotificationResource::availableRecipientModeOptions());
        $availableTemplates = array_keys(NotificationResource::templateOptions());
        $requestedRecipientMode = (string) ($data['recipient_mode'] ?? 'broadcast');

        if (! in_array($requestedRecipientMode, $availableModes, true)) {
            throw ValidationException::withMessages([
                'recipient_mode' => __('validation.in', ['attribute' => __('admin.notifications.recipient_mode')]),
            ]);
        }

        $this->recipientMode = $requestedRecipientMode;
        $this->recipientUserId = filled($data['recipient_user_id'] ?? null) ? (int) $data['recipient_user_id'] : null;
        $this->templateKey = in_array((string) ($data['template_key'] ?? 'general'), $availableTemplates, true)
            ? (string) $data['template_key']
            : 'general';
        $browserPushEnabled = (bool) ($data['browser_push_enabled'] ?? false);
        $emailEnabled = EmailNotificationDeliveryService::isEnabled()
            && (bool) ($data['email_enabled'] ?? false);
        $emailCategory = EmailNotificationCategory::normalize($data['email_category'] ?? null);

        if ($emailEnabled && ! EmailNotificationCategory::isBroadcastable($emailCategory->value)) {
            throw ValidationException::withMessages([
                'email_category' => __('validation.in', ['attribute' => __('admin.notifications.email_category')]),
            ]);
        }

        $message = app(BlogContentSanitizer::class)->sanitize($data['message'] ?? '');

        if ($message === '') {
            throw ValidationException::withMessages([
                'message' => __('admin.validation.message_required'),
            ]);
        }

        if ($this->recipientMode === 'user' && ! $this->recipientUserId) {
            throw ValidationException::withMessages([
                'recipient_user_id' => __('admin.validation.recipient_required'),
            ]);
        }

        $link = NotificationLink::normalize($data['link'] ?? null);

        if (! NotificationLink::isValid($link)) {
            throw ValidationException::withMessages([
                'link' => __('admin.validation.notification_link_invalid'),
            ]);
        }

        if (NotificationResource::recipientCount($this->recipientMode, $this->recipientUserId) < 1) {
            throw ValidationException::withMessages([
                'recipient_mode' => __('admin.validation.recipient_audience_empty'),
            ]);
        }

        unset(
            $data['recipient_mode'],
            $data['recipient_user_id'],
            $data['template_key'],
            $data['browser_push_enabled'],
            $data['email_enabled'],
            $data['email_category'],
            $data['email_preview'],
        );

        return [
            ...$data,
            'message' => $message,
            'link' => $link,
            'sender_type' => User::class,
            'sender_id' => auth()->id(),
            'is_broadcast' => $this->recipientMode !== 'user',
            'params' => [
                'template' => [
                    'key' => $this->templateKey,
                    'label' => NotificationResource::templateLabel($this->templateKey),
                ],
                'audience' => [
                    'mode' => $this->recipientMode,
                    'label' => NotificationResource::recipientModeLabel($this->recipientMode),
                    'user_id' => $this->recipientUserId,
                ],
                'delivery' => [
                    'browser_push' => $browserPushEnabled,
                    'email' => $emailEnabled,
                    'email_category' => $emailEnabled ? $emailCategory->value : null,
                ],
            ],
            'created_at' => now(),
        ];
    }

    protected function afterCreate(): void
    {
        $actor = NotificationResource::currentActor();

        if (! $actor instanceof User) {
            return;
        }

        FanOutNotificationRecipientsJob::dispatch(
            (int) $this->record->getKey(),
            $this->recipientMode,
            $this->recipientUserId,
            (int) $actor->getKey(),
        )->afterCommit();
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
