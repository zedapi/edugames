<?php

use App\Models\MediaAsset;
use App\Models\OnlineQuizQuestion;
use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

const GRANT_SECRET = 'room-media-grant-secret';

beforeEach(function (): void {
    Storage::fake('local');
    config()->set('edugames.online_quiz.token_secret', GRANT_SECRET);
    config()->set('edugames.online_quiz.media_grant_ttl_seconds', 10800);
});

/**
 * The wire format `realtime/lib/socket-token.cjs` → `buildRoomMediaGrant()` produces. Its own test
 * (`realtime/tests/room-media-grant.test.cjs`) asserts the minter emits exactly these fields.
 */
function roomGrantFor(int $subjectId, array $overrides = []): string
{
    $now = now()->timestamp;

    $payload = array_replace([
        'iat' => $now,
        'exp' => $now + 10800,
        'nonce' => bin2hex(random_bytes(8)),
        'aud' => 'online-quiz',
        'purpose' => 'room-media',
        'subject' => $subjectId,
    ], $overrides);

    $part = rtrim(strtr(base64_encode((string) json_encode($payload)), '+/', '-_'), '=');

    return $part.'.'.hash_hmac('sha256', $part, $overrides['__secret'] ?? GRANT_SECRET);
}

function roomGrantPrivateSubject(User $owner): OnlineQuizSubject
{
    return OnlineQuizSubject::query()->create([
        'user_id' => $owner->getKey(),
        'name' => 'Private subject',
        'slug' => 'private-subject-'.Str::random(6),
        'language' => 'uz',
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'is_active' => true,
    ]);
}

function roomGrantLocalAsset(User $owner, string $kind, string $path): MediaAsset
{
    Storage::disk('local')->put($path, 'img');

    return MediaAsset::query()->create([
        'user_id' => $owner->getKey(),
        'uuid' => (string) Str::uuid(),
        'disk' => 'local',
        'path' => $path,
        'original_name' => basename($path),
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => $kind,
    ]);
}

function roomGrantSubjectWithCover(User $owner): array
{
    $asset = roomGrantLocalAsset($owner, GameContentService::COVER_IMAGE_KIND, 'covers/room.webp');
    $subject = roomGrantPrivateSubject($owner);
    $subject->forceFill(['cover_media_id' => $asset->getKey()])->save();

    return [$subject, $asset];
}

function roomGrantSubjectWithQuestionImage(User $owner): array
{
    $asset = roomGrantLocalAsset($owner, 'online-quiz-question-image', 'questions/room.webp');
    $subject = roomGrantPrivateSubject($owner);

    OnlineQuizQuestion::query()->create([
        'subject_id' => $subject->getKey(),
        'image_media_id' => $asset->getKey(),
        'question_text' => 'Bu nima?',
        'option_a' => 'A',
        'option_b' => 'B',
        'option_c' => 'C',
        'option_d' => 'D',
        'correct_option' => 0,
    ]);

    return [$subject, $asset];
}

it('lets a room player read the cover of a private subject', function (): void {
    [$subject, $asset] = roomGrantSubjectWithCover(User::factory()->create());

    $response = $this->get('/uz/images/'.$asset->uuid.'?g='.roomGrantFor((int) $subject->getKey()));

    $response->assertOk();
    expect($response->headers->get('Cache-Control'))->toContain('private');
});

it('lets a room player read a question image of a private subject', function (): void {
    [$subject, $asset] = roomGrantSubjectWithQuestionImage(User::factory()->create());

    $this->get('/uz/images/'.$asset->uuid.'?g='.roomGrantFor((int) $subject->getKey()))->assertOk();
});

it('still refuses a private cover to a stranger carrying no grant', function (): void {
    [, $asset] = roomGrantSubjectWithCover(User::factory()->create());

    $this->get('/uz/images/'.$asset->uuid)->assertNotFound();
    $this->actingAs(User::factory()->create())->get('/uz/images/'.$asset->uuid)->assertNotFound();
});

it('still refuses a private question image to a stranger carrying no grant', function (): void {
    [, $asset] = roomGrantSubjectWithQuestionImage(User::factory()->create());

    $this->get('/uz/images/'.$asset->uuid)->assertNotFound();
    $this->actingAs(User::factory()->create())->get('/uz/images/'.$asset->uuid)->assertNotFound();
});

it('refuses a grant minted for another subject, so it is not a master key', function (): void {
    $owner = User::factory()->create();
    [, $asset] = roomGrantSubjectWithCover($owner);
    $elsewhere = roomGrantPrivateSubject($owner);

    $this->get('/uz/images/'.$asset->uuid.'?g='.roomGrantFor((int) $elsewhere->getKey()))->assertNotFound();
});

