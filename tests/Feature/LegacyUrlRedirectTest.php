<?php

use App\Models\ContentSet;
use App\Models\LegacyRedirect;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Support\LegacyRedirectMapBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeader('Accept-Language', 'uz-UZ,uz;q=0.9');
});

function legacySitemap(array $paths): string
{
    $urls = implode('', array_map(
        static fn (string $path): string => '<url><loc>https://edugames.uz'.$path.'</loc></url>',
        $paths,
    ));

    $file = tempnam(sys_get_temp_dir(), 'legacy-sitemap');
    file_put_contents(
        $file,
        '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'.$urls.'</urlset>',
    );

    return $file;
}

function legacySet(User $owner, string $slug, string $visibility = GameContentService::VISIBILITY_PUBLIC): ContentSet
{
    return ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => $slug,
        'slug' => $slug,
        'type' => GameContentService::SET_TYPE,
        'visibility' => $visibility,
        'status' => 'published',
        'language' => 'uz',
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]);
}

it('redirects a legacy teacher url to its content set', function (): void {
    $owner = User::factory()->create(['username' => 'nuriislomoltinov']);
    $set = legacySet($owner, 'english-42');

    LegacyRedirectMapBuilder::make(legacySitemap(['/nuriislomoltinov/english']))->apply();

    $this->get('/nuriislomoltinov/english')
        ->assertRedirect('/uz/games/'.$set->uuid)
        ->assertStatus(301);
});

it('folds username case, because the legacy sitemap carries capitals the import does not', function (): void {
    $owner = User::factory()->create(['username' => 'ranogul']);
    $set = legacySet($owner, 'tarix-9');

    LegacyRedirectMapBuilder::make(legacySitemap(['/Ranogul/tarix']))->apply();

    $this->get('/Ranogul/tarix')
        ->assertRedirect('/uz/games/'.$set->uuid)
        ->assertStatus(301);
});

it('recovers the slug base past the importer suffix without capturing a longer sibling', function (): void {
    $owner = User::factory()->create(['username' => 'teacher']);
    $shorter = legacySet($owner, 'ona-tili-13');
    legacySet($owner, 'ona-tili-va-adabiyot-99');

    LegacyRedirectMapBuilder::make(legacySitemap(['/teacher/ona-tili']))->apply();

    // Scoped to the path under test: the builder also maps the owner's other sets
    // under the name they answer to today, which is a different row, not a capture.
    expect(LegacyRedirect::query()->where('legacy_path', '/teacher/ona-tili')->count())->toBe(1);

    $this->get('/teacher/ona-tili')
        ->assertRedirect('/uz/games/'.$shorter->uuid)
        ->assertStatus(301);
});

it('leaves a legacy url whose set is not public at 404', function (): void {
    $owner = User::factory()->create(['username' => 'teacher']);
    legacySet($owner, 'private-7', GameContentService::VISIBILITY_PRIVATE);

    $report = LegacyRedirectMapBuilder::make(legacySitemap(['/teacher/private']))->apply();

    expect($report['resolved'])->toBe(0);

    $this->get('/teacher/private')->assertNotFound();
});

it('sends a game the owner will port later to a temporary redirect', function (): void {
    LegacyRedirectMapBuilder::make(legacySitemap([
        '/game/color-by-number/',
        '/game/routing-algorithm/',
    ]))->apply();

    $this->get('/game/color-by-number')
        ->assertRedirect('/uz/games')
        ->assertStatus(302);

    $this->get('/game/routing-algorithm')->assertNotFound();
});

it('maps the legacy game and static pages that kept an equivalent', function (string $legacy, string $target): void {
    LegacyRedirectMapBuilder::make(legacySitemap([$legacy]))->apply();

    $this->get($legacy)
        ->assertRedirect($target)
        ->assertStatus(301);
})->with([
    ['/game/kimyo/', '/uz/games/tug-of-war/chemistry'],
    ['/game/mother/', '/uz/games/tug-of-war/uz'],
    ['/game/turkish/', '/uz/games/tug-of-war/tr'],
    ['/game/fast-math/', '/uz/games/mental-arithmetic'],
    ['/game/arqon/', '/uz/games/tug-of-war/math'],
    // SEO-01: the old site indexed the host/lobby at this URL and noindexed its subject manager,
    // so the equity goes to the live page. The manager is auth-walled here and would have landed
    // a crawler on the login page.
    ['/game/online-quiz/', '/uz/games/online-quiz/live'],
    ['/haqida', '/uz/about'],
]);

