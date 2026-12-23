<?php

namespace App\Services\Billing\Refunds;

use Carbon\CarbonImmutable;

final readonly class RefundEligibility
{
    public const CODE_NOT_OWNER = 'not_owner';

    public const CODE_NOT_PAID = 'not_paid';

    public const CODE_UNSUPPORTED_METHOD = 'unsupported_method';

    public const CODE_ORGANIZATION = 'organization';

    public const CODE_ZERO_AMOUNT = 'zero_amount';

    public const CODE_PAID_AT_MISSING = 'paid_at_missing';

    public const CODE_WINDOW_EXPIRED = 'window_expired';

    public const CODE_ALREADY_REQUESTED = 'already_requested';

    public const CODE_ALLOWANCE_SPENT = 'allowance_spent';

    public const CODE_RENEWAL_ALLOWANCE_SPENT = 'renewal_allowance_spent';

    public const CODE_CARRIED_INTO_UPGRADE = 'carried_into_upgrade';

    private function __construct(
        public bool $allowed,
        public ?string $code,
        public ?CarbonImmutable $deadlineAt,
    ) {}

    public static function allow(?CarbonImmutable $deadlineAt): self
    {
        return new self(true, null, $deadlineAt);
    }

    public static function refuse(string $code, ?CarbonImmutable $deadlineAt = null): self
    {
        return new self(false, $code, $deadlineAt);
    }

    public function message(?string $locale = null): ?string
    {
        if ($this->code === null) {
            return null;
        }

        return (string) __('billing.refund_request.errors.'.$this->code, [], $locale);
    }

    /**
     * @return array{allowed: bool, code: string|null, message: string|null, deadline_at: string|null}
     */
    public function toArray(?string $locale = null): array
    {
        return [
            'allowed' => $this->allowed,
            'code' => $this->code,
            'message' => $this->message($locale),
            'deadline_at' => $this->deadlineAt?->toIso8601String(),
        ];
    }
}
