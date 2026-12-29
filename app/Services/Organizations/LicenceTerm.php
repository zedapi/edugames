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
}
