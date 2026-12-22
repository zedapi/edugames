<?php

use App\Enums\MailSendResult;
use App\Jobs\ImportGoogleProfileAvatar;
use App\Models\MediaAsset;
use App\Models\Profile;
use App\Models\User;
use App\Services\Auth\GooglePlaceholderAvatarDetector;
use App\Services\Auth\GoogleProfileAvatarService;
use App\Services\Auth\WelcomeMailService;
use App\Services\Profile\ProfileAvatarService;
use App\Support\GoogleAvatarUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    publishLegalArchive();
    Storage::fake('local');
    $GLOBALS['google_avatar_ledgers'] = [];
});

afterEach(function (): void {
    foreach ($GLOBALS['google_avatar_ledgers'] ?? [] as $ledger) {
        @unlink($ledger);
    }
});

function googleAvatarPng(string $background, string $foreground, bool $silhouette = false): string
{
    $image = imagecreatetruecolor(512, 512);
    $hex = fn (string $value): int => imagecolorallocate(
        $image,
        (int) hexdec(substr($value, 1, 2)),
        (int) hexdec(substr($value, 3, 2)),
        (int) hexdec(substr($value, 5, 2)),
    );

    imagefill($image, 0, 0, $hex($background));

    if ($silhouette) {
        imagefilledellipse($image, 256, 200, 180, 180, $hex($foreground));
        imagefilledellipse($image, 256, 520, 420, 360, $hex($foreground));
    } else {
        imagefilledrectangle($image, 200, 150, 240, 360, $hex($foreground));
        imagefilledrectangle($image, 200, 320, 330, 360, $hex($foreground));
    }

    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

function googleAvatarJpeg(string $png): string
{
    ob_start();
    imagejpeg(imagecreatefromstring($png), null, 100);

    return (string) ob_get_clean();
}

function googleAvatarPhoto(): string
{
    return (string) file_get_contents(base_path('tests/Fixtures/avatar-fixture.jpg'));
}

function googleAvatarLogin(string $sub, string $email, string $picture): ?int
{
    $GLOBALS['google_avatar_userinfo'] = [
        'sub' => $sub,
        'email' => $email,
        'email_verified' => true,
        'name' => 'Avatar Teacher',
        'picture' => $picture,
    ];

    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'google-access-token',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
        ]),
        'https://www.googleapis.com/oauth2/v3/userinfo' => fn () => Http::response($GLOBALS['google_avatar_userinfo']),
        'https://lh3.googleusercontent.com/*' => Http::response(googleAvatarPhoto(), 200, ['Content-Type' => 'image/jpeg']),
    ]);

    test()->withSession(['auth.google_state' => 'google-state'])
        ->withCookie('locale', 'uz')
        ->get('/auth/google/callback?state=google-state&code=google-code')
        ->assertRedirect('/uz/dashboard');

    $userId = auth()->id();
    auth()->logout();

    return $userId;
}

function googleAvatarImport(): void
{
    Queue::assertPushed(ImportGoogleProfileAvatar::class, 1);
    Queue::pushed(ImportGoogleProfileAvatar::class)->first()->handle(app(GoogleProfileAvatarService::class));
}

function googleAvatarRequests(): int
{
    return Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'googleusercontent.com'))->count();
}

function googleAvatarLedger(): string
{
    $ledger = (string) tempnam(sys_get_temp_dir(), 'avatar-ledger-');
    $GLOBALS['google_avatar_ledgers'][] = $ledger;

    return $ledger;
}

/**
 * @return list<array<string, string>>
 */
function googleAvatarLedgerRows(string $path): array
{
    $lines = array_values(array_filter(explode("\n", (string) file_get_contents($path))));
    $header = explode("\t", array_shift($lines));

    return array_map(fn (string $line): array => array_combine($header, explode("\t", $line)), $lines);
}

function oversizedPng(int $width, int $height): string
{
    $chunk = fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

    return "\x89PNG\r\n\x1a\n"
        .$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
        .$chunk('IDAT', (string) gzcompress(str_repeat("\0", 1024)))
        .$chunk('IEND', '');
}