/*
 * Every target this map can produce is a page a guest can actually read. A target that answers a
 * redirect spends the old site's equity on a login page, which is what `/game/online-quiz` did.
 */
it('sends no legacy URL to a page that refuses a guest', function (): void {
    $legacy = ['/game/online-quiz/', '/game/arqon/', '/game/fast-math/', '/haqida'];

    LegacyRedirectMapBuilder::make(legacySitemap($legacy))->apply();

    foreach ($legacy as $path) {
        $target = $this->get($path)->assertStatus(301)->headers->get('Location');

        expect($this->get((string) $target)->getStatusCode())
            ->toBe(200, $path.' redirects to '.$target.', which does not answer a guest');
    }
});

it('never turns a non-GET miss into a redirect', function (): void {
    $owner = User::factory()->create(['username' => 'teacher']);
    legacySet($owner, 'fizika-5');

    // The GET catch-all claims this path, so the router answers 405 before any
    // NotFoundHttpException exists. This pins the router's method refusal only;
    // the hook's own guard never runs here — the excluded-prefix test below does.
    LegacyRedirectMapBuilder::make(legacySitemap(['/teacher/fizika']))->apply();

    $response = $this->post('/teacher/fizika');

    expect($response->headers->get('Location'))->toBeNull()
        ->and($response->status())->toBe(405);

    $this->get('/teacher/fizika')->assertStatus(301);
});

it('refuses a non-GET miss inside the exception hook, where only the method guard can', function (): void {
    LegacyRedirect::query()->create([
        'legacy_path' => '/images/legacy-file',
        'target_path' => '/uz/about',
        'status_code' => 301,
        'source' => 'static',
    ]);

    // The catch-all excludes this prefix and no route claims it for any method
    // (unlike storage/, which the framework's serve route owns), so both requests
    // raise NotFoundHttpException and only the hook's method guard separates them.
    $this->get('/images/legacy-file')
        ->assertRedirect('/uz/about')
        ->assertStatus(301);

    $response = $this->post('/images/legacy-file');

    expect($response->headers->get('Location'))->toBeNull()
        ->and($response->status())->toBe(404);
});

it('carries the inbound query string across the redirect', function (): void {
    LegacyRedirectMapBuilder::make(legacySitemap(['/haqida']))->apply();

    // Re-encoded rather than passed through, so the parameters come back sorted
    // and no raw byte from the request can reach the Location header.
    $this->get('/haqida?utm_source=telegram&utm_campaign=launch')
        ->assertRedirect('/uz/about?utm_campaign=launch&utm_source=telegram')
        ->assertStatus(301);
});

it('refuses a stored target that is not a same-origin path', function (string $target): void {
    LegacyRedirect::query()->create([
        'legacy_path' => '/haqida',
        'target_path' => $target,
        'status_code' => 301,
        'source' => 'static',
    ]);

    $this->get('/haqida')->assertNotFound();
    // The backslash form is the one a browser normalizes to `//` before resolving,
    // so it leaves this origin exactly as the protocol-relative form would.
})->with(['//evil.tld/x', 'https://evil.tld/x', '//games', '/\evil.tld/x']);

it('refuses a stored status code that is not a redirect', function (): void {
    LegacyRedirect::query()->create([
        'legacy_path' => '/haqida',
        'target_path' => '/uz/about',
        'status_code' => 200,
        'source' => 'static',
    ]);

    $this->get('/haqida')->assertNotFound();
});

it('retires a redirect once its set stops resolving, without deleting the row', function (): void {
    $owner = User::factory()->create(['username' => 'teacher']);
    $set = legacySet($owner, 'fizika-5');
    $sitemap = legacySitemap(['/teacher/fizika']);

    LegacyRedirectMapBuilder::make($sitemap)->apply();
    $this->get('/teacher/fizika')->assertRedirect('/uz/games/'.$set->uuid);

    $set->forceFill(['visibility' => GameContentService::VISIBILITY_PRIVATE])->save();
    LegacyRedirectMapBuilder::make($sitemap)->apply();

    $this->get('/teacher/fizika')->assertNotFound();
    expect(LegacyRedirect::query()->where('legacy_path', '/teacher/fizika')->whereNotNull('retired_at')->exists())->toBeTrue();

    // The revive half: publish the set again and the same row comes back live.
    $set->forceFill(['visibility' => GameContentService::VISIBILITY_PUBLIC])->save();
    LegacyRedirectMapBuilder::make($sitemap)->apply();

    $this->get('/teacher/fizika')->assertRedirect('/uz/games/'.$set->uuid)->assertStatus(301);
    expect(LegacyRedirect::query()->where('legacy_path', '/teacher/fizika')->whereNull('retired_at')->exists())->toBeTrue()
        ->and(LegacyRedirect::query()->where('legacy_path', '/teacher/fizika')->count())->toBe(1);
});

