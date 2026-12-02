<?php

use App\Models\ContentSet;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Media\CdnStateReconciler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.base_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    config()->set('edugames.media.cdn.ca_bundle', null);
});

function reconcileCdnAsset(array $cdn = [], array $attributes = [], int $ageMinutes = 10): MediaAsset
{
    $owner = User::factory()->create();
    $cdnUuid = (string) Str::uuid();

    $asset = MediaAsset::query()->create(array_merge([
        'uuid' => (string) Str::uuid(),
        'user_id' => $owner->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.$cdnUuid,
        'original_name' => 'cover.jpg',
        'mime_type' => 'image/jpeg',
        'size_bytes' => 1024,
        'kind' => GameContentService::COVER_IMAGE_KIND,
        'metadata' => ['cdn' => array_merge([
            'uuid' => $cdnUuid,
            'status' => 'processing',
            'scan_status' => 'pending',
            'preview_url' => null,
            'variants' => null,
        ], $cdn)],
    ], $attributes));

    DB::table('media_assets')->where('id', $asset->getKey())->update(['updated_at' => now()->subMinutes($ageMinutes)]);

    return $asset->refresh();
}

function reconcileCdnUuid(MediaAsset $asset): string
{
    return (string) data_get($asset->metadata, 'cdn.uuid');
}

function reconcileCdnReady(MediaAsset $asset, string $status = 'ready', string $scan = 'clean'): array
{
    $uuid = reconcileCdnUuid($asset);

    return ['data' => [
        'uuid' => $uuid,
        'status' => $status,
        'scan_status' => $scan,
        'preview_url' => 'https://cdn.test/f/'.$uuid.'.webp',
        'variants' => ['medium' => 'https://cdn.test/f/'.$uuid.'/medium.webp'],
    ]];
}

function reconcileCdnFake(array $byUuid): void
{
    Http::fake(function (Request $request) use ($byUuid) {
        foreach ($byUuid as $uuid => $response) {
            if (str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/media/'.$uuid)) {
                return is_callable($response) ? $response() : $response;
            }
        }

        return Http::response(['detail' => 'unexpected'], 418);
    });
}

function reconcileCdnRun(int $limit = 200): Illuminate\Testing\PendingCommand
{
    return test()->artisan('media:reconcile-cdn-state', ['--apply' => true, '--limit' => $limit]);
}

it('repairs a cover stored as processing once the CDN reports it ready, so the cover endpoint redirects', function (): void {
    $asset = reconcileCdnAsset();
    $owner = User::query()->findOrFail($asset->user_id);
    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => 'Reconciled cover',
        'type' => GameContentService::SET_TYPE,
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'language' => 'uz',
        'cover_media_id' => $asset->getKey(),
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]);

    $this->get('/uz/games/'.$set->uuid.'/cover-image?size=card')->assertNotFound();

    reconcileCdnFake([reconcileCdnUuid($asset) => Http::response(reconcileCdnReady($asset))]);

    reconcileCdnRun()->assertSuccessful();

    expect(data_get($asset->refresh()->metadata, 'cdn.status'))->toBe('ready');
    $this->get('/uz/games/'.$set->uuid.'/cover-image?size=card')
        ->assertRedirect('https://cdn.test/f/'.reconcileCdnUuid($asset).'/medium.webp');
});

it('stores every terminal CDN answer and never selects the row again', function (string $status, string $scan): void {
    $asset = reconcileCdnAsset();
    reconcileCdnFake([reconcileCdnUuid($asset) => Http::response(reconcileCdnReady($asset, $status, $scan))]);

    reconcileCdnRun()->assertSuccessful();

    expect(data_get($asset->refresh()->metadata, 'cdn.status'))->toBe($status);

    DB::table('media_assets')->where('id', $asset->getKey())->update(['updated_at' => now()->subHour()]);
    expect(app(CdnStateReconciler::class)->candidates(200, 0))->toBeEmpty();
})->with([
    'ready' => ['ready', 'clean'],
    'failed' => ['failed', 'clean'],
    'quarantined' => ['quarantined', 'infected'],
]);