function legacyGoogleAvatar(User $user, string $picture): MediaAsset
{
    $profile = app(ProfileAvatarService::class)->updateFromBinary(
        $user,
        googleAvatarPhoto(),
        'google-avatar.jpg',
        'image/jpeg',
        ['source' => 'google', 'source_picture' => $picture, 'source_provider_id' => 'sub-'.$user->getKey()],
    );

    return $profile->avatar ?? throw new RuntimeException('avatar not stored');
}

it('imports a new google avatar once from the 512px variant', function (): void {
    $this->mock(WelcomeMailService::class)->shouldReceive('send')->andReturn(MailSendResult::Sent);

    Queue::fake();
    googleAvatarLogin('google-512', 'avatar.512@example.com', 'https://lh3.googleusercontent.com/a/ACg8ocFirst=s96-c');
    googleAvatarImport();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://lh3.googleusercontent.com/a/ACg8ocFirst=s512-c');

    $profile = User::query()->where('email', 'avatar.512@example.com')->firstOrFail()->profile()->with('avatar')->firstOrFail();

    expect($profile->google_avatar_imported_at)->not->toBeNull()
        ->and($profile->avatar?->metadata['source_size'] ?? null)->toBe(512)
        ->and($profile->avatar?->metadata['source_picture'] ?? null)->toBe('https://lh3.googleusercontent.com/a/ACg8ocFirst=s96-c');
});

it('never re-downloads the google avatar when google changes the picture', function (): void {
    $this->mock(WelcomeMailService::class)->shouldReceive('send')->andReturn(MailSendResult::Sent);

    Queue::fake();
    googleAvatarLogin('google-change', 'avatar.change@example.com', 'https://lh3.googleusercontent.com/a/ACg8ocOld=s96-c');
    googleAvatarImport();
    $avatarId = User::query()->where('email', 'avatar.change@example.com')->firstOrFail()->profile?->avatar_media_id;
    expect($avatarId)->not->toBeNull();

    Queue::fake();
    googleAvatarLogin('google-change', 'avatar.change@example.com', 'https://lh3.googleusercontent.com/a/ACg8ocNew=s96-c');
    googleAvatarImport();

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'ACg8ocNew'));

    expect(googleAvatarRequests())->toBe(0)
        ->and(User::query()->where('email', 'avatar.change@example.com')->firstOrFail()->profile?->avatar_media_id)->toBe($avatarId);
});

it('does not bring a google avatar back after the user removed it', function (): void {
    $this->mock(WelcomeMailService::class)->shouldReceive('send')->andReturn(MailSendResult::Sent);

    Queue::fake();
    googleAvatarLogin('google-removed', 'avatar.removed@example.com', 'https://lh3.googleusercontent.com/a/ACg8ocGone=s96-c');
    googleAvatarImport();
    $user = User::query()->where('email', 'avatar.removed@example.com')->firstOrFail();
    app(ProfileAvatarService::class)->delete($user);

    Queue::fake();
    googleAvatarLogin('google-removed', 'avatar.removed@example.com', 'https://lh3.googleusercontent.com/a/ACg8ocGone=s96-c');
    googleAvatarImport();

    expect(googleAvatarRequests())->toBe(0)
        ->and($user->fresh()->profile?->avatar_media_id)->toBeNull();
});

it('leaves an avatar the user uploaded alone on a google sign-in', function (): void {
    $this->mock(WelcomeMailService::class)->shouldReceive('send')->andReturn(MailSendResult::Sent);

    $user = User::factory()->create(['email' => 'avatar.own@example.com', 'email_verified_at' => now()]);
    $own = app(ProfileAvatarService::class)->updateFromBinary($user, googleAvatarPhoto(), 'me.jpg', 'image/jpeg')->avatar_media_id;

    googleAvatarLogin('google-own', 'avatar.own@example.com', 'https://lh3.googleusercontent.com/a/ACg8ocOwn=s96-c');

    expect(googleAvatarRequests())->toBe(0)
        ->and($user->fresh()->profile?->avatar_media_id)->toBe($own);
});

