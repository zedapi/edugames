<?php

namespace App\Services\Profile;

use App\Models\Country;
use App\Support\FlagIcon;
use App\Support\UserProfileData;
use Illuminate\Support\Facades\Cache;

class CountryCatalogService
{
    public function all(): array
    {
        return Cache::remember(
            'profile.country-options.v2',
            now()->addSeconds(max(60, (int) config('profile.country_options_cache_ttl_seconds', 86400))),
            function (): array {
                return Country::query()
                    ->orderBy('name')
                    ->get(['id', 'name', 'code'])
                    ->map(fn (Country $country) => [
                        'id' => (int) $country->getKey(),
                        'name' => $country->name,
                        'code' => $country->code,
                        'flag' => UserProfileData::countryFlag($country->code),
                        'flagUrl' => FlagIcon::url(code: $country->code),
                    ])
                    ->all();
            }
        );
    }
}
