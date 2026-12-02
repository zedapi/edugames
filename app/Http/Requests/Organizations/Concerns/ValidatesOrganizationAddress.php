<?php

namespace App\Http\Requests\Organizations\Concerns;

use App\Services\Organizations\OrganizationAddressResolver;

trait ValidatesOrganizationAddress
{
    /**
     * Reference selects are required only where reference data exists; forcing a
     * German school to invent a region produces garbage.
     *
     * @return array<string, mixed>
     */
    protected function addressRules(): array
    {
        $hasReference = app(OrganizationAddressResolver::class)
            ->countryHasReferenceData($this->integerOrNull('country_id'));

        return [
            'country_id' => ['nullable', 'integer', 'exists:countries,id'],
            'region_id' => [$hasReference ? 'required' : 'nullable', 'integer', 'exists:regions,id'],
            'district_id' => [$hasReference ? 'required' : 'nullable', 'integer', 'exists:districts,id'],
            'region_label' => [$hasReference ? 'nullable' : 'required', 'string', 'max:120'],
            'district_label' => [$hasReference ? 'nullable' : 'required', 'string', 'max:120'],
        ];
    }

    private function integerOrNull(string $key): ?int
    {
        $value = $this->input($key);

        return $value === null || $value === '' ? null : (int) $value;
    }
}
