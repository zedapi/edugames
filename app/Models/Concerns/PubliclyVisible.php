<?php

namespace App\Models\Concerns;

use App\Support\BannedAccounts;
use Illuminate\Database\Eloquent\Builder;

trait PubliclyVisible
{
    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopePubliclyVisible(Builder $query): Builder
    {
        $query->where($query->qualifyColumn('visibility'), 'public');

        return app(BannedAccounts::class)->exclude($query, $query->qualifyColumn($this->publicOwnerColumn()));
    }

    public function isPubliclyVisible(): bool
    {
        return $this->getAttribute('visibility') === 'public' && ! $this->ownerIsBanned();
    }

    public function isHiddenByBan(): bool
    {
        return $this->getAttribute('visibility') === 'public' && $this->ownerIsBanned();
    }

    protected function publicOwnerColumn(): string
    {
        return 'user_id';
    }

    private function ownerIsBanned(): bool
    {
        $ownerId = $this->getAttribute($this->publicOwnerColumn());

        return app(BannedAccounts::class)->has($ownerId === null ? null : (int) $ownerId);
    }
}
