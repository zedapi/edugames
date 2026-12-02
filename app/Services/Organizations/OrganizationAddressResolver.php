<?php

namespace App\Services\Organizations;

use App\Models\Country;
use App\Models\District;
use App\Models\Region;
use Illuminate\Validation\ValidationException;

/**
 * Reference data exists for Uzbekistan only, so the country decides whether the
 * address is picked from selects or typed freely. A text label is always stored, and
 * nothing downstream may join to `regions` to render an address: a renamed district
 * must never rewrite an issued invoice.
 */
class OrganizationAddressResolver
{
    public function hasReferenceData(?Country $country): bool
    {
        if (! $country instanceof Country) {
            return false;
        }

        return in_array(
            strtoupper((string) $country->code),
            array_map('strtoupper', (array) config('organizations.reference_address_countries', [])),
            true,
        );
    }

    public function countryHasReferenceData(?int $countryId): bool
    {
        if ($countryId === null) {
            return false;
        }

        return $this->hasReferenceData(Country::query()->find($countryId));
    }

    /**
     * @param  array{country_id?:int|null, region_id?:int|null, district_id?:int|null, region_label?:string|null, district_label?:string|null}  $input
     * @return array{country_id:int|null, region_id:int|null, district_id:int|null, region_label:string, district_label:string}
     */
    public function resolve(array $input, ?string $locale = null): array
    {
        $countryId = $this->intOrNull($input['country_id'] ?? null);
        $locale = $locale ?: app()->getLocale();

        if (! $this->countryHasReferenceData($countryId)) {
            return [
                'country_id' => $countryId,
                'region_id' => null,
                'district_id' => null,
                'region_label' => $this->text($input['region_label'] ?? null),
                'district_label' => $this->text($input['district_label'] ?? null),
            ];
        }

        $regionId = $this->intOrNull($input['region_id'] ?? null);
        $districtId = $this->intOrNull($input['district_id'] ?? null);

        $region = $regionId === null ? null : Region::query()->find($regionId);
        if (! $region instanceof Region) {
            throw ValidationException::withMessages([
                'region_id' => __('organization.errors.region_required'),
            ]);
        }

        $district = $districtId === null ? null : District::query()->find($districtId);
        if (! $district instanceof District || (int) $district->region_id !== (int) $region->getKey()) {
            throw ValidationException::withMessages([
                'district_id' => __('organization.errors.district_mismatch'),
            ]);
        }

        return [
            'country_id' => $countryId,
            'region_id' => (int) $region->getKey(),
            'district_id' => (int) $district->getKey(),
            'region_label' => $this->referenceName($region->name_uz, $region->name_oz, $region->name_ru, $locale),
            'district_label' => $this->referenceName($district->name_uz, $district->name_oz, $district->name_ru, $locale),
        ];
    }

    /**
     * The reference tables carry three names for five locales: ru reads name_ru,
     * the Cyrillic Uzbek script reads name_oz, everything else falls back to name_uz.
     */
    public function referenceName(string $nameUz, ?string $nameOz, ?string $nameRu, string $locale): string
    {
        $locale = strtolower(trim($locale));

        return match (true) {
            $locale === 'ru' && filled($nameRu) => (string) $nameRu,
            $locale === 'oz' && filled($nameOz) => (string) $nameOz,
            default => $nameUz,
        };
    }

    private function text(mixed $value): string
    {
        return mb_substr(trim((string) $value), 0, 120);
    }

    private function intOrNull(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }
}
