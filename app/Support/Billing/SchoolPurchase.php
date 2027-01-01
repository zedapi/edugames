<?php

namespace App\Support\Billing;

use App\Enums\PaymentStatus;
use App\Models\OrganizationLicenceEntry;
use App\Models\Payment;
use Illuminate\Support\Carbon;

final readonly class SchoolPurchase
{
    public const RUNNING = 'running';

    public const AHEAD = 'ahead';

    public const SEATS = 'seats';

    public const RECEIVED = 'received';

    private function __construct(
        public string $kind,
        public int $seats = 0,
        public ?Carbon $startsAt = null,
        public ?Carbon $endsAt = null,
    ) {}

    public static function received(): self
    {
        return new self(self::RECEIVED);
    }

    public static function fromPayment(?Payment $payment): self
    {
        if ($payment?->status !== PaymentStatus::Paid || $payment->organizationSubscription?->isUsable() !== true) {
            return self::received();
        }

        $given = $payment->licenceEntries()->where('status', OrganizationLicenceEntry::STATUS_APPLIED)->get();
        $startsAt = $given->min('starts_at');
        $endsAt = $given->max('ends_at');

        if ($startsAt === null || $endsAt === null || $endsAt->isPast()) {
            return self::received();
        }

        return new self(
            match (true) {
                $given->contains('kind', OrganizationLicenceEntry::KIND_SEATS) => self::SEATS,
                $startsAt->isFuture() => self::AHEAD,
                default => self::RUNNING,
            },
            (int) $given->sum('seats'),
            $startsAt,
            $endsAt,
        );
    }

    public function message(?string $locale = null): string
    {
        return __('billing.result.school.'.$this->kind, ['date' => $this->startsAt?->format('d.m.Y') ?? ''], $locale);
    }
}
