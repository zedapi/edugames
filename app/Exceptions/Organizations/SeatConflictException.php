<?php

namespace App\Exceptions\Organizations;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seat state conflicts always answer 409 — never 200 for a failure. The reason code
 * is a stable contract for the console and the API, and the human message is
 * resolved from `organization.errors.*` in the caller's locale.
 */
class SeatConflictException extends RuntimeException
{
    public const NO_FREE_SEAT = 'no_free_seat';

    public const ALREADY_SEATED = 'already_seated';

    public const REJOIN_COOLDOWN = 'rejoin_cooldown';

    public const LICENCE_INACTIVE = 'licence_inactive';

    public const SEATS_BELOW_USED = 'seats_below_used';

    public const SEATS_OVER_LIMIT = 'seats_over_limit';

    public const PAYMENT_NOT_RETURNED = 'payment_not_returned';

    public const SCHOOL_SUSPENDED = 'organization_suspended';

    public const SCHOOL_CLOSED = 'organization_closed';

    public const PERIOD_TOO_LONG = 'period_too_long';

    public const NEXT_YEAR_PAID = 'next_year_paid';

    public const PRICED_TERM_PASSED = 'priced_term_passed';

    public const PAYMENT_UNDER_REVIEW = 'payment_under_review';

    public const PAYMENT_RETURNED = 'payment_returned';

    public const PROCESSING_FAILED = 'processing_failed';

    public const LICENCE_MISMATCH = 'licence_mismatch';

    public const SEAT_NOT_HELD = 'seat_not_held';

    public const SEAT_SUSPENDED = 'seat_suspended';

    public const PROVIDER_RENEWING = 'provider_renewing';

    public const PROVIDER_RENEWING_MEMBER = 'provider_renewing_member';

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public readonly string $reason,
        public readonly array $context = [],
    ) {
        parent::__construct('Organization seat conflict: '.$reason);
    }

    public static function of(string $reason, array $context = []): self
    {
        return new self($reason, $context);
    }

    public function translatedMessage(): string
    {
        return __('organization.errors.'.$this->reason, $this->context);
    }

    public function render(Request $request): Response
    {
        $payload = [
            'message' => $this->translatedMessage(),
            'reason' => $this->reason,
        ];

        if ($request->expectsJson()) {
            return new JsonResponse($payload, Response::HTTP_CONFLICT);
        }

        return back()->withErrors(['seats' => $payload['message']]);
    }
}
