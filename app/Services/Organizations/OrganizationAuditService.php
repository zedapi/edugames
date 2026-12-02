<?php

namespace App\Services\Organizations;

use App\Models\Organization;
use App\Models\OrganizationAuditLog;

class OrganizationAuditService
{
    /**
     * Append-only seat / licence / invoice trail. The context carries identifiers
     * and counts only — never a name, e-mail, phone or bank requisite.
     *
     * @param  array<string, mixed>  $context
     */
    public function record(
        Organization|int $organization,
        string $action,
        ?int $actorUserId = null,
        ?int $targetUserId = null,
        array $context = [],
    ): OrganizationAuditLog {
        return OrganizationAuditLog::query()->create([
            'organization_id' => $organization instanceof Organization
                ? (int) $organization->getKey()
                : $organization,
            'actor_user_id' => $actorUserId ?: auth()->id(),
            'target_user_id' => $targetUserId,
            'action' => $action,
            'context' => $context === [] ? null : $context,
            'created_at' => now(),
        ]);
    }
}
