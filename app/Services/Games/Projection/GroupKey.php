<?php

namespace App\Services\Games\Projection;

use App\Models\ContentSet;

/**
 * A projected grouping has no stored `answer_payload.group_key`, so the key is
 * derived instead. It must be deterministic: the play payload and the check
 * endpoint each derive it independently from the same source content, and the
 * client is never trusted to supply the mapping.
 *
 * The key itself is not a secret — native grouping also ships group keys as
 * drop-target ids. What stays server-side is which element belongs to which
 * key, exactly as in `GamePlayController::playGrouping`.
 */
final class GroupKey
{
    public static function derive(ContentSet $set, string $label): string
    {
        $normalized = mb_strtolower(trim($label));

        return 'g'.substr(hash('sha256', $set->getKey().':'.$normalized), 0, 15);
    }
}
