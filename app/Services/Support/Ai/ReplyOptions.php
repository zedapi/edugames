<?php

namespace App\Services\Support\Ai;

final readonly class ReplyOptions
{
    private function __construct(
        public bool $notifyStaff,
        public bool $aiTurn,
        public bool $shadowDraft,
    ) {}

    public static function staff(): self
    {
        return new self(true, false, false);
    }

    public static function shadow(): self
    {
        return new self(true, false, true);
    }

    public static function aiTurn(): self
    {
        return new self(false, true, false);
    }

    /**
     * The handoff already sent the one staff notification through notifyStaffOnce().
     */
    public static function handedOff(): self
    {
        return new self(false, false, false);
    }
}