it('selects a row whose stored status is missing, null or unrecognised', function (array $cdn): void {
    $asset = reconcileCdnAsset($cdn);

    expect(app(CdnStateReconciler::class)->candidates(200, 0)->modelKeys())->toBe([$asset->getKey()]);
})->with([
    'missing' => [['status' => null]],
    'unknown' => [['status' => 'transcoding']],
    'processing' => [['status' => 'processing']],
]);

it('leaves a row untouched while the CDN still reports processing', function (): void {
    $asset = reconcileCdnAsset();
    $before = $asset->updated_at;
    reconcileCdnFake([reconcileCdnUuid($asset) => Http::response(['data' => ['uuid' => reconcileCdnUuid($asset), 'status' => 'processing', 'scan_status' => 'pending']])]);

    reconcileCdnRun()->expectsOutputToContain('still_pending=1')->assertSuccessful();

    $asset->refresh();
    expect(data_get($asset->metadata, 'cdn.status'))->toBe('processing');
    expect($asset->updated_at->equalTo($before))->toBeTrue();
});

it('never writes a CDN 404, because an unknown route answers the same way', function (): void {
    $asset = reconcileCdnAsset();
    reconcileCdnFake([reconcileCdnUuid($asset) => Http::response(['detail' => 'not_found'], 404)]);

    reconcileCdnRun()->expectsOutputToContain('missing=1')->assertSuccessful();

    expect(data_get($asset->refresh()->metadata, 'cdn.status'))->toBe('processing');
});

it('continues past a refused row and logs the refusal', function (int $status): void {
    Log::spy();
    $refused = reconcileCdnAsset();
    $next = reconcileCdnAsset();
    reconcileCdnFake([
        reconcileCdnUuid($refused) => Http::response(['detail' => 'refused'], $status),
        reconcileCdnUuid($next) => Http::response(reconcileCdnReady($next)),
    ]);

    reconcileCdnRun()->expectsOutputToContain('errors=1')->assertSuccessful();

    expect(data_get($refused->refresh()->metadata, 'cdn.status'))->toBe('processing');
    expect(data_get($next->refresh()->metadata, 'cdn.status'))->toBe('ready');
    Log::shouldHaveReceived('warning')->with('cdn.media.reconcile.refused', ['media_asset_id' => $refused->getKey(), 'status' => $status])->once();
})->with(['401' => [401], '403' => [403]]);

it('continues past a row whose answer cannot be applied', function (): void {
    $broken = reconcileCdnAsset();
    $next = reconcileCdnAsset();
    reconcileCdnFake([
        reconcileCdnUuid($broken) => Http::response(['data' => 'not-an-object']),
        reconcileCdnUuid($next) => Http::response(reconcileCdnReady($next)),
    ]);

    reconcileCdnRun()->expectsOutputToContain('errors=1')->assertSuccessful();

    expect(data_get($broken->refresh()->metadata, 'cdn.status'))->toBe('processing');
    expect(data_get($next->refresh()->metadata, 'cdn.status'))->toBe('ready');
});

it('refuses an answer for a different or malformed uuid and keeps going', function (mixed $answerUuid): void {
    Log::spy();
    $asset = reconcileCdnAsset();
    $next = reconcileCdnAsset();
    $answer = reconcileCdnReady($asset);
    $answer['data']['uuid'] = $answerUuid === 'other' ? (string) Str::uuid() : $answerUuid;
    reconcileCdnFake([
        reconcileCdnUuid($asset) => Http::response($answer),
        reconcileCdnUuid($next) => Http::response(reconcileCdnReady($next)),
    ]);

    reconcileCdnRun()->expectsOutputToContain('errors=1')->assertSuccessful();

    $asset->refresh();
    expect(data_get($asset->metadata, 'cdn.status'))->toBe('processing');
    expect(data_get($asset->metadata, 'cdn.uuid'))->toBe(reconcileCdnUuid($asset));
    expect(data_get($next->refresh()->metadata, 'cdn.status'))->toBe('ready');
    Log::shouldHaveReceived('warning')->with('cdn.media.reconcile.uuid_mismatch', ['media_asset_id' => $asset->getKey()])->once();
})->with([
    'another uuid' => ['other'],
    'an object' => [['x' => 1]],
    'a number' => [42],
]);

