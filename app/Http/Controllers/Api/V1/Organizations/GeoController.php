<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Http\Controllers\Controller;
use App\Models\District;
use App\Models\Region;
use App\Services\Organizations\OrganizationAddressResolver;
use App\Support\ApiResponse;
use App\Support\QueryParam;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GeoController extends Controller
{
    public function __construct(
        private readonly OrganizationAddressResolver $addresses,
    ) {}

    public function regions(Request $request): JsonResponse
    {
        $country = strtoupper(trim(QueryParam::string($request, 'country', 'UZ')));

        if (! \in_array($country, array_map('strtoupper', (array) config('organizations.reference_address_countries', [])), true)) {
            return ApiResponse::error('reference_data_unavailable', 'organization.errors.reference_data_unavailable', 404);
        }

        $locale = app()->getLocale();

        $regions = Region::query()
            ->active()
            ->orderBy('name_uz')
            ->get(['id', 'name_uz', 'name_oz', 'name_ru'])
            ->map(fn (Region $region): array => [
                'id' => (int) $region->getKey(),
                'name' => $this->addresses->referenceName($region->name_uz, $region->name_oz, $region->name_ru, $locale),
            ])
            ->all();

        return ApiResponse::success('regions_listed', 'organization.regions_listed', ['regions' => $regions]);
    }

    public function districts(Request $request, Region $region): JsonResponse
    {
        $locale = app()->getLocale();

        $districts = District::query()
            ->active()
            ->where('region_id', $region->getKey())
            ->orderBy('name_uz')
            ->get(['id', 'name_uz', 'name_oz', 'name_ru'])
            ->map(fn (District $district): array => [
                'id' => (int) $district->getKey(),
                'name' => $this->addresses->referenceName($district->name_uz, $district->name_oz, $district->name_ru, $locale),
            ])
            ->all();

        return ApiResponse::success('districts_listed', 'organization.districts_listed', ['districts' => $districts]);
    }
}
