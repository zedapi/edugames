<?php

namespace App\Services\Auth;

use GeoIp2\Database\Reader;
use GeoIp2\Exception\AddressNotFoundException;
use GeoIp2\Model\City as CityModel;
use GeoIp2\Model\Country as CountryModel;
use Illuminate\Support\Facades\Log;
use Throwable;

class IpLocationService
{
    private ?Reader $cityReader = null;

    private bool $cityReaderResolved = false;

    private ?Reader $countryReader = null;

    private bool $countryReaderResolved = false;

    private ?Reader $asnReader = null;

    private bool $asnReaderResolved = false;

    private static bool $asnFailureReported = false;

    /**
     * @var array<string, int|null>
     */
    private array $asns = [];

    private array $labels = [];

    /**
     * @var array<string, array<string, mixed>>
     */
    private array $details = [];

    public function label(string $ipAddress): ?string
    {
        $ipAddress = trim($ipAddress);

        if ($ipAddress === '') {
            return null;
        }

        $cacheKey = hash('sha256', $ipAddress);

        if (array_key_exists($cacheKey, $this->labels)) {
            return $this->labels[$cacheKey];
        }

        return $this->labels[$cacheKey] = $this->resolveLabel($ipAddress);
    }

    /**
     * @return array<string, mixed>
     */
    public function details(string $ipAddress): array
    {
        $ipAddress = trim($ipAddress);

        if ($ipAddress === '') {
            return $this->emptyDetails();
        }

        $cacheKey = hash('sha256', $ipAddress);

        if (array_key_exists($cacheKey, $this->details)) {
            return $this->details[$cacheKey];
        }

        return $this->details[$cacheKey] = $this->resolveDetails($ipAddress);
    }

    public function asn(string $ipAddress): ?int
    {
        $ipAddress = trim($ipAddress);

        if ($ipAddress === '' || ! $this->isPublicIp($ipAddress)) {
            return null;
        }

        if (array_key_exists($ipAddress, $this->asns)) {
            return $this->asns[$ipAddress];
        }

        $reader = $this->asnReader();

        if ($reader === null) {
            return $this->asns[$ipAddress] = null;
        }

        try {
            $number = $reader->asn($ipAddress)->autonomousSystemNumber;
        } catch (AddressNotFoundException) {
            $number = null;
        } catch (Throwable $e) {
            $this->reportAsnFailure($e);
            $number = null;
        }

        return $this->asns[$ipAddress] = $number;
    }

