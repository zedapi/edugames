<?php

namespace App\Services\Games\Projection;

final readonly class ProjectionEligibility
{
    public const REASON_NOT_OFFERED = 'not_offered';

    public const REASON_TOO_FEW_ITEMS = 'too_few_items';

    public const REASON_TOO_FEW_COMPATIBLE_ITEMS = 'too_few_compatible_items';

    public const REASON_DEGENERATE_ANSWERS = 'degenerate_answers';

    public const REASON_BUCKET_COUNT_OUT_OF_RANGE = 'bucket_count_out_of_range';

    public const REASON_NO_VALID_BOARD_SHAPE = 'no_valid_board_shape';

    public const REASON_WEAKER_ANSWER_PROTECTION = 'weaker_answer_protection';

    private function __construct(
        public bool $allowed,
        public ?string $reason = null,
    ) {}

    public static function allow(): self
    {
        return new self(true);
    }

    public static function deny(string $reason): self
    {
        return new self(false, $reason);
    }
}