it('refuses a grant whose signature was not made with the realtime secret', function (): void {
    [$subject, $asset] = roomGrantSubjectWithCover(User::factory()->create());

    $forged = roomGrantFor((int) $subject->getKey(), ['__secret' => 'not-the-secret']);

    $this->get('/uz/images/'.$asset->uuid.'?g='.$forged)->assertNotFound();
});

it('refuses a grant whose payload was edited after signing', function (): void {
    $owner = User::factory()->create();
    [$subject, $asset] = roomGrantSubjectWithCover($owner);
    $other = roomGrantPrivateSubject($owner);

    [$part, $signature] = explode('.', roomGrantFor((int) $subject->getKey()));
    $editedPayload = json_decode((string) base64_decode(strtr($part, '-_', '+/'), true), true);
    $editedPayload['subject'] = (int) $other->getKey();
    $editedPart = rtrim(strtr(base64_encode((string) json_encode($editedPayload)), '+/', '-_'), '=');

    $this->get('/uz/images/'.$asset->uuid.'?g='.$editedPart.'.'.$signature)->assertNotFound();
});

it('refuses an expired grant', function (): void {
    [$subject, $asset] = roomGrantSubjectWithCover(User::factory()->create());

    $expired = roomGrantFor((int) $subject->getKey(), ['iat' => 1, 'exp' => 2]);

    $this->get('/uz/images/'.$asset->uuid.'?g='.$expired)->assertNotFound();
});

it('refuses a grant that expires no later than it was issued', function (): void {
    [$subject, $asset] = roomGrantSubjectWithCover(User::factory()->create());
    $now = now()->timestamp;

    $backwards = roomGrantFor((int) $subject->getKey(), ['iat' => $now + 60, 'exp' => $now + 1]);

    $this->get('/uz/images/'.$asset->uuid.'?g='.$backwards)->assertNotFound();
});

it('falls back to the room hard cap, not a wider window, when the ttl key is missing', function (): void {
    [$subject, $asset] = roomGrantSubjectWithCover(User::factory()->create());

    $items = app('config')->all();
    Arr::forget($items, 'edugames.online_quiz.media_grant_ttl_seconds');
    app()->instance('config', new Repository($items));

    $now = now()->timestamp;

    $this->get('/uz/images/'.$asset->uuid.'?g='.roomGrantFor((int) $subject->getKey(), ['iat' => $now, 'exp' => $now + 10800]))->assertOk();
    $this->get('/uz/images/'.$asset->uuid.'?g='.roomGrantFor((int) $subject->getKey(), ['iat' => $now, 'exp' => $now + 10801]))->assertNotFound();
});

it('refuses a grant that claims a longer life than the configured window', function (): void {
    [$subject, $asset] = roomGrantSubjectWithCover(User::factory()->create());
    $now = now()->timestamp;

    $tooLong = roomGrantFor((int) $subject->getKey(), ['iat' => $now, 'exp' => $now + 10801]);

    $this->get('/uz/images/'.$asset->uuid.'?g='.$tooLong)->assertNotFound();
});

it('refuses a socket token presented as a media grant', function (): void {
    [$subject, $asset] = roomGrantSubjectWithCover(User::factory()->create());

    $socketShaped = roomGrantFor((int) $subject->getKey(), ['purpose' => 'socket-auth']);

    $this->get('/uz/images/'.$asset->uuid.'?g='.$socketShaped)->assertNotFound();
});

it('refuses a grant minted for another audience', function (): void {
    [$subject, $asset] = roomGrantSubjectWithCover(User::factory()->create());

    $wrongAudience = roomGrantFor((int) $subject->getKey(), ['aud' => 'online-game']);

    $this->get('/uz/images/'.$asset->uuid.'?g='.$wrongAudience)->assertNotFound();
});

it('refuses every grant while the realtime secret is unset, instead of verifying under an empty key', function (): void {
    [$subject, $asset] = roomGrantSubjectWithCover(User::factory()->create());

    // What `config/edugames.php:326` yields with ONLINE_QUIZ_TOKEN_SECRET absent
    config()->set('edugames.online_quiz.token_secret', null);

    $signedWithNoSecret = roomGrantFor((int) $subject->getKey(), ['__secret' => '']);

    $this->get('/uz/images/'.$asset->uuid.'?g='.$signedWithNoSecret)->assertNotFound();
});