it('recognises google letter and silhouette placeholders and nothing else', function (): void {
    $detector = new GooglePlaceholderAvatarDetector;

    expect($detector->isPlaceholder(googleAvatarPng('#C2185B', '#FFFFFF')))->toBeTrue()
        ->and($detector->isPlaceholder(googleAvatarPng('#0288D1', '#FFFFFF')))->toBeTrue()
        ->and($detector->isPlaceholder(googleAvatarPng('#A0C3FF', '#4374E0', silhouette: true)))->toBeTrue()
        ->and($detector->isPlaceholder(googleAvatarPng('#4C5E5B', '#FFFFFF')))->toBeFalse()
        ->and($detector->isPlaceholder(googleAvatarPng('#C2185B', '#FFD600')))->toBeFalse()
        ->and($detector->isPlaceholder(googleAvatarJpeg(googleAvatarPng('#C2185B', '#FFFFFF'))))->toBeFalse()
        ->and($detector->isPlaceholder(googleAvatarPhoto()))->toBeFalse()
        ->and($detector->isPlaceholder((string) file_get_contents(base_path('tests/Fixtures/avatar-fixture.png'))))->toBeFalse();
});

it('replaces 96px google avatars, removes placeholders and keeps avatars google no longer serves', function (): void {
    $placeholderUser = User::factory()->create();
    $photoUser = User::factory()->create();
    $goneUser = User::factory()->create();
    $placeholder = legacyGoogleAvatar($placeholderUser, 'https://lh3.googleusercontent.com/a/ACg8ocLetter=s96-c');
    $photo = legacyGoogleAvatar($photoUser, 'https://lh3.googleusercontent.com/a/ACg8ocPhoto=s96-c');
    $gone = legacyGoogleAvatar($goneUser, 'https://lh3.googleusercontent.com/a/ACg8ocGone=s96-c');

    Http::fake([
        'https://lh3.googleusercontent.com/a/ACg8ocLetter=s512-c' => Http::response(googleAvatarPng('#7B1FA2', '#FFFFFF'), 200, ['Content-Type' => 'image/png']),
        'https://lh3.googleusercontent.com/a/ACg8ocPhoto=s512-c' => Http::response(googleAvatarPhoto(), 200, ['Content-Type' => 'image/jpeg']),
        'https://lh3.googleusercontent.com/a/ACg8ocGone=s512-c' => Http::response('<html>Error 400</html>', 400, ['Content-Type' => 'text/html']),
    ]);

    $this->artisan('avatars:google-cleanup', ['--sleep-ms' => 0, '--ledger' => googleAvatarLedger()])->assertSuccessful();

    expect(Profile::query()->whereNotNull('google_avatar_imported_at')->count())->toBe(0)
        ->and($placeholderUser->fresh()->profile?->avatar_media_id)->toBe($placeholder->getKey());

    $ledger = googleAvatarLedger();
    $this->artisan('avatars:google-cleanup', ['--sleep-ms' => 0, '--apply' => true, '--ledger' => $ledger])->assertSuccessful();

    expect(collect(googleAvatarLedgerRows($ledger))->pluck('outcome', 'media_asset_id')->all())->toBe([
        (string) $placeholder->getKey() => 'placeholder_removed',
        (string) $photo->getKey() => 'replaced',
        (string) $gone->getKey() => 'dead',
    ])
        ->and(collect(googleAvatarLedgerRows($ledger))->firstWhere('outcome', 'placeholder_removed')['source_picture'] ?? null)->toBe('https://lh3.googleusercontent.com/a/ACg8ocLetter=s96-c')
        ->and(fileperms($ledger) & 0777)->toBe(0640);

    $photoProfile = $photoUser->fresh()->profile()->with('avatar')->firstOrFail();

    expect($placeholderUser->fresh()->profile?->avatar_media_id)->toBeNull()
        ->and($placeholderUser->fresh()->profile?->google_avatar_imported_at)->not->toBeNull()
        ->and($photoProfile->avatar_media_id)->not->toBe($photo->getKey())
        ->and($photoProfile->avatar?->metadata['source_size'] ?? null)->toBe(512)
        ->and($photoProfile->google_avatar_imported_at)->not->toBeNull()
        ->and($goneUser->fresh()->profile?->avatar_media_id)->toBe($gone->getKey())
        ->and($goneUser->fresh()->profile?->google_avatar_imported_at)->not->toBeNull();

    $requests = googleAvatarRequests();

    $this->artisan('avatars:google-cleanup', ['--sleep-ms' => 0, '--apply' => true, '--ledger' => googleAvatarLedger()])->assertSuccessful();

    expect(googleAvatarRequests())->toBe($requests);
});

