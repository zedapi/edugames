<?php

namespace App\Services\Games;

use App\Models\ContentSet;
use App\Models\OnlineQuizSubject;
use Illuminate\Support\Carbon;

final class CreationGate
{
    public const REASON_FREE_SCOPED_USED = 'free_scoped_used';

    public const REASON_MONTHLY_EXHAUSTED = 'monthly_exhausted';

    public const REASON_PLAN_EXHAUSTED = 'plan_exhausted';

    public const REASON_FAIR_USE = 'fair_use';

    /**
     * Every refusal this gate can raise, so a reason added above reaches the monetisation
     * aggregate instead of being dropped by a list restating these four (retro-13).
     */
    public const REFUSAL_REASONS = [
        self::REASON_FREE_SCOPED_USED,
        self::REASON_MONTHLY_EXHAUSTED,
        self::REASON_PLAN_EXHAUSTED,
        self::REASON_FAIR_USE,
    ];

    public const NEAR_LIMIT_THRESHOLD = 3;

    /**
     * @param  list<string>  $freeSurfacesLeft
     */
    public function __construct(
        public readonly string $surface,
        public readonly bool $allowed,
        public readonly bool $metered,
        public readonly ?string $reason,
        public readonly ?int $remaining,
        public readonly ?Carbon $renewsAt,
        public readonly ContentSet|OnlineQuizSubject|null $existingSet,
        public readonly array $freeSurfacesLeft,
        public readonly ?string $planCode,
        public readonly bool $renewsWithPlan = false,
    ) {}

    public function nearLimit(): bool
    {
        return $this->allowed
            && $this->reason === null
            && $this->renewsAt !== null
            && $this->remaining !== null
            && $this->remaining <= self::NEAR_LIMIT_THRESHOLD;
    }
}