it('refuses a grant whose subject is a string, which the return type would otherwise coerce', function (): void {
    [$subject, $asset] = roomGrantSubjectWithCover(User::factory()->create());

    $stringSubject = roomGrantFor((int) $subject->getKey(), ['subject' => (string) $subject->getKey()]);

    $this->get('/uz/images/'.$asset->uuid.'?g='.$stringSubject)->assertNotFound();
});

it('refuses a grant issued in the future beyond the clock-skew window', function (): void {
    [$subject, $asset] = roomGrantSubjectWithCover(User::factory()->create());
    $now = now()->timestamp;

    $future = roomGrantFor((int) $subject->getKey(), ['iat' => $now + 120, 'exp' => $now + 3000]);

    $this->get('/uz/images/'.$asset->uuid.'?g='.$future)->assertNotFound();
});

it('refuses a grant whose payload is not an object', function (): void {
    [, $asset] = roomGrantSubjectWithCover(User::factory()->create());

    $part = rtrim(strtr(base64_encode('"not-an-object"'), '+/', '-_'), '=');
    $scalarPayload = $part.'.'.hash_hmac('sha256', $part, GRANT_SECRET);

    $this->get('/uz/images/'.$asset->uuid.'?g='.$scalarPayload)->assertNotFound();
});

// Production stores quiz images CDN-backed (`CDN_MEDIA_ENABLED=true`), so this is the branch the
// origin actually takes; every case above exercises the local-disk branch instead.
function roomGrantCdnReady(): void
{
    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.base_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'cdn-secret');
    config()->set('edugames.media.cdn.ca_bundle', null);
}

function roomGrantCdnCoverSubject(User $owner, string $visibility = GameContentService::VISIBILITY_PRIVATE): array
{
    $uuid = (string) Str::uuid();

    $asset = MediaAsset::query()->create([
        'uuid' => $uuid,
        'user_id' => $owner->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.$uuid,
        'original_name' => 'cover.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 2048,
        'kind' => GameContentService::COVER_IMAGE_KIND,
        'metadata' => ['cdn' => [
            'uuid' => $uuid,
            'status' => 'ready',
            'scan_status' => 'clean',
            'unavailable_reason' => null,
            'preview_url' => 'https://cdn.test/f/'.$uuid.'.webp',
        ]],
    ]);

    $subject = OnlineQuizSubject::query()->create([
        'user_id' => $owner->getKey(),
        'name' => 'Cdn subject',
        'slug' => 'cdn-subject-'.Str::random(6),
        'language' => 'uz',
        'visibility' => $visibility,
        'cover_media_id' => $asset->getKey(),
        'is_active' => true,
    ]);

    return [$subject, $asset];
}

it('hands a room player a signed cdn url, never the permanent one', function (): void {
    roomGrantCdnReady();
    Http::fake(['https://cdn.test/api/v1/media/*/signed-url' => Http::response(
        ['data' => ['url' => 'https://cdn.test/s/room.webp?exp='.(now()->timestamp + 600).'&sig=abc']], 200,
    )]);

    [$subject, $asset] = roomGrantCdnCoverSubject(User::factory()->create());

    $response = $this->get('/uz/images/'.$asset->uuid.'?g='.roomGrantFor((int) $subject->getKey()));

    $response->assertRedirect();
    $location = (string) $response->headers->get('Location');

    expect($location)->toContain('/s/')
        ->and($location)->not->toBe((string) data_get($asset->metadata, 'cdn.preview_url'))
        ->and($response->headers->get('Cache-Control'))->toContain('private');
});

it('hands the owner the permanent cdn url, because the grant is not what admitted them', function (): void {
    roomGrantCdnReady();
    Http::fake(['https://cdn.test/api/v1/media/*/signed-url' => Http::response(['data' => ['url' => 'https://cdn.test/s/x']], 200)]);

    $owner = User::factory()->create();
    [, $asset] = roomGrantCdnCoverSubject($owner);

    $this->actingAs($owner)
        ->get('/uz/images/'.$asset->uuid)
        ->assertRedirect((string) data_get($asset->metadata, 'cdn.preview_url'));

    Http::assertNothingSent();
});

it('refuses a grant-admitted cdn read the cdn will not sign', function (): void {
    roomGrantCdnReady();
    Http::fake(['https://cdn.test/api/v1/media/*/signed-url' => Http::response(['error' => 'nope'], 500)]);

    [$subject, $asset] = roomGrantCdnCoverSubject(User::factory()->create());

    $this->get('/uz/images/'.$asset->uuid.'?g='.roomGrantFor((int) $subject->getKey()))->assertNotFound();
});

