<?php

namespace App\Services\Announcements;

use App\Models\Announcement;
use App\Models\AnnouncementDismissal;
use App\Models\User;
use App\Support\NotificationLink;
use Illuminate\Database\Eloquent\Builder;

class AnnouncementService
{
    /**
     * @return array<string, mixed>|null
     */
    public function activeFor(User $user): ?array
    {
        $announcement = Announcement::query()
            ->published()
            ->whereDoesntHave(
                'dismissals',
                fn (Builder $query): Builder => $query->where('user_id', $user->getKey()),
            )
            ->orderByDesc('id')
            ->first();

        return $announcement instanceof Announcement
            ? $this->present($announcement)
            : null;
    }

    public function dismiss(User $user, Announcement $announcement): void
    {
        AnnouncementDismissal::query()->updateOrCreate(
            [
                'announcement_id' => $announcement->getKey(),
                'user_id' => $user->getKey(),
            ],
            ['dismissed_at' => now()],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Announcement $announcement): array
    {
        $type = in_array($announcement->type, Announcement::TYPES, true) ? $announcement->type : 'info';
        $linkUrl = NotificationLink::toSafeHref($announcement->link_url);
        $linkLabel = trim($announcement->translate('link_label'));

        return [
            'id' => (int) $announcement->getKey(),
            'type' => $type,
            'title' => $announcement->translate('title'),
            'body' => $announcement->translate('body'),
            'linkUrl' => $linkUrl,
            'linkLabel' => $linkLabel !== '' ? $linkLabel : __('dashboard.announcement_open'),
            'linkExternal' => $linkUrl !== null && NotificationLink::opensInNewTab($linkUrl),
            'dismissible' => $announcement->is_dismissible,
            'dismissUrl' => $announcement->is_dismissible
                ? route('api.me.announcements.dismiss', ['announcement' => $announcement->getKey()])
                : null,
            'dismissFailedMessage' => __('dashboard.announcement_dismiss_failed'),
        ];
    }
}
