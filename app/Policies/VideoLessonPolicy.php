<?php

namespace App\Policies;

use App\Models\User;
use App\Models\VideoLesson;
use App\Policies\Concerns\ChecksAdminAccess;

class VideoLessonPolicy
{
    use ChecksAdminAccess;

    public function viewAny(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.content_manage'));
    }

    public function view(User $user, VideoLesson $videoLesson): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, VideoLesson $videoLesson): bool
    {
        return $this->viewAny($user);
    }

    public function delete(User $user, VideoLesson $videoLesson): bool
    {
        return $this->viewAny($user);
    }

    public function deleteAny(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function restore(User $user, VideoLesson $videoLesson): bool
    {
        return $this->viewAny($user);
    }

    public function restoreAny(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function forceDelete(User $user, VideoLesson $videoLesson): bool
    {
        return $this->viewAny($user);
    }

    public function forceDeleteAny(User $user): bool
    {
        return $this->viewAny($user);
    }
}
