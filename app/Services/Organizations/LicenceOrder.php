<?php

namespace App\Services\Organizations;

use App\Models\OrganizationInvoice;
use App\Models\OrganizationLicenceEntry;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Services\Billing\CheckoutService;
use Illuminate\Support\Carbon;

/**
 * What one payment or one grant buys. `parts` is null on an order written before the
 * seats carried the ends they were priced for.
 */
final readonly class LicenceOrder
{
    /**
     * @param  list<array{seats: int, ends_at: Carbon|null, total_minor: int}>|null  $parts
     */
    public function __construct(
        public string $kind,
        public int $seats,
        public int $months = 0,
        public ?int $unitPriceMinor = null,
        public ?int $totalMinor = null,
        public ?array $parts = null,
        public ?Carbon $orderedAt = null,
        public ?int $paymentId = null,
        public ?int $invoiceId = null,
        public ?int $adminId = null,
        public ?string $grantKey = null,
    ) {}

    /**
     * @param  array<string, mixed>  $quote
     */
    public static function period(array $quote, ?int $planMonths, ?int $adminId = null, ?string $grantKey = null): self
    {
        return new self(
            kind: OrganizationLicenceEntry::KIND_PERIOD,
            seats: (int) ($quote['seats'] ?? 0),
            months: self::months($quote['duration_months'] ?? null, $planMonths),
            unitPriceMinor: isset($quote['unit_price_minor']) ? (int) $quote['unit_price_minor'] : null,
            totalMinor: isset($quote['total_gross_minor']) ? (int) $quote['total_gross_minor'] : null,
            adminId: $adminId,
            grantKey: $grantKey,
        );
    }

    public static function fromIntent(PaymentIntent $intent, ?Payment $payment = null): self
    {
        $intent->loadMissing('plan');
        $metadata = (array) $intent->metadata;
        $addedSeats = (int) data_get($metadata, 'added_seats', 0);
        $addsSeats = data_get($metadata, 'licence_action') === CheckoutService::LICENCE_ACTION_ADD_SEATS && $addedSeats > 0;
        $unitPriceMinor = data_get($metadata, 'unit_price_minor');
        $parts = data_get($metadata, 'seat_parts');

        return new self(
            kind: $addsSeats ? OrganizationLicenceEntry::KIND_SEATS : OrganizationLicenceEntry::KIND_PERIOD,
            seats: $addsSeats ? $addedSeats : (int) $intent->seats,
            months: $addsSeats ? 0 : self::months(data_get($metadata, 'duration_months'), $intent->plan?->duration_months),
            unitPriceMinor: $unitPriceMinor === null ? null : (int) $unitPriceMinor,
            totalMinor: (int) $intent->amount_minor,
            parts: $addsSeats && is_array($parts) && $parts !== [] ? self::storedParts($parts) : null,
            orderedAt: $intent->created_at === null ? null : Carbon::instance($intent->created_at),
            paymentId: $payment === null ? null : (int) $payment->getKey(),
        );
    }

    public static function fromInvoice(OrganizationInvoice $invoice, ?Payment $payment): self
    {
        $invoice->loadMissing('licence.plan');

        return new self(
            kind: OrganizationLicenceEntry::KIND_PERIOD,
            seats: (int) $invoice->seats,
            months: self::months($invoice->duration_months, $invoice->licence?->plan?->duration_months),
            unitPriceMinor: (int) $invoice->unit_price_minor,
            totalMinor: (int) $invoice->total_minor,
            orderedAt: $invoice->issued_at,
            paymentId: $payment === null ? null : (int) $payment->getKey(),
            invoiceId: (int) $invoice->getKey(),
        );
    }

    public function isPaid(): bool
    {
        return $this->paymentId !== null || $this->invoiceId !== null;
    }

    public function withSeats(int $seats): self
    {
        return new self(
            $this->kind,
            $seats,
            $this->months,
            $this->unitPriceMinor,
            $this->totalMinor,
            $this->parts,
            $this->orderedAt,
            $this->paymentId,
            $this->invoiceId,
            $this->adminId,
            $this->grantKey,
        );
    }

    public static function months(mixed $ordered, mixed $planMonths): int
    {
        return (int) $ordered > 0 ? (int) $ordered : ((int) $planMonths > 0 ? (int) $planMonths : 12);
    }

    /**
     * @param  array<int, mixed>  $parts
     * @return list<array{seats: int, ends_at: Carbon|null, total_minor: int}>
     */
    private static function storedParts(array $parts): array
    {
        return array_values(array_map(static fn (mixed $part): array => [
            'seats' => (int) data_get($part, 'seats', 0),
            'ends_at' => filled(data_get($part, 'ends_at')) ? Carbon::parse((string) data_get($part, 'ends_at'))->setTimezone((string) config('app.timezone')) : null,
            'total_minor' => (int) data_get($part, 'total_minor', 0),
        ], $parts));
    }
}
