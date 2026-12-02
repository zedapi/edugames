<?php

namespace App\Policies;

use App\Models\PromoCode;
use App\Models\User;
use App\Policies\Concerns\ChecksAdminAccess;
use Illuminate\Auth\Access\Response;

class PromoCodePolicy
{
    use ChecksAdminAccess;

    public function viewAny(User $user): bool
    {
        return $this->hasPermission($user, config('admin.permissions.payments_manage'));
    }

    public function view(User $user, PromoCode $promoCode): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, PromoCode $promoCode): bool
    {
        return $this->viewAny($user);
    }

    public function delete(User $user, PromoCode $promoCode): Response|bool
    {
        if (! $this->viewAny($user)) {
            return false;
        }

        return $this->hasRedemptions($promoCode)
            ? Response::deny(__('admin.promocodes.errors.delete_has_redemptions'))
            : Response::allow();
    }

    public function deleteAny(User $user): bool
    {
        return $this->viewAny($user);
    }

    private function hasRedemptions(PromoCode $promoCode): bool
    {
        $loadedCount = $promoCode->getAttribute('redemptions_count');

        return $loadedCount === null
            ? $promoCode->redemptions()->exists()
            : (int) $loadedCount > 0;
    }
}