it('targets the locale the content set carries, not the default one', function (): void {
    $owner = User::factory()->create(['username' => 'teacher']);
    $set = legacySet($owner, 'matematika-8');
    $set->forceFill(['language' => 'ru'])->save();

    LegacyRedirectMapBuilder::make(legacySitemap(['/teacher/matematika']))->apply();

    $this->get('/teacher/matematika')
        ->assertRedirect('/ru/games/'.$set->uuid)
        ->assertStatus(301);
});

it('applies the map from the command and reports what it wrote', function (): void {
    $this->artisan('legacy:build-redirects', [
        'source' => legacySitemap(['/haqida', '/aloqa']),
        '--apply' => true,
    ])
        ->expectsConfirmation('Apply the legacy redirect map?', 'yes')
        ->assertExitCode(0);

    expect(LegacyRedirect::query()->whereNull('retired_at')->count())->toBe(2);
    $this->get('/aloqa')->assertRedirect('/uz/contact');
});

it('never maps a public set that is not published, because canView refuses it', function (): void {
    $owner = User::factory()->create(['username' => 'teacher']);
    legacySet($owner, 'draft-3')->forceFill(['status' => 'draft'])->save();

    $report = LegacyRedirectMapBuilder::make(legacySitemap(['/teacher/draft']))->apply();

    expect($report['resolved'])->toBe(0);
    $this->get('/teacher/draft')->assertNotFound();
});

it('refuses a sitemap that declares a doctype', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'legacy-sitemap').'.xml';
    file_put_contents($file, '<urlset><!DOCTYPE urlset [<!ENTITY x SYSTEM "file:///etc/passwd">]><url><loc>https://edugames.uz/haqida</loc></url></urlset>');

    expect(fn () => LegacyRedirectMapBuilder::make($file)->preview())
        ->toThrow(RuntimeException::class);
});

it('refuses to apply a build that resolves nothing while redirects are live', function (): void {
    LegacyRedirectMapBuilder::make(legacySitemap(['/haqida']))->apply();
    expect(LegacyRedirect::query()->whereNull('retired_at')->count())->toBe(1);

    $this->artisan('legacy:build-redirects', [
        'source' => legacySitemap(['/no-such-legacy-page']),
        '--apply' => true,
    ])->assertExitCode(1);

    $this->get('/haqida')->assertRedirect('/uz/about');
});

it('reports how many live redirects a rebuild would take dark', function (): void {
    LegacyRedirectMapBuilder::make(legacySitemap(['/haqida', '/aloqa']))->apply();

    $report = LegacyRedirectMapBuilder::make(legacySitemap(['/haqida']))->preview();

    expect($report['live_rows'])->toBe(2)
        ->and($report['would_retire'])->toBe(1)
        ->and($report['live_unknown'])->toBeFalse();
});

it('counts only the rows this build retired, not every row ever retired', function (): void {
    LegacyRedirectMapBuilder::make(legacySitemap(['/haqida', '/aloqa']))->apply();

    $second = LegacyRedirectMapBuilder::make(legacySitemap(['/haqida']))->apply();
    expect($second['retired'])->toBe(1);

    // Nothing new goes dark on a rebuild of the same set, even though one row is
    // still retired from the run before it.
    $third = LegacyRedirectMapBuilder::make(legacySitemap(['/haqida']))->apply();
    expect($third['retired'])->toBe(0)
        ->and(LegacyRedirect::query()->whereNotNull('retired_at')->count())->toBe(1);
});

it('serves no legacy redirect while the map is switched off', function (): void {
    LegacyRedirectMapBuilder::make(legacySitemap(['/haqida']))->apply();

    config()->set('edugames.seo.legacy_redirects', false);

    $this->get('/haqida')->assertNotFound();
});

it('leaves the json 404 contract alone', function (): void {
    LegacyRedirectMapBuilder::make(legacySitemap(['/haqida']))->apply();

    $this->getJson('/haqida')
        ->assertNotFound()
        ->assertJsonPath('code', 'not_found');
});

it('redirects a tug of war demo alias to its canonical slug', function (): void {
    $this->get('/uz/games/tug-of-war/kimyo')
        ->assertRedirect('/uz/games/tug-of-war/chemistry')
        ->assertStatus(301);

    $this->get('/uz/games/tug-of-war/chemistry')->assertOk();
});

