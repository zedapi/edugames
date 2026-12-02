<?php

use App\Services\Auth\IpLocationService;
use App\Support\RequestCountry;
use Illuminate\Http\Request;

final class RequestCountryFakeLookup extends IpLocationService
{
    public int $calls = 0;

    public function __construct(private readonly array $byIp) {}

    public function details(string $ipAddress): array
    {
        $this->calls++;

        if (! array_key_exists($ipAddress, $this->byIp)) {
            throw new RuntimeException('lookup failed');
        }

        return $this->byIp[$ipAddress];
    }
}

function rcResolver(array $byIp): array
{
    $lookup = new RequestCountryFakeLookup($byIp);
    app()->instance(IpLocationService::class, $lookup);

    return [new RequestCountry, $lookup];
}

it('returns the two-letter country of a resolvable address', function (): void {
    [$resolver] = rcResolver(['203.0.113.7' => ['country_code' => 'us']]);

    expect($resolver->forIp('203.0.113.7'))->toBe('US');
});

it('is unresolved for an empty or missing address without consulting the lookup', function (): void {
    [$resolver, $lookup] = rcResolver([]);

    expect($resolver->forIp(''))->toBe('')
        ->and($resolver->forIp('   '))->toBe('')
        ->and($resolver->forIp(null))->toBe('')
        ->and($lookup->calls)->toBe(0);
});

it('fails open to unresolved when the lookup throws', function (): void {
    [$resolver] = rcResolver([]);

    expect($resolver->forIp('198.51.100.9'))->toBe(RequestCountry::UNRESOLVED);
});

it('fails open to unresolved for a code that is not two letters', function (): void {
    [$resolver] = rcResolver([
        '198.51.100.1' => ['country_code' => null],
        '198.51.100.2' => ['country_code' => 'USA'],
        '198.51.100.3' => ['country_code' => 'U'],
        '198.51.100.4' => ['country_code' => 'U1'],
        '198.51.100.5' => [],
    ]);

    expect($resolver->forIp('198.51.100.1'))->toBe('')
        ->and($resolver->forIp('198.51.100.2'))->toBe('')
        ->and($resolver->forIp('198.51.100.3'))->toBe('')
        ->and($resolver->forIp('198.51.100.4'))->toBe('')
        ->and($resolver->forIp('198.51.100.5'))->toBe('');
});

it('memoises every address, including the unresolved ones', function (): void {
    [$resolver, $lookup] = rcResolver(['203.0.113.7' => ['country_code' => 'HK']]);

    expect($resolver->forIp('203.0.113.7'))->toBe('HK')
        ->and($resolver->forIp('203.0.113.7'))->toBe('HK')
        ->and($resolver->forIp('192.0.2.1'))->toBe('')
        ->and($resolver->forIp('192.0.2.1'))->toBe('')
        ->and($lookup->calls)->toBe(2);
});

it('reads the address from a request and is unresolved without one', function (): void {
    [$resolver] = rcResolver(['203.0.113.7' => ['country_code' => 'UZ']]);
    $request = Request::create('/uz', 'GET', [], [], [], ['REMOTE_ADDR' => '203.0.113.7']);

    expect($resolver->forRequest($request))->toBe('UZ')
        ->and($resolver->forRequest(null))->toBe('');
});

it('reads the lookup the container currently holds, not the one it started with', function (): void {
    [$resolver] = rcResolver(['203.0.113.7' => ['country_code' => 'UZ']]);

    expect($resolver->forIp('203.0.113.7'))->toBe('UZ');

    app()->instance(IpLocationService::class, new RequestCountryFakeLookup([]));

    expect($resolver->forIp('198.51.100.7'))->toBe(RequestCountry::UNRESOLVED);
});
