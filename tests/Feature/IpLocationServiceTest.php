<?php

use App\Services\Auth\IpLocationService;

it('returns local network label for private and loopback addresses', function () {
    $service = app(IpLocationService::class);

    expect($service->label('127.0.0.1'))->toBe(__('profile.location_local_network'));
    expect($service->label('192.168.1.10'))->toBe(__('profile.location_local_network'));
});

it('returns unavailable label for public ip when database is not configured', function () {
    config()->set('geoip.database_path', storage_path('app/geoip/missing.mmdb'));
    config()->set('geoip.city_database_path', storage_path('app/geoip/missing.mmdb'));
    config()->set('geoip.country_database_path', storage_path('app/geoip/missing.mmdb'));

    $service = app(IpLocationService::class);

    expect($service->label('8.8.8.8'))->toBe(__('profile.location_unavailable'));
});

it('returns no network for a private address and logs a missing ASN database once', function () {
    config()->set('geoip.asn_database_path', storage_path('app/geoip/missing-asn.mmdb'));
    \Illuminate\Support\Facades\Log::spy();
    (new ReflectionProperty(IpLocationService::class, 'asnFailureReported'))->setValue(null, false);

    $first = new IpLocationService;
    $second = new IpLocationService;

    expect($first->asn('192.168.1.10'))->toBeNull()
        ->and($first->asn('8.8.8.8'))->toBeNull()
        ->and($second->asn('8.8.4.4'))->toBeNull();

    \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')
        ->with('geoip.asn_lookup_unavailable', ['exception' => 'missing_database'])
        ->once();
});