it('accepts an answer that echoes the uuid in another case or omits it, and keeps the stored spelling', function (?string $echo): void {
    $asset = reconcileCdnAsset();
    $stored = reconcileCdnUuid($asset);
    $answer = reconcileCdnReady($asset);
    $answer['data']['uuid'] = $echo === null ? null : strtoupper($stored);
    if ($echo === null) {
        unset($answer['data']['uuid']);
    }
    reconcileCdnFake([$stored => Http::response($answer)]);

    reconcileCdnRun()->expectsOutputToContain('updated=1')->assertSuccessful();

    $asset->refresh();
    expect(data_get($asset->metadata, 'cdn.status'))->toBe('ready');
    expect(data_get($asset->metadata, 'cdn.uuid'))->toBe($stored);
})->with([
    'upper case' => ['upper'],
    'omitted' => [null],
]);

it('counts a failed write, logs only the exception class, and stops after repeated failures', function (): void {
    Log::spy();
    $assets = [reconcileCdnAsset(), reconcileCdnAsset(), reconcileCdnAsset(), reconcileCdnAsset()];
    reconcileCdnFake(collect($assets)->mapWithKeys(fn (MediaAsset $asset): array => [
        reconcileCdnUuid($asset) => Http::response(reconcileCdnReady($asset)),
    ])->all());
    MediaAsset::saving(fn () => throw new RuntimeException('write refused for https://cdn.test/f/secret'));

    reconcileCdnRun()->expectsOutputToContain('errors=3 stopped=repeated_failures')->assertFailed();

    Http::assertSentCount(3);
    expect(Cache::get(CdnStateReconciler::cursorKey()))->toBe($assets[2]->getKey());
    Log::shouldHaveReceived('warning')->with('cdn.media.reconcile.failed', ['media_asset_id' => $assets[0]->getKey(), 'exception' => RuntimeException::class])->once();
});

it('stops the run at a CDN that is rate limiting, failing or unreachable', function (int $status, string $reason): void {
    $first = reconcileCdnAsset();
    $second = reconcileCdnAsset();
    reconcileCdnFake([
        reconcileCdnUuid($first) => fn () => $status === 0
            ? throw new ConnectionException('timed out')
            : Http::response(['detail' => 'unavailable'], $status),
        reconcileCdnUuid($second) => Http::response(reconcileCdnReady($second)),
    ]);

    reconcileCdnRun()->expectsOutputToContain('stopped='.$reason)->assertFailed();

    expect(data_get($second->refresh()->metadata, 'cdn.status'))->toBe('processing');
    expect(Cache::get(CdnStateReconciler::cursorKey()))->toBe($first->getKey());
})->with([
    '429' => [429, 'http_429'],
    '500' => [500, 'http_500'],
    'connection' => [0, 'connection'],
]);

it('sends no request for rows that are terminal, recent, deleted, local or carry an invalid uuid', function (): void {
    reconcileCdnAsset(['status' => 'ready', 'scan_status' => 'clean']);
    reconcileCdnAsset(['status' => 'failed']);
    reconcileCdnAsset(['status' => 'quarantined']);
    reconcileCdnAsset(ageMinutes: 1);
    reconcileCdnAsset()->delete();
    reconcileCdnAsset(attributes: ['disk' => 'local', 'path' => 'content/covers/a.webp']);
    reconcileCdnAsset(['uuid' => 'not-a-uuid']);
    reconcileCdnAsset(['status' => 'Ready', 'scan_status' => 'clean']);
    Http::fake();

    reconcileCdnRun()->expectsOutputToContain('updated=0 still_pending=0 skipped=1 missing=0 invalid=1')->assertSuccessful();

    Http::assertNothingSent();
});

