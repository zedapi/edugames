<?php

namespace App\Services\Support;

use InvalidArgumentException;

final readonly class SupportTicketCreateOptions
{
    public const SOURCE_WEB = 'web';

    public const SOURCE_AI_CHAT = 'ai_chat';

    public const AI_MODE_OFF = 'off';

    public const AI_MODE_HUMAN_ONLY = 'human_only';

    public const AI_MODE_SHADOW = 'shadow';

    public const AI_MODE_LIVE = 'live';

    public function __construct(
        public string $source = self::SOURCE_WEB,
        public bool $notifyStaff = true,
        public string $aiMode = self::AI_MODE_OFF,
        public bool $allowSystemCategory = false,
        public ?string $ineligibleReason = null,
    ) {
        if (! in_array($source, [self::SOURCE_WEB, self::SOURCE_AI_CHAT], true)) {
            throw new InvalidArgumentException('Unknown support ticket source.');
        }

        if (! in_array($aiMode, [self::AI_MODE_OFF, self::AI_MODE_HUMAN_ONLY, self::AI_MODE_SHADOW, self::AI_MODE_LIVE], true)) {
            throw new InvalidArgumentException('Unknown support AI mode.');
        }

        if ($aiMode === self::AI_MODE_LIVE && $notifyStaff) {
            throw new InvalidArgumentException('A live AI ticket defers the staff notification to its handoff.');
        }

        if ($aiMode !== self::AI_MODE_LIVE && ! $notifyStaff) {
            throw new InvalidArgumentException('Only a live AI ticket may defer the staff notification.');
        }
    }

    public static function defaults(bool $allowSystemCategory = false): self
    {
        return new self(allowSystemCategory: $allowSystemCategory);
    }

    public static function humanOnly(bool $allowSystemCategory = false, ?string $reason = null): self
    {
        return new self(aiMode: self::AI_MODE_HUMAN_ONLY, allowSystemCategory: $allowSystemCategory, ineligibleReason: $reason);
    }
}