    private function resolveLabel(string $ipAddress): string
    {
        return (string) ($this->resolveDetails($ipAddress)['label'] ?? __('profile.location_unavailable'));
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveDetails(string $ipAddress): array
    {
        if (! filter_var($ipAddress, FILTER_VALIDATE_IP)) {
            return $this->baseDetails(
                $ipAddress,
                label: __('profile.location_unavailable'),
                isValid: false,
            );
        }

        if (! $this->isPublicIp($ipAddress)) {
            return $this->baseDetails(
                $ipAddress,
                label: __('profile.location_local_network'),
                isPublic: false,
            );
        }

        try {
            $cityReader = $this->cityReader();

            if ($cityReader) {
                $details = $this->cityDetails($cityReader->city($ipAddress));

                if ($details !== []) {
                    return array_merge(
                        $this->baseDetails($ipAddress, label: (string) ($details['label'] ?? __('profile.location_unavailable'))),
                        $details,
                    );
                }
            }
        } catch (Throwable) {
        }

        try {
            $countryReader = $this->countryReader();

            if ($countryReader) {
                $details = $this->countryDetails($countryReader->country($ipAddress));

                if ($details !== []) {
                    return array_merge(
                        $this->baseDetails($ipAddress, label: (string) ($details['label'] ?? __('profile.location_unavailable'))),
                        $details,
                    );
                }
            }
        } catch (Throwable) {
        }

        return $this->baseDetails($ipAddress, label: __('profile.location_unavailable'));
    }

    private function formatLocation(CityModel $city): ?string
    {
        $parts = array_values(array_filter([
            $this->normalizePart($city->city->name ?? null),
            $this->normalizeSubdivision($city),
            $this->normalizePart($city->country->name ?? null),
        ]));

        $parts = array_values(array_unique($parts));

        return $parts !== [] ? implode(', ', $parts) : null;
    }

    private function formatCountry(CountryModel $country): ?string
    {
        return $this->normalizePart($country->country->name ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private function cityDetails(CityModel $city): array
    {
        $cityName = $this->normalizePart($city->city->name ?? null);
        $regionName = $this->normalizeSubdivision($city);
        $countryName = $this->normalizePart($city->country->name ?? null);
        $postalCode = $this->normalizePart($city->postal->code ?? null);
        $timezone = $this->normalizePart($city->location->timeZone ?? null);
        $countryCode = $this->normalizePart($city->country->isoCode ?? null);
        $latitude = $this->normalizeCoordinate($city->location->latitude ?? null);
        $longitude = $this->normalizeCoordinate($city->location->longitude ?? null);
        $label = $this->formatLocation($city);

        if ($label === null && $countryCode === null) {
            return [];
        }

        return [
            'label' => $label,
            'country_code' => $countryCode,
            'country_name' => $countryName,
            'region_name' => $regionName,
            'city_name' => $cityName,
            'postal_code' => $postalCode,
            'timezone' => $timezone,
            'latitude' => $latitude,
            'longitude' => $longitude,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function countryDetails(CountryModel $country): array
    {
        $countryName = $this->normalizePart($country->country->name ?? null);
        $countryCode = $this->normalizePart($country->country->isoCode ?? null);
        $label = $this->formatCountry($country);

        if ($label === null && $countryCode === null) {
            return [];
        }

        return [
            'label' => $label,
            'country_code' => $countryCode,
            'country_name' => $countryName,
            'region_name' => null,
            'city_name' => null,
            'postal_code' => null,
            'timezone' => null,
            'latitude' => null,
            'longitude' => null,
        ];
    }

    private function normalizeSubdivision(CityModel $city): ?string
    {
        $subdivision = $this->normalizePart($city->mostSpecificSubdivision->name ?? null);
        $country = $this->normalizePart($city->country->name ?? null);

        if (! $subdivision || $subdivision === $country) {
            return null;
        }

        return $subdivision;
    }

    private function normalizePart(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }

    private function normalizeCoordinate(mixed $value): ?float
    {
        return is_numeric($value) ? round((float) $value, 6) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function baseDetails(string $ipAddress = '', ?string $label = null, bool $isPublic = true, bool $isValid = true): array
    {
        return [
            'ip' => $ipAddress !== '' ? $ipAddress : null,
            'label' => $label,
            'is_valid' => $isValid,
            'is_public' => $isValid && $isPublic,
            'country_code' => null,
            'country_name' => null,
            'region_name' => null,
            'city_name' => null,
            'postal_code' => null,
            'timezone' => null,
            'latitude' => null,
            'longitude' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyDetails(): array
    {
        return $this->baseDetails();
    }

    private function isPublicIp(string $ipAddress): bool
    {
        return filter_var(
            $ipAddress,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) !== false;
    }

    private function cityReader(): ?Reader
    {
        if ($this->cityReaderResolved) {
            return $this->cityReader;
        }

        $this->cityReaderResolved = true;

        $databasePath = trim((string) (config('geoip.city_database_path') ?: config('geoip.database_path')));

        if ($databasePath === '' || ! is_file($databasePath) || ! is_readable($databasePath) || ! class_exists(Reader::class)) {
            return null;
        }

        try {
            $this->cityReader = new Reader($databasePath, $this->preferredLocales());
        } catch (Throwable) {
            $this->cityReader = null;
        }

        return $this->cityReader;
    }

    private function asnReader(): ?Reader
    {
        if ($this->asnReaderResolved) {
            return $this->asnReader;
        }

        $this->asnReaderResolved = true;
        $databasePath = trim((string) config('geoip.asn_database_path'));

        if ($databasePath === '' || ! is_file($databasePath) || ! is_readable($databasePath)) {
            $this->reportAsnFailure(null);

            return null;
        }

        try {
            $this->asnReader = new Reader($databasePath);
        } catch (Throwable $e) {
            $this->reportAsnFailure($e);
            $this->asnReader = null;
        }

        return $this->asnReader;
    }

    private function reportAsnFailure(?Throwable $e): void
    {
        if (self::$asnFailureReported) {
            return;
        }

        self::$asnFailureReported = true;
        Log::warning('geoip.asn_lookup_unavailable', ['exception' => $e === null ? 'missing_database' : $e::class]);
    }

    private function countryReader(): ?Reader
    {
        if ($this->countryReaderResolved) {
            return $this->countryReader;
        }

        $this->countryReaderResolved = true;

        $databasePath = trim((string) config('geoip.country_database_path'));

        if ($databasePath === '' || ! is_file($databasePath) || ! is_readable($databasePath) || ! class_exists(Reader::class)) {
            return null;
        }

        try {
            $this->countryReader = new Reader($databasePath, $this->preferredLocales());
        } catch (Throwable) {
            $this->countryReader = null;
        }

        return $this->countryReader;
    }

    private function preferredLocales(): array
    {
        return array_values(array_unique(array_filter([
            app()->getLocale(),
            config('app.fallback_locale'),
            'en',
            'ru',
        ])));
    }
}
