<?php

namespace App\Services\Organizations;

use App\Models\OrganizationLicenceEntry;
use Illuminate\Support\Carbon;

final readonly class LicenceTerm
{
    public function __construct(
        public ?OrganizationLicenceEntry $period,
        public ?OrganizationLicenceEntry $next,
        public int $seats,
        public int $totalPriceMinor,
        public ?Carbon $endsAt,
    ) {}

    public function announcement(): string
    {
        $given = $this->period?->granted_by_admin_id !== null && $this->period->payment_id === null;

        return __('organization.console.billing.'.($given ? 'next_period_given' : 'next_period_paid'), [
            'seats' => $this->seats,
            'date' => $this->period?->starts_at?->format('d.m.Y') ?? '—',
        ]);
    }
}