it('walks the backlog with a keyset cursor and wraps at the end', function (): void {
    $first = reconcileCdnAsset();
    $second = reconcileCdnAsset();
    $pending = fn (MediaAsset $asset) => Http::response(['data' => ['uuid' => reconcileCdnUuid($asset), 'status' => 'processing']]);
    reconcileCdnFake([reconcileCdnUuid($first) => $pending($first), reconcileCdnUuid($second) => $pending($second)]);

    reconcileCdnRun(1)->assertSuccessful();
    expect(Cache::get(CdnStateReconciler::cursorKey()))->toBe($first->getKey());

    reconcileCdnRun(1)->assertSuccessful();
    expect(Cache::get(CdnStateReconciler::cursorKey()))->toBe($second->getKey());

    reconcileCdnRun(1)->assertSuccessful();

    $paths = collect(Http::recorded())->map(fn (array $pair): string => (string) parse_url($pair[0]->url(), PHP_URL_PATH))->all();
    expect($paths)->toBe([
        '/api/v1/media/'.reconcileCdnUuid($first),
        '/api/v1/media/'.reconcileCdnUuid($second),
        '/api/v1/media/'.reconcileCdnUuid($first),
    ]);
});

it('does not overwrite a row that became terminal while the CDN was being asked', function (): void {
    $asset = reconcileCdnAsset();
    reconcileCdnFake([reconcileCdnUuid($asset) => function () use ($asset) {
        $metadata = $asset->metadata;
        $metadata['cdn']['status'] = 'failed';
        DB::table('media_assets')->where('id', $asset->getKey())->update(['metadata' => json_encode($metadata)]);

        return Http::response(['data' => ['uuid' => reconcileCdnUuid($asset), 'status' => 'processing']]);
    }]);

    reconcileCdnRun()->expectsOutputToContain('skipped=1')->assertSuccessful();

    expect(data_get($asset->refresh()->metadata, 'cdn.status'))->toBe('failed');
});

it('does nothing when the CDN is disabled or the run is a preview', function (): void {
    reconcileCdnAsset();
    Http::fake();

    $this->artisan('media:reconcile-cdn-state')->expectsOutputToContain('selected=1')->assertSuccessful();

    config()->set('edugames.media.cdn.enabled', false);
    DB::enableQueryLog();
    $this->artisan('media:reconcile-cdn-state', ['--apply' => true])->expectsOutputToContain('cdn_disabled')->assertSuccessful();

    expect(collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'media_assets')))->toBeEmpty();
    Http::assertNothingSent();
});

it('stops at the run budget and resumes from the next row', function (): void {
    $first = reconcileCdnAsset();
    $second = reconcileCdnAsset();
    reconcileCdnFake([
        reconcileCdnUuid($first) => function () use ($first) {
            test()->travel(CdnStateReconciler::RUN_BUDGET_SECONDS + 1)->seconds();

            return Http::response(['data' => ['uuid' => reconcileCdnUuid($first), 'status' => 'processing']]);
        },
        reconcileCdnUuid($second) => Http::response(reconcileCdnReady($second)),
    ]);

    reconcileCdnRun()->expectsOutputToContain('stopped=budget')->assertSuccessful();

    expect(data_get($second->refresh()->metadata, 'cdn.status'))->toBe('processing');
    expect(Cache::get(CdnStateReconciler::cursorKey()))->toBe($first->getKey());
});

it('logs one line of counts per run, without ids, uuids or urls', function (): void {
    Log::spy();
    $asset = reconcileCdnAsset();
    reconcileCdnFake([reconcileCdnUuid($asset) => Http::response(reconcileCdnReady($asset))]);

    reconcileCdnRun()->assertSuccessful();

    Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context): bool {
        return $message === 'cdn.media.reconcile'
            && array_keys($context) === ['selected', 'updated', 'still_pending', 'skipped', 'missing', 'invalid', 'errors', 'stopped_reason']
            && $context['updated'] === 1;
    })->once();
});

it('keeps a separate cursor per database', function (): void {
    $key = CdnStateReconciler::cursorKey();
    config()->set('database.connections.sqlite.database', 'other.sqlite');

    expect(CdnStateReconciler::cursorKey())->not->toBe($key);
});