it('stops on a google rate limit and leaves the remaining profiles for the next run', function (): void {
    $first = User::factory()->create();
    $second = User::factory()->create();
    legacyGoogleAvatar($first, 'https://lh3.googleusercontent.com/a/ACg8ocBusyOne=s96-c');
    legacyGoogleAvatar($second, 'https://lh3.googleusercontent.com/a/ACg8ocBusyTwo=s96-c');

    Http::fake([
        'https://lh3.googleusercontent.com/*' => Http::response('', 429),
    ]);

    $this->artisan('avatars:google-cleanup', ['--sleep-ms' => 0, '--apply' => true, '--ledger' => googleAvatarLedger()])->assertFailed();

    expect(Profile::query()->whereNotNull('google_avatar_imported_at')->count())->toBe(0)
        ->and(googleAvatarRequests())->toBe(1);
});

it('keeps a removed legacy google avatar removed at the next google sign-in', function (): void {
    $this->mock(WelcomeMailService::class)->shouldReceive('send')->andReturn(MailSendResult::Sent);

    $user = User::factory()->create(['email' => 'avatar.legacy@example.com', 'email_verified_at' => now()]);
    legacyGoogleAvatar($user, 'https://lh3.googleusercontent.com/a/ACg8ocLegacy=s96-c');
    app(ProfileAvatarService::class)->delete($user);

    googleAvatarLogin('google-legacy', 'avatar.legacy@example.com', 'https://lh3.googleusercontent.com/a/ACg8ocLegacy=s96-c');

    expect(googleAvatarRequests())->toBe(0)
        ->and($user->fresh()->profile?->avatar_media_id)->toBeNull();
});

it('leaves an avatar the user uploaded while the cleanup was fetching', function (string $picture, string $body, string $type): void {
    $user = User::factory()->create();
    legacyGoogleAvatar($user, 'https://lh3.googleusercontent.com/a/'.$picture.'=s96-c');
    $uploaded = null;

    Http::fake([
        'https://lh3.googleusercontent.com/*' => function () use ($user, $body, $type, &$uploaded) {
            $uploaded = app(ProfileAvatarService::class)->updateFromBinary($user, googleAvatarPhoto(), 'mine.jpg', 'image/jpeg')->avatar_media_id;

            return Http::response($body === 'letter' ? googleAvatarPng('#5D4037', '#FFFFFF') : googleAvatarPhoto(), 200, ['Content-Type' => $type]);
        },
    ]);

    $ledger = googleAvatarLedger();
    $this->artisan('avatars:google-cleanup', ['--sleep-ms' => 0, '--apply' => true, '--ledger' => $ledger])->assertSuccessful();

    expect($user->fresh()->profile?->avatar_media_id)->toBe($uploaded)
        ->and(googleAvatarLedgerRows($ledger)[0]['outcome'] ?? null)->toBe('changed');
})->with([
    'placeholder' => ['ACg8ocRaceLetter', 'letter', 'image/png'],
    'photo' => ['ACg8ocRacePhoto', 'photo', 'image/jpeg'],
]);

it('refuses to decode an image larger than an avatar', function (): void {
    expect((new GooglePlaceholderAvatarDetector)->isPlaceholder(oversizedPng(20000, 20000)))->toBeFalse();
});

it('sizes every google avatar url shape and records the size only when it was requested', function (): void {
    expect(GoogleAvatarUrl::sized('https://lh3.googleusercontent.com/a-/AOh14GhRiS=s96-c'))->toBe('https://lh3.googleusercontent.com/a-/AOh14GhRiS=s512-c')
        ->and(GoogleAvatarUrl::sized('https://lh5.googleusercontent.com/-x/AAAAAAAAAAI/AAAAAAAAAAA/y/s96-c/photo.jpg?sz=50'))->toBe('https://lh5.googleusercontent.com/-x/AAAAAAAAAAI/AAAAAAAAAAA/y/s512-c/photo.jpg')
        ->and(GoogleAvatarUrl::requestsFetchSize(GoogleAvatarUrl::sized('https://lh5.googleusercontent.com/-x/AAAAAAAAAAI/AAAAAAAAAAA/y/photo.jpg')))->toBeFalse();

    $this->mock(WelcomeMailService::class)->shouldReceive('send')->andReturn(MailSendResult::Sent);

    Queue::fake();
    googleAvatarLogin('google-path', 'avatar.path@example.com', 'https://lh3.googleusercontent.com/-x/AAAAAAAAAAI/AAAAAAAAAAA/y/photo.jpg');
    googleAvatarImport();

    $avatar = User::query()->where('email', 'avatar.path@example.com')->firstOrFail()->profile()->with('avatar')->firstOrFail()->avatar;

    expect($avatar)->not->toBeNull()
        ->and($avatar?->metadata['source_size'] ?? null)->toBeNull();
});

