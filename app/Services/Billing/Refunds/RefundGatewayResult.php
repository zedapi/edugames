<?php

namespace App\Services\Billing\Refunds;

final readonly class RefundGatewayResult
{
    public const PENDING_MANUAL_REVIEW = 'pending_manual_review';

    /**
     * No gateway answers it, but the open set and the settled sum are both defined by it,
     * so the claim a refund row holds while its outcome is unknown is named here too.
     */
    public const PROCESSING = 'processing';

    public const REFUNDED = 'refunded';

    public const ABANDONED = 'abandoned';

    public function __construct(
        public string $status,
        public ?string $externalId,
        public array $payload,
    ) {}

    public static function refunded(string $externalId, array $payload = []): self
    {
        return new self(self::REFUNDED, $externalId, $payload);
    }

    public static function pending(string $reason, array $payload = []): self
    {
        return new self(self::PENDING_MANUAL_REVIEW, null, [
            'review_reason' => $reason,
            ...$payload,
        ]);
    }

    public function succeeded(): bool
    {
        return $this->status === self::REFUNDED;
    }
}
