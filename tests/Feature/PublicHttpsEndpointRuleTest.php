<?php

use App\Rules\PublicHttpsEndpoint;

function pushEndpointRejected(string $url): bool
{
    $rejected = false;
    (new PublicHttpsEndpoint)->validate('endpoint', $url, function () use (&$rejected): void {
        $rejected = true;
    });

    return $rejected;
}

it('rejects private, reserved, loopback and non-https push endpoints (SSRF guard)', function (): void {
    expect(pushEndpointRejected('https://127.0.0.1/push'))->toBeTrue();
    expect(pushEndpointRejected('https://10.0.0.5/push'))->toBeTrue();
    expect(pushEndpointRejected('https://192.168.1.10/push'))->toBeTrue();
    expect(pushEndpointRejected('https://169.254.169.254/latest/meta-data'))->toBeTrue();
    expect(pushEndpointRejected('https://[::1]/push'))->toBeTrue();
    expect(pushEndpointRejected('http://8.8.8.8/push'))->toBeTrue();
});

it('accepts a public https push endpoint', function (): void {
    expect(pushEndpointRejected('https://8.8.8.8/wp/abc123'))->toBeFalse();
});

it('rejects a shared address range endpoint', function (): void {
    expect(pushEndpointRejected('https://100.64.0.1/push'))->toBeTrue()
        ->and(pushEndpointRejected('https://[::ffff:100.64.0.1]/push'))->toBeTrue();
});