it('stops on a google refusal and settles only pictures google no longer has', function (): void {
    $blocked = User::factory()->create();
    $missing = User::factory()->create();
    legacyGoogleAvatar($missing, 'https://lh3.googleusercontent.com/a/ACg8ocMissing=s96-c');
    legacyGoogleAvatar($blocked, 'https://lh3.googleusercontent.com/a/ACg8ocBlocked=s96-c');

    Http::fake([
        'https://lh3.googleusercontent.com/a/ACg8ocMissing=s512-c' => Http::response('', 404),
        'https://lh3.googleusercontent.com/a/ACg8ocBlocked=s512-c' => Http::response('', 403),
    ]);

    $this->artisan('avatars:google-cleanup', ['--sleep-ms' => 0, '--apply' => true, '--ledger' => googleAvatarLedger()])->assertFailed();

    expect($missing->fresh()->profile?->google_avatar_imported_at)->not->toBeNull()
        ->and($blocked->fresh()->profile?->google_avatar_imported_at)->toBeNull()
        ->and($blocked->fresh()->profile?->avatar_media_id)->not->toBeNull();
});

it('refuses a google picture larger than an avatar before decoding it', function (): void {
    $this->mock(WelcomeMailService::class)->shouldReceive('send')->andReturn(MailSendResult::Sent);

    $user = User::factory()->create();
    legacyGoogleAvatar($user, 'https://lh3.googleusercontent.com/-x/AAAAAAAAAAI/AAAAAAAAAAA/y/huge.jpg');

    Http::fake([
        'https://lh3.googleusercontent.com/*' => Http::response(oversizedPng(6000, 6000), 200, ['Content-Type' => 'image/png']),
    ]);

    $this->artisan('avatars:google-cleanup', ['--sleep-ms' => 0, '--apply' => true, '--ledger' => googleAvatarLedger()])->assertSuccessful();

    expect($user->fresh()->profile?->google_avatar_imported_at)->not->toBeNull();

    googleAvatarLogin('google-huge', 'avatar.huge@example.com', 'https://lh3.googleusercontent.com/-x/AAAAAAAAAAI/AAAAAAAAAAA/y/huge.jpg');

    expect(User::query()->where('email', 'avatar.huge@example.com')->firstOrFail()->profile?->avatar_media_id)->toBeNull();
});

it('steps past a profile google keeps refusing when asked to', function (): void {
    $refused = User::factory()->create();
    $next = User::factory()->create();
    legacyGoogleAvatar($refused, 'https://lh3.googleusercontent.com/a/ACg8ocRefused=s96-c');
    legacyGoogleAvatar($next, 'https://lh3.googleusercontent.com/a/ACg8ocNext=s96-c');

    Http::fake([
        'https://lh3.googleusercontent.com/a/ACg8ocRefused=s512-c' => Http::response('', 403),
        'https://lh3.googleusercontent.com/a/ACg8ocNext=s512-c' => Http::response(googleAvatarPhoto(), 200, ['Content-Type' => 'image/jpeg']),
    ]);

    $this->artisan('avatars:google-cleanup', ['--sleep-ms' => 0, '--apply' => true, '--ledger' => googleAvatarLedger(), '--after-id' => $refused->fresh()->profile?->getKey()])->assertSuccessful();

    expect($next->fresh()->profile?->google_avatar_imported_at)->not->toBeNull()
        ->and($refused->fresh()->profile?->google_avatar_imported_at)->toBeNull();
});

it('queues the google avatar import and fetches no avatar during the sign-in that creates the account', function (): void {
    $this->mock(WelcomeMailService::class)->shouldReceive('send')->andReturn(MailSendResult::Sent);
    Queue::fake();

    $userId = googleAvatarLogin('google-queued', 'avatar.queued@example.com', 'https://lh3.googleusercontent.com/a/ACg8ocQueued=s96-c');

    Queue::assertPushed(ImportGoogleProfileAvatar::class, 1);
    Queue::assertPushed(ImportGoogleProfileAvatar::class, fn (ImportGoogleProfileAvatar $job): bool => $job->userId === $userId
        && $job->pictureUrl === 'https://lh3.googleusercontent.com/a/ACg8ocQueued=s96-c'
        && $job->providerId === 'google-queued');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'googleusercontent.com'));
});