it('refuses to sign a cover the cdn has blocked, even for a room the grant admits', function (): void {
    roomGrantCdnReady();
    Http::fake(['https://cdn.test/api/v1/media/*/signed-url' => Http::response(['data' => ['url' => 'https://cdn.test/s/blocked.webp']], 200)]);

    [$subject, $asset] = roomGrantCdnCoverSubject(User::factory()->create());
    $metadata = $asset->metadata;
    $metadata['cdn']['status'] = 'failed';
    $metadata['cdn']['unavailable_reason'] = 'blocked';
    $asset->forceFill(['metadata' => $metadata])->save();

    $this->get('/uz/images/'.$asset->uuid.'?g='.roomGrantFor((int) $subject->getKey()))->assertNotFound();

    Http::assertNothingSent();
});

function roomGrantCdnQuestionSubject(User $owner): array
{
    $uuid = (string) Str::uuid();

    $asset = MediaAsset::query()->create([
        'uuid' => $uuid,
        'user_id' => $owner->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.$uuid,
        'original_name' => 'question.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 2048,
        'kind' => 'online-quiz-question-image',
        'metadata' => ['cdn' => [
            'uuid' => $uuid,
            'status' => 'ready',
            'scan_status' => 'clean',
            'unavailable_reason' => null,
            'preview_url' => 'https://cdn.test/f/'.$uuid.'.webp',
        ]],
    ]);

    $subject = roomGrantPrivateSubject($owner);

    OnlineQuizQuestion::query()->create([
        'subject_id' => $subject->getKey(),
        'image_media_id' => $asset->getKey(),
        'question_text' => 'Bu nima?',
        'option_a' => 'A',
        'option_b' => 'B',
        'option_c' => 'C',
        'option_d' => 'D',
        'correct_option' => 0,
    ]);

    return [$subject, $asset];
}

it('signs a question image for a room player too, not only the cover', function (): void {
    roomGrantCdnReady();
    Http::fake(['https://cdn.test/api/v1/media/*/signed-url' => Http::response(
        ['data' => ['url' => 'https://cdn.test/s/question.webp?exp='.(now()->timestamp + 600)]], 200,
    )]);

    [$subject, $asset] = roomGrantCdnQuestionSubject(User::factory()->create());

    $response = $this->get('/uz/images/'.$asset->uuid.'?g='.roomGrantFor((int) $subject->getKey()));

    $response->assertRedirect();
    expect((string) $response->headers->get('Location'))->toContain('/s/')
        ->and((string) $response->headers->get('Location'))->not->toBe((string) data_get($asset->metadata, 'cdn.preview_url'));
});

it('never caches the redirect longer than the signed url it points at', function (string $maker): void {
    roomGrantCdnReady();
    Http::fake(['https://cdn.test/api/v1/media/*/signed-url' => Http::response(
        ['data' => ['url' => 'https://cdn.test/s/short.webp?exp='.(now()->timestamp + 600)]], 200,
    )]);

    [$subject, $asset] = $maker === 'cover'
        ? roomGrantCdnCoverSubject(User::factory()->create())
        : roomGrantCdnQuestionSubject(User::factory()->create());

    $response = $this->get('/uz/images/'.$asset->uuid.'?g='.roomGrantFor((int) $subject->getKey()));

    $cacheControl = (string) $response->headers->get('Cache-Control');

    expect($cacheControl)->toContain('max-age=60')
        ->and($cacheControl)->toContain('private')
        ->and($cacheControl)->not->toContain('max-age=3600');
})->with(['cover', 'question image']);

it('refuses a room player when no cdn client can sign, instead of handing over the permanent url', function (string $knob): void {
    roomGrantCdnReady();
    config()->set($knob, $knob === 'edugames.media.cdn.enabled' ? false : '');
    Http::fake();

    $owner = User::factory()->create();
    [$subject, $asset] = roomGrantCdnCoverSubject($owner);

    $this->get('/uz/images/'.$asset->uuid.'?g='.roomGrantFor((int) $subject->getKey()))->assertNotFound();

    $this->actingAs($owner)
        ->get('/uz/images/'.$asset->uuid)
        ->assertRedirect((string) data_get($asset->metadata, 'cdn.preview_url'));

    Http::assertNothingSent();
})->with([
    'edugames.media.cdn.enabled',
    'edugames.media.cdn.hmac_secret',
    'edugames.media.cdn.internal_url',
]);

it('hands a public subject the permanent url and its shared cache entry, grant or no grant', function (): void {
    roomGrantCdnReady();
    Http::fake();

    [$subject, $asset] = roomGrantCdnCoverSubject(User::factory()->create(), GameContentService::VISIBILITY_PUBLIC);

    $response = $this->get('/uz/images/'.$asset->uuid.'?g='.roomGrantFor((int) $subject->getKey()));

    $response->assertRedirect((string) data_get($asset->metadata, 'cdn.preview_url'));
    expect((string) $response->headers->get('Cache-Control'))->toContain('max-age=86400');

    Http::assertNothingSent();
});

