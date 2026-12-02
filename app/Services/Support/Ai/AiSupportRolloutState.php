<?php

namespace App\Services\Support\Ai;

use App\Models\AiSupportRollout;

final readonly class AiSupportRolloutState
{
    /**
     * @param  list<string>  $categoriesLive
     */
    public function __construct(
        public string $mode,
        public int $percentage,
        public array $categoriesLive,
        public int $epoch,
        public bool $fallbackEnabled,
        public bool $counselApproved,
        public bool $allowlistOnly = false,
    ) {}

    public static function off(): self
    {
        return new self(AiSupportRollout::MODE_OFF, 0, [], 0, false, false);
    }

    /**
     * Before counsel's approval only the allowlisted test accounts may reach the provider.
     */
    public function admits(int $userId): bool
    {
        return ! $this->allowlistOnly || in_array($userId, AiSupportConfig::qaUserIds(), true);
    }

    public function atLeast(string $mode): bool
    {
        return AiSupportRollout::rank($this->mode) >= AiSupportRollout::rank($mode);
    }
}