it('still signs in a new account when the avatar import cannot be queued', function (): void {
    $this->mock(WelcomeMailService::class)->shouldReceive('send')->andReturn(MailSendResult::Sent);
    config()->set('queue.default', 'no-such-queue');
    Log::spy();

    $userId = googleAvatarLogin('google-outage', 'avatar.outage@example.com', 'https://lh3.googleusercontent.com/a/ACg8ocOutage=s96-c');

    expect($userId)->not->toBeNull()
        ->and($userId)->toBe(User::query()->where('email', 'avatar.outage@example.com')->value('id'))
        ->and(googleAvatarRequests())->toBe(0);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => $message === 'google.oauth.post_login_side_effect_failed')->once();
});

it('still signs a one tap visitor in when the avatar import cannot be queued', function (): void {
    $user = User::factory()->create(['email' => 'avatar.tap@example.com', 'email_verified_at' => now()]);
    config()->set('edugames.google.client_id', 'google-client-id.apps.googleusercontent.com');
    config()->set('queue.default', 'no-such-queue');
    Log::spy();

    Http::fake([
        'https://www.googleapis.com/oauth2/v1/certs' => Http::response([], 200),
        'https://oauth2.googleapis.com/tokeninfo*' => Http::response([
            'iss' => 'https://accounts.google.com',
            'aud' => 'google-client-id.apps.googleusercontent.com',
            'sub' => 'google-tap-outage',
            'email' => $user->email,
            'email_verified' => 'true',
            'name' => 'Avatar Teacher',
            'picture' => 'https://lh3.googleusercontent.com/a/ACg8ocTap=s96-c',
            'nonce' => 'one-tap-nonce',
            'exp' => now()->addMinutes(5)->timestamp,
            'iat' => now()->subMinute()->timestamp,
        ]),
    ]);

    $this->withSession(['auth.google_one_tap_nonces' => ['one-tap-nonce' => now()->addMinutes(10)->timestamp]])
        ->withCookie('locale', 'uz')
        ->postJson('/auth/google/one-tap', ['credential' => 'google-one-tap-id-token', 'locale' => 'uz'])
        ->assertOk()
        ->assertJsonPath('redirect', '/uz/dashboard');

    $this->assertAuthenticatedAs($user);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => $message === 'google.oauth.post_login_side_effect_failed')->once();
});

it('imports the google avatar when the queued job runs', function (): void {
    $user = User::factory()->create();

    Http::fake([
        'https://lh3.googleusercontent.com/*' => Http::response(googleAvatarPhoto(), 200, ['Content-Type' => 'image/jpeg']),
    ]);

    (new ImportGoogleProfileAvatar((int) $user->getKey(), 'https://lh3.googleusercontent.com/a/ACg8ocJob=s96-c', 'google-job'))
        ->handle(app(GoogleProfileAvatarService::class));

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://lh3.googleusercontent.com/a/ACg8ocJob=s512-c');

    $profile = $user->fresh()->profile()->with('avatar')->firstOrFail();

    expect($profile->google_avatar_imported_at)->not->toBeNull()
        ->and($profile->avatar?->metadata['source_size'] ?? null)->toBe(512)
        ->and($profile->avatar?->metadata['source_picture'] ?? null)->toBe('https://lh3.googleusercontent.com/a/ACg8ocJob=s96-c')
        ->and($profile->avatar?->metadata['source_provider_id'] ?? null)->toBe('google-job');
});

it('does nothing when the queued job finds no user', function (): void {
    Http::fake();
    $profiles = Profile::query()->count();

    (new ImportGoogleProfileAvatar(999999, 'https://lh3.googleusercontent.com/a/ACg8ocNobody=s96-c', 'google-nobody'))
        ->handle(app(GoogleProfileAvatarService::class));

    Http::assertNothingSent();

    expect(MediaAsset::query()->count())->toBe(0)
        ->and(Profile::query()->count())->toBe($profiles);
});