it('carries the query string across the demo alias hop too', function (): void {
    $this->get('/uz/games/tug-of-war/kimyo?utm_source=telegram')
        ->assertRedirect('/uz/games/tug-of-war/chemistry?utm_source=telegram')
        ->assertStatus(301);
});

it('keeps the query string on every locale-less hop', function (): void {
    $this->get('/login?utm_source=telegram')
        ->assertRedirectContains('/login?utm_source=telegram');

    // The '/{path}' fallback is the sibling of the named hops above.
    $this->get('/dashboard?utm_source=telegram')
        ->assertRedirectContains('/dashboard?utm_source=telegram');
});

it('opens a locale-neutral legacy link in the language the browser asks for', function (string $language, string $target): void {
    LegacyRedirectMapBuilder::make(legacySitemap(['/game/arqon/']))->apply();

    $this->withHeader('Accept-Language', $language)
        ->get('/game/arqon/')
        ->assertRedirect($target)
        ->assertStatus(301)
        ->assertHeader('Vary', 'Accept-Language');
})->with([
    'english' => ['en-US,en;q=0.9', '/en/games/tug-of-war/math'],
    'russian' => ['ru-RU,ru;q=0.9', '/ru/games/tug-of-war/math'],
    'uzbek' => ['uz-UZ,uz;q=0.9,ru;q=0.8', '/uz/games/tug-of-war/math'],
    'unsupported then supported' => ['zh-TW,zh;q=0.9,de;q=0.8', '/de/games/tug-of-war/math'],
    'only unsupported' => ['zh-TW', '/en/games/tug-of-war/math'],
]);

it('keeps the default locale for a request that names no language, which is how crawlers ask', function (): void {
    LegacyRedirectMapBuilder::make(legacySitemap(['/game/arqon/']))->apply();

    $this->withHeader('Accept-Language', '')
        ->get('/game/arqon/')
        ->assertRedirect('/uz/games/tug-of-war/math')
        ->assertStatus(301);
});

it('keeps the campaign query on a localized legacy hop', function (): void {
    LegacyRedirectMapBuilder::make(legacySitemap(['/game/arqon/']))->apply();

    $this->withHeader('Accept-Language', 'en')
        ->get('/game/arqon/?utm_source=classroom')
        ->assertRedirect('/en/games/tug-of-war/math?utm_source=classroom');
});

it('leaves a content set redirect on the locale its set carries', function (): void {
    $owner = User::factory()->create(['username' => 'legacyteacher']);
    $set = legacySet($owner, 'algebra');

    LegacyRedirectMapBuilder::make(legacySitemap(['/legacyteacher/algebra']))->apply();

    $this->withHeader('Accept-Language', 'en')
        ->get('/legacyteacher/algebra')
        ->assertRedirect('/uz/games/'.$set->uuid);
});

it('lands every localized game and static legacy link on a page a guest can read', function (string $language): void {
    $legacy = [
        '/game/', '/game/arqon/', '/game/tug-of-war/', '/game/online/', '/game/online-quiz/', '/game/colors/',
        '/game/memory/', '/game/flags/', '/game/fast-math/', '/game/color-by-number/', '/game/kimyo/',
        '/game/mother/', '/game/turkish/', '/game/en/', '/game/ru/', '/haqida', '/aloqa', '/plans',
        '/maxfiylik-siyosati', '/foydalanish-shartlari', '/qanday-ishlaydi',
    ];

    LegacyRedirectMapBuilder::make(legacySitemap($legacy))->apply();

    foreach ($legacy as $path) {
        $target = (string) $this->withHeader('Accept-Language', $language)->get($path)->headers->get('Location');

        expect($target)->not->toBe('', $path.' did not redirect');
        expect($this->get($target)->getStatusCode())
            ->toBe(200, $path.' redirects to '.$target.', which does not answer a guest');
    }
})->with(['en', 'ru', 'de', 'es', 'uz']);

it('lets a browser keep a legacy redirect for a day only, privately, so a remapped target reaches it', function (string $legacy): void {
    $owner = User::factory()->create(['username' => 'cacheteacher']);
    legacySet($owner, 'algebra');

    LegacyRedirectMapBuilder::make(legacySitemap(['/game/arqon/', '/cacheteacher/algebra']))->apply();

    $cacheControl = (string) $this->withHeader('Accept-Language', 'en')
        ->get($legacy)
        ->assertStatus(301)
        ->headers->get('Cache-Control');

    expect($cacheControl)->toContain('private')
        ->toContain('max-age=86400')
        ->not->toContain('public');
})->with(['/game/arqon/', '/cacheteacher/algebra']);