it('asks the cdn for a bounded window and refuses a url the cdn did not bound', function (): void {
    roomGrantCdnReady();
    Http::fake(['https://cdn.test/api/v1/media/*/signed-url' => Http::response(
        ['data' => ['url' => 'https://cdn.test/s/room.webp?exp='.(now()->timestamp + 600).'&sig=abc']], 200,
    )]);

    [$subject, $asset] = roomGrantCdnCoverSubject(User::factory()->create());

    $response = $this->get('/uz/images/'.$asset->uuid.'?g='.roomGrantFor((int) $subject->getKey()));

    $requested = 0;

    Http::assertSent(function ($request) use (&$requested): bool {
        $requested = (int) ($request->data()['expires_in_seconds'] ?? 0);

        return $requested === 600 && (int) ($request->data()['cache_seconds'] ?? 0) === 300;
    });

    preg_match('/max-age=(\d+)/', (string) $response->headers->get('Cache-Control'), $matches);

    expect((int) ($matches[1] ?? 0))->toBeGreaterThan(0)->toBeLessThan($requested);
});

it('still answers a room player whose read lost the mint lock', function (): void {
    roomGrantCdnReady();
    Http::fake(['https://cdn.test/api/v1/media/*/signed-url' => Http::response(
        ['data' => ['url' => 'https://cdn.test/s/room.webp?exp='.(now()->timestamp + 600).'&sig=abc']], 200,
    )]);

    [$subject, $asset] = roomGrantCdnCoverSubject(User::factory()->create());

    $held = Cache::lock('media.room-grant.'.$asset->getKey().':lock', 15);
    expect($held->get())->toBeTrue();

    $startedAt = microtime(true);

    try {
        $response = $this->get('/uz/images/'.$asset->uuid.'?g='.roomGrantFor((int) $subject->getKey()));
    } finally {
        $held->forceRelease();
    }

    // Without this the case cannot tell the timeout arm from the happy path it would take if the key changed
    expect(microtime(true) - $startedAt)->toBeGreaterThan(1.5);

    $response->assertRedirect();
    $location = (string) $response->headers->get('Location');

    expect($location)->toContain('/s/')
        ->and($location)->not->toBe((string) data_get($asset->metadata, 'cdn.preview_url'))
        ->and((string) $response->headers->get('Cache-Control'))->toContain('max-age=60');
});

it('refuses a signed url that dies before the redirect pointing at it', function (): void {
    roomGrantCdnReady();
    Http::fake(['https://cdn.test/api/v1/media/*/signed-url' => Http::response(
        ['data' => ['url' => 'https://cdn.test/s/room.webp?exp='.(now()->timestamp + 5).'&sig=abc']], 200,
    )]);

    [$subject, $asset] = roomGrantCdnCoverSubject(User::factory()->create());

    $this->get('/uz/images/'.$asset->uuid.'?g='.roomGrantFor((int) $subject->getKey()))->assertNotFound();
});

it('refuses a signed url carrying no expiry, because the expiry is the whole guard', function (): void {
    roomGrantCdnReady();
    Http::fake(['https://cdn.test/api/v1/media/*/signed-url' => Http::response(
        ['data' => ['url' => 'https://cdn.test/s/room.webp?sig=abc']], 200,
    )]);

    [$subject, $asset] = roomGrantCdnCoverSubject(User::factory()->create());

    $this->get('/uz/images/'.$asset->uuid.'?g='.roomGrantFor((int) $subject->getKey()))->assertNotFound();
});

it('stops reaching the cdn after a mint fails, so one room is not many calls', function (): void {
    roomGrantCdnReady();
    Http::fake(['https://cdn.test/api/v1/media/*/signed-url' => Http::response(['error' => 'nope'], 500)]);

    [$subject, $asset] = roomGrantCdnCoverSubject(User::factory()->create());
    $grant = roomGrantFor((int) $subject->getKey());

    foreach (range(1, 5) as $ignored) {
        $this->get('/uz/images/'.$asset->uuid.'?g='.$grant)->assertNotFound();
    }

    expect(count(Http::recorded()))->toBe(1);
});

it('refuses a keyed grant parameter instead of failing on it', function (): void {
    [$subject, $asset] = roomGrantSubjectWithCover(User::factory()->create());

    $this->get('/uz/images/'.$asset->uuid.'?g[]='.roomGrantFor((int) $subject->getKey()))->assertNotFound();
});
