<?php

use App\Models\User;
use App\Services\Media\CdnMediaClient;
use App\Services\Media\CdnMediaException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function (): void {
    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    config()->set('edugames.media.cdn.ca_bundle', null);
});

function cdnMediaClientUser(): User
{
    $user = new User;
    $user->forceFill(['id' => 123]);

    return $user;
}

it('reproduces the documented hmac signature test vector', function (): void {
    config()->set(
        'edugames.media.cdn.hmac_secret',
        'demo-shared-secret-min-64-random-bytes-in-production-0000000000',
    );

    $signature = app(CdnMediaClient::class)->signatureFor(
        method: 'POST',
        path: '/api/v1/media/upload',
        timestamp: '1767225600',
        nonce: '3e2f8a4e-9c1d-4b6a-8f0e-5a7d2c9b1e44',
        userId: '123',
        permissions: 'media.upload,media.download',
    );

    expect($signature)->toBe('2Lh40ywEMC9d96dQVAjz8z4zifndF3B2I8ioKHe0mHo');
});

it('retries a 503 response once with a fresh nonce and timestamp', function (): void {
    Http::fake([
        'https://cdn.test/api/v1/media/upload' => Http::sequence()
            ->push(['detail' => 'scanner_unavailable'], 503)
            ->push(['data' => ['uuid' => (string) Str::uuid()]], 201),
    ]);

    app(CdnMediaClient::class)->uploadContents(
        contents: 'fake-webp-binary',
        originalName: 'photo.webp',
        mimeType: 'image/webp',
        user: cdnMediaClientUser(),
    );

    $recorded = Http::recorded();

    expect($recorded)->toHaveCount(2);

    [$firstRequest] = $recorded[0];
    [$secondRequest] = $recorded[1];

    expect($firstRequest->header('X-Edugames-Nonce')[0])
        ->not->toBe($secondRequest->header('X-Edugames-Nonce')[0])
        ->and($firstRequest->header('X-Edugames-Signature')[0])
        ->not->toBe($secondRequest->header('X-Edugames-Signature')[0]);
});

it('does not retry 4xx rejections', function (): void {
    Http::fake([
        'https://cdn.test/api/v1/media/upload' => Http::response(['detail' => 'file_too_large'], 413),
    ]);

    expect(fn () => app(CdnMediaClient::class)->uploadContents(
        contents: 'fake-webp-binary',
        originalName: 'photo.webp',
        mimeType: 'image/webp',
        user: cdnMediaClientUser(),
    ))->toThrow(\RuntimeException::class, 'cdn_media_http_413');

    Http::assertSentCount(1);
});

it('normalizes the multipart filename extension from the server detected mime type', function (): void {
    Http::fake([
        'https://cdn.test/api/v1/media/upload' => Http::response([
            'data' => [
                'uuid' => (string) Str::uuid(),
            ],
        ]),
    ]);

    app(CdnMediaClient::class)->uploadContents(
        contents: 'fake-webp-binary',
        originalName: 'renamed.jpg',
        mimeType: 'image/webp',
        user: cdnMediaClientUser(),
    );

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://cdn.test/api/v1/media/upload'
        && str_contains($request->body(), 'filename="renamed.webp"')
        && str_contains($request->body(), 'Content-Type: image/webp'));
});

it('preserves only the cdn status on json upload failures', function (): void {
    $providerSecret = 'Bearer fake-cdn-json-secret';

    Http::fake([
        'https://cdn.test/api/v1/media/upload' => Http::response([
            'detail' => $providerSecret,
        ], 422),
    ]);

    try {
        app(CdnMediaClient::class)->uploadContents(
            contents: 'fake-webp-binary',
            originalName: 'renamed.jpg',
            mimeType: 'image/webp',
            user: cdnMediaClientUser(),
        );
        $this->fail('Expected the CDN rejection to throw.');
    } catch (RuntimeException $exception) {
        expect($exception)->toBeInstanceOf(CdnMediaException::class)
            ->and($exception->getMessage())->toBe('cdn_media_http_422')
            ->and($exception->httpStatus())->toBe(422)
            ->and($exception->getCode())->toBe(422)
            ->and($exception->isClientRejection())->toBeTrue()
            ->and($exception->safeReason())->toBe('cdn_media_http_422')
            ->and($exception->getPrevious())->toBeNull()
            ->and(serialize($exception))->not->toContain($providerSecret);
    }
});

it('discards plain cdn response bodies on upload failures', function (): void {
    $providerSecret = 'https://cdn.test/private?signature=fake-cdn-body-secret';

    Http::fake([
        'https://cdn.test/api/v1/media/upload' => Http::response($providerSecret, 502),
    ]);

    expect(fn () => app(CdnMediaClient::class)->uploadContents(
        contents: 'fake-webp-binary',
        originalName: 'renamed.jpg',
        mimeType: 'image/webp',
        user: cdnMediaClientUser(),
    ))->toThrow(RuntimeException::class, 'cdn_media_http_502');
});

it('classifies only cdn 4xx statuses as client rejections', function (int $status, bool $rejected): void {
    Http::fake([
        'https://cdn.test/api/v1/media/upload' => Http::response([], $status),
    ]);

    try {
        app(CdnMediaClient::class)->uploadContents(
            contents: 'fake-webp-binary',
            originalName: 'photo.webp',
            mimeType: 'image/webp',
            user: cdnMediaClientUser(),
        );
        $this->fail('Expected the CDN failure to throw.');
    } catch (CdnMediaException $exception) {
        expect($exception->getCode())->toBe($status)
            ->and($exception->isClientRejection())->toBe($rejected);
    }
})->with([
    'lowest client status' => [400, true],
    'payload too large' => [413, true],
    'rate limited' => [429, true],
    'highest client status' => [499, true],
    'internal error' => [500, false],
    'bad gateway' => [502, false],
]);

it('replaces exhausted cdn connection exceptions with a stable failure', function (): void {
    $transportSecret = 'Bearer fake-cdn-transport-secret';
    $previousSecret = 'https://cdn.test/private?signature=fake-cdn-previous-secret';

    Http::fake(fn (): never => throw new \Illuminate\Http\Client\ConnectionException(
        $transportSecret,
        28,
        new RuntimeException($previousSecret),
    ));

    try {
        app(CdnMediaClient::class)->uploadContents(
            contents: 'fake-webp-binary',
            originalName: 'renamed.jpg',
            mimeType: 'image/webp',
            user: cdnMediaClientUser(),
        );
        $this->fail('Expected the exhausted CDN request to throw.');
    } catch (RuntimeException $exception) {
        expect($exception)->toBeInstanceOf(CdnMediaException::class)
            ->and($exception->getMessage())->toBe('cdn_media_transport_failed')
            ->and($exception->httpStatus())->toBeNull()
            ->and($exception->getCode())->toBe(0)
            ->and($exception->isClientRejection())->toBeFalse()
            ->and($exception->safeReason())->toBe('cdn_media_transport_failed')
            ->and($exception->getPrevious())->toBeNull()
            ->and(serialize($exception))->not->toContain($transportSecret)
            ->and(serialize($exception))->not->toContain($previousSecret);
    }
});

it('rejects non edugames cdn hosts in production', function (): void {
    $originalEnvironment = app()->environment();
    app()['env'] = 'production';

    try {
        expect(fn () => app(CdnMediaClient::class)->enabled())
            ->toThrow(\RuntimeException::class, 'CDN media host must be cdn.edugames.uz.');
    } finally {
        app()['env'] = $originalEnvironment;
    }
});
