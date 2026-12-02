<?php

$resolvePath = static function (string $value, string $defaultFilename): string {
    $value = trim($value);

    if ($value === '') {
        return storage_path("app/geoip/{$defaultFilename}");
    }

    if (preg_match('/^(?:[A-Za-z]:[\\\\\\/]|\\\\\\\\|\\/)/', $value) === 1) {
        return $value;
    }

    return base_path(str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $value));
};

// A key present but blank in `.env` resolves to '' rather than to the default,
// so an empty value must fall through or the CA bundle fallback below is lost.
$envString = static function (string $key, string $default = ''): string {
    $value = trim((string) env($key, $default));

    return $value === '' ? trim($default) : $value;
};

$cityDatabasePath = $resolvePath((string) env('GEOIP_CITY_DATABASE_PATH', env('GEOIP_DATABASE_PATH', '')), 'GeoLite2-City.mmdb');
$countryDatabasePath = $resolvePath((string) env('GEOIP_COUNTRY_DATABASE_PATH', ''), 'GeoLite2-Country.mmdb');
$asnDatabasePath = $resolvePath((string) env('GEOIP_ASN_DATABASE_PATH', ''), 'GeoLite2-ASN.mmdb');

return [
    'city_database_path' => $cityDatabasePath,
    'database_path' => $cityDatabasePath,
    'country_database_path' => $countryDatabasePath,
    'asn_database_path' => $asnDatabasePath,

    'update' => [
        'account_id' => $envString('MAXMIND_ACCOUNT_ID'),
        'license_key' => $envString('MAXMIND_LICENSE_KEY'),
        'base_url' => rtrim($envString('MAXMIND_DOWNLOAD_URL', 'https://download.maxmind.com/geoip/databases'), '/'),
        'connect_timeout' => (int) env('MAXMIND_CONNECT_TIMEOUT', 15),
        'timeout' => (int) env('MAXMIND_TIMEOUT', 600),
        'ca_bundle' => $envString('MAXMIND_CA_BUNDLE', $envString('CDN_MEDIA_CA_BUNDLE')),
        'editions' => [
            'GeoLite2-City' => $cityDatabasePath,
            'GeoLite2-Country' => $countryDatabasePath,
            'GeoLite2-ASN' => $asnDatabasePath,
        ],
    ],
];
