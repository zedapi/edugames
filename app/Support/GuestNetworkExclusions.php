<?php

namespace App\Support;

use App\Services\Auth\IpLocationService;
use Illuminate\Http\Request;

class GuestNetworkExclusions
{
    public function __construct(
        private readonly IpLocationService $locations,
    ) {}

    public function excludes(?Request $request): bool
    {
        $excluded = array_map('intval', (array) config('edugames.analytics.guest_excluded_asns', []));
        $ip = trim((string) $request?->ip());

        if ($excluded === [] || $ip === '') {
            return false;
        }

        $asn = $this->locations->asn($ip);

        return $asn !== null && in_array($asn, $excluded, true);
    }
}
