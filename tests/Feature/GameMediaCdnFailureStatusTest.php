<?php

use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Games\GameContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.fail_open', false);
    config()->set('edugames.media.cdn.base_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    config()->set('edugames.media.cdn.ca_bundle', null);
    config()->set('edugames.media.cdn.poll_ready_attempts', 0);
});

function gameMediaCdnFailureLogs(): Closure
{
    $logged = [];
    $log = Log::spy();
    $log->shouldReceive('debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency', 'log', 'write')
        ->andReturnUsing(function (mixed ...$arguments) use (&$logged): void {
            $logged[] = (string) json_encode($arguments, JSON_UNESCAPED_SLASHES);
        });
    $log->shouldReceive('channel')->andReturnSelf();

    return function () use (&$logged): string {
        return implode("\n", $logged);
    };
}

it('answers a CDN rejection of an uploaded game image with an image validation error', function (string $endpoint, int $status): void {
    $providerSecret = 'Bearer fake-cdn-rejection-secret';
    Http::fake([
        'https://cdn.test/api/v1/media/upload' => Http::response(['detail' => $providerSecret], $status),
    ]);
    $logs = gameMediaCdnFailureLogs();

    $response = $this->actingAs(User::factory()->create())
        ->post($endpoint, [
            'image' => UploadedFile::fake()->image('cover.png', 640, 480),
        ], ['Accept' => 'application/json']);

    $response->assertStatus(422)
        ->assertJsonPath('errors.image.0', __('uploads.image_upload_failed'));

    expect($response->getContent())->not->toContain($providerSecret)
        ->and($logs())->toContain('"code":'.$status)
        ->and($logs())->toContain('cdn_media_http_'.$status)
        ->and($logs())->not->toContain($providerSecret)
        ->and(MediaAsset::query()->count())->toBe(0);
})->with([
    'question image, payload too large' => ['/uz/games/questions/image/upload', 413],
    'question image, unprocessable' => ['/uz/games/questions/image/upload', 422],
    'cover image, payload too large' => ['/uz/games/cover-image/upload', 413],
    'cover image, unprocessable' => ['/uz/games/cover-image/upload', 422],
]);

it('answers a CDN server failure of an uploaded game image as temporarily unavailable', function (string $endpoint, int $status): void {
    $providerSecret = 'https://cdn.test/private?signature=fake-cdn-outage-secret';
    Http::fake([
        'https://cdn.test/api/v1/media/upload' => Http::response($providerSecret, $status),
    ]);
    $logs = gameMediaCdnFailureLogs();

    $response = $this->actingAs(User::factory()->create())
        ->post($endpoint, [
            'image' => UploadedFile::fake()->image('cover.png', 640, 480),
        ], ['Accept' => 'application/json']);

    $response->assertStatus(503)
        ->assertJsonPath('message', __('uploads.image_upload_failed'))
        ->assertJsonMissingPath('errors');

    expect($response->getContent())->not->toContain($providerSecret)
        ->and($logs())->toContain('"code":'.$status)
        ->and($logs())->not->toContain($providerSecret)
        ->and(MediaAsset::query()->count())->toBe(0);
})->with([
    'question image, bad gateway' => ['/uz/games/questions/image/upload', 502],
    'cover image, bad gateway' => ['/uz/games/cover-image/upload', 502],
    'cover image, internal error' => ['/uz/games/cover-image/upload', 500],
]);

it('answers a non-CDN upload failure with a chained cause as temporarily unavailable', function (string $endpoint, string $method): void {
    $games = Mockery::mock(GameContentService::class);
    $games->shouldReceive($method)
        ->once()
        ->andThrow(new RuntimeException('cdn_media_upload_failed', 422, new LogicException('unrelated cause')));
    app()->instance(GameContentService::class, $games);

    $this->actingAs(User::factory()->create())
        ->post($endpoint, [
            'image' => UploadedFile::fake()->image('cover.png', 640, 480),
        ], ['Accept' => 'application/json'])
        ->assertStatus(503)
        ->assertJsonMissingPath('errors');
})->with([
    'question image' => ['/uz/games/questions/image/upload', 'uploadTemporaryQuestionImage'],
    'cover image' => ['/uz/games/cover-image/upload', 'uploadTemporaryCoverImage'],
]);
