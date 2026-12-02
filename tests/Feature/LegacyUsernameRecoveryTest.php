<?php

use App\Models\ContentSet;
use App\Models\LegacyRedirect;
use App\Models\LegacyUsername;
use App\Models\User;
use App\Services\Auth\UsernameService;
use App\Services\Games\GameContentService;
use App\Support\LegacyRedirectMapBuilder;
use App\Support\LegacyUsernameRecoverer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

// The block list lives on disk, not in the database, so RefreshDatabase does not
// reset it. It is redirected into the run's own temp file rather than cleaned up in
// place: a case that deleted the real one would take the operator's block list with
// it on any machine where the suite is run.
beforeEach(function (): void {
    $this->blockList = tempnam(sys_get_temp_dir(), 'legacy-block').'.json';
    @unlink($this->blockList);

    config([
        'legacy_usernames.path' => $this->blockList,
        'legacy_usernames.reserved' => [],
    ]);
});

afterEach(function (): void {
    @unlink($this->blockList);
});

function recoverySet(User $owner, string $slug, string $createdAt = '2026-01-10 09:00:00'): ContentSet
{
    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => $slug,
        'slug' => $slug,
        'type' => GameContentService::SET_TYPE,
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'language' => 'uz',
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]);

    $set->forceFill(['created_at' => $createdAt])->saveQuietly();

    return $set;
}

/**
 * @param  array<string, string>  $rows  legacy path => last crawled date
 */
function recoverySource(array $rows): string
{
    $lines = ['URL,Last crawled'];

    foreach ($rows as $path => $crawled) {
        $lines[] = 'https://edugames.uz'.$path.','.$crawled;
    }

    $file = tempnam(sys_get_temp_dir(), 'legacy-404');
    file_put_contents($file, implode("\n", $lines));

    return $file;
}

function recoverySitemap(array $paths): string
{
    $urls = implode('', array_map(
        static fn (string $path): string => '<url><loc>https://edugames.uz'.$path.'</loc></url>',
        $paths,
    ));

    $file = tempnam(sys_get_temp_dir(), 'legacy-sitemap-recovery');
    file_put_contents($file, '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'.$urls.'</urlset>');

    return $file;
}

it('recovers an overwritten username from the slugs its urls carried', function (): void {
    $owner = User::factory()->create(['username' => 'sardorbekegamnazarov']);
    recoverySet($owner, 'tarix-41');
    recoverySet($owner, 'aralash-42');
    User::factory()->create(['username' => 'someone-else']);

    $report = LegacyUsernameRecoverer::make(recoverySource([
        '/User190139/tarix' => '2026-04-11',
        '/User190139/aralash' => '2026-04-15',
    ]))->apply();

    expect($report['resolved'])->toBe(1)
        ->and($report['resolved_urls'])->toBe(2)
        ->and(LegacyUsername::query()->where('old_username', 'user190139')->value('user_id'))
        ->toBe($owner->getKey());
});

it('refuses a username two accounts could equally own', function (): void {
    $first = User::factory()->create(['username' => 'first']);
    $second = User::factory()->create(['username' => 'second']);
    recoverySet($first, 'matematika-1');
    recoverySet($second, 'matematika-2');

    $report = LegacyUsernameRecoverer::make(recoverySource(['/User519401/matematika' => '2026-04-14']))->apply();

    expect($report['resolved'])->toBe(0)
        ->and($report['ambiguous'])->toBe(1)
        ->and(LegacyUsername::query()->count())->toBe(0);
});

it('rules out a set created after the name it would have been reached under died', function (): void {
    $owner = User::factory()->create(['username' => 'later-teacher']);
    recoverySet($owner, 'informatika-7', '2026-06-01 10:00:00');

    $report = LegacyUsernameRecoverer::make(recoverySource(['/User740688/informatika' => '2026-05-02']))->apply();

    expect($report['resolved'])->toBe(0)
        ->and($report['unmatched'])->toBe(1)
        ->and(LegacyUsername::query()->count())->toBe(0);
});

it('leaves a username someone still answers to out of the recovered map', function (): void {
    $owner = User::factory()->create(['username' => 'qobilbek']);
    recoverySet($owner, 'biologiya-3');

    $report = LegacyUsernameRecoverer::make(recoverySource(['/qobilbek/biologiya' => '2026-08-18']))->apply();

    expect($report['live_usernames'])->toBe(1)
        ->and($report['resolved'])->toBe(0)
        ->and(LegacyUsername::query()->count())->toBe(0);
});

it('never recovers a reserved first segment', function (): void {
    $owner = User::factory()->create(['username' => 'teacher']);
    recoverySet($owner, 'online-9');

    $report = LegacyUsernameRecoverer::make(recoverySource(['/games/online' => '2026-05-11']))->apply();

    expect($report['usernames'])->toBe(0)
        ->and($report['urls_skipped'])->toBe(1)
        ->and(LegacyUsername::query()->count())->toBe(0);
});

it('redirects a url under a recovered username to the set that outlived it', function (): void {
    $owner = User::factory()->create(['username' => 'irodaorifjonova']);
    $set = recoverySet($owner, 'gidrologiya-88');

    LegacyUsernameRecoverer::make(recoverySource(['/User161681/gidrologiya' => '2026-04-12']))->apply();
    $report = LegacyRedirectMapBuilder::make(recoverySitemap(['/haqida']))->apply();

    expect($report['counts']['set-renamed'])->toBe(1);

    $this->get('/User161681/gidrologiya')
        ->assertRedirect('/uz/games/'.$set->uuid)
        ->assertStatus(301);
});

it('maps a set the crawl report never named, because the old url pointed at the account', function (): void {
    $owner = User::factory()->create(['username' => 'nargizasotvoldiyeva']);
    recoverySet($owner, 'muloqot-12');
    $unnamed = recoverySet($owner, 'psixologiya-13');

    LegacyUsernameRecoverer::make(recoverySource(['/User759959/muloqot' => '2026-04-03']))->apply();
    LegacyRedirectMapBuilder::make(recoverySitemap(['/haqida']))->apply();

    $this->get('/User759959/psixologiya')
        ->assertRedirect('/uz/games/'.$unnamed->uuid)
        ->assertStatus(301);
});

it('hands a reissued name back to the account that answers to it now', function (): void {
    $original = User::factory()->create(['username' => 'moved-on']);
    $originalSet = recoverySet($original, 'tarix-70');

    LegacyUsernameRecoverer::make(recoverySource(['/User448661/tarix' => '2026-04-10']))->apply();

    $reissued = User::factory()->create(['username' => 'user448661']);
    $reissuedSet = recoverySet($reissued, 'tarix-71');

    LegacyRedirectMapBuilder::make(recoverySitemap(['/User448661/tarix']))->apply();

    $this->get('/User448661/tarix')
        ->assertRedirect('/uz/games/'.$reissuedSet->uuid)
        ->assertStatus(301);

    expect($reissuedSet->uuid)->not->toBe($originalSet->uuid);
});

it('never builds a recovered name onto the previous holder once the name is claimed again', function (): void {
    $original = User::factory()->create(['username' => 'moved-on']);
    $originalSet = recoverySet($original, 'gidrologiya-70');

    LegacyUsernameRecoverer::make(recoverySource(['/User448661/gidrologiya' => '2026-04-10']))->apply();

    // O-128 reserves the name, so this can only be reached by an operator insert.
    // The builder still has to refuse the old holder's set: whoever answers to the
    // name today owns every path under it.
    $claimant = User::factory()->create(['username' => 'user448661']);
    $claimantSet = recoverySet($claimant, 'gidrologiya-71');

    LegacyRedirectMapBuilder::make(recoverySitemap(['/haqida']))->apply();

    expect(LegacyRedirect::query()->where('legacy_path', '/user448661/gidrologiya')->value('target_path'))
        ->toBe('/uz/games/'.$claimantSet->uuid)
        ->and($claimantSet->uuid)->not->toBe($originalSet->uuid);
});

it('generates no path for a withdrawn alias, and deletes no row to do it', function (): void {
    $owner = User::factory()->create(['username' => 'withdrawn-teacher']);
    recoverySet($owner, 'kimyo-55');

    LegacyUsernameRecoverer::make(recoverySource(['/User894749/kimyo' => '2026-04-15']))->apply();
    LegacyRedirectMapBuilder::make(recoverySitemap(['/haqida']))->apply();

    expect(LegacyRedirect::query()->where('legacy_path', '/user894749/kimyo')->whereNull('retired_at')->exists())
        ->toBeTrue();
    $this->get('/User894749/kimyo')->assertStatus(301);

    LegacyUsername::query()->where('old_username', 'user894749')->update(['retired_at' => now()]);
    LegacyRedirectMapBuilder::make(recoverySitemap(['/haqida']))->apply();

    expect(LegacyRedirect::query()->where('legacy_path', '/user894749/kimyo')->whereNull('retired_at')->exists())
        ->toBeFalse()
        ->and(LegacyUsername::query()->where('old_username', 'user894749')->exists())->toBeTrue();

    $this->get('/User894749/kimyo')->assertNotFound();
});

it('resolves no sitemap path through a withdrawn alias either', function (): void {
    $owner = User::factory()->create(['username' => 'withdrawn-twice']);
    recoverySet($owner, 'falsafa-19');

    LegacyUsernameRecoverer::make(recoverySource(['/User309818/falsafa' => '2026-04-10']))->apply();
    LegacyUsername::query()->where('old_username', 'user309818')->update(['retired_at' => now()]);

    // The path reaches the builder from the sitemap, not from the generator, so
    // only the lookup's own filter can refuse it.
    LegacyRedirectMapBuilder::make(recoverySitemap(['/User309818/falsafa']))->apply();

    $this->get('/User309818/falsafa')->assertNotFound();
});

it('never builds a redirect over a first segment the rewrite owns', function (): void {
    $owner = User::factory()->create(['username' => 'blogger']);
    recoverySet($owner, 'tarix-61');

    LegacyUsername::query()->create([
        'old_username' => 'blog',
        'user_id' => $owner->getKey(),
        'source' => 'manual',
        'matched_slugs' => 1,
    ]);

    LegacyRedirectMapBuilder::make(recoverySitemap(['/haqida']))->apply();

    expect(LegacyRedirect::query()->where('legacy_path', 'like', '/blog/%')->exists())->toBeFalse();
});

it('reads an account reached by two names as one owner, not as an ambiguous one', function (): void {
    // The recovered alias and the name the account answers to today both address
    // the same owner; folding them is what keeps one set from being indexed twice
    // and read back as two candidates.
    $owner = User::factory()->create(['username' => 'oneaccount']);
    recoverySet($owner, 'fizika-31');

    LegacyUsernameRecoverer::make(recoverySource(['/User264821/fizika' => '2026-04-16']))->apply();

    $report = LegacyRedirectMapBuilder::make(recoverySitemap(['/haqida']))->apply();

    expect($report['ambiguous'])->toBe(0)
        ->and($report['counts']['set-renamed'])->toBe(1)
        ->and($report['counts']['set'])->toBe(1)
        // The sitemap total stays the sitemap's, so the operator can still reconcile
        // it with the figure the cutover checklist records.
        ->and($report['urls_total'])->toBe(1)
        ->and($report['recovered_paths'])->toBe(2);
});

/**
 * The block list is read from configuration, which Laravel loads once at boot, so a
 * case that writes it has to re-read it the way a fresh request would — the
 * `config:clear` the cutover checklist calls for, in one line.
 */
function reloadRecoveredBlockList(): void
{
    $path = (string) config('legacy_usernames.path');
    $names = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];

    config(['legacy_usernames.reserved' => is_array($names) ? $names : []]);
}

it('writes every recovered username into the block list the sign-up paths read', function (): void {
    $owner = User::factory()->create(['username' => 'holder-of-the-sets']);
    recoverySet($owner, 'tarix-90');

    $report = LegacyUsernameRecoverer::make(recoverySource(['/User448661/tarix' => '2026-04-10']))->apply();
    reloadRecoveredBlockList();

    expect($report['block_list'])->toBe($this->blockList)
        ->and(UsernameService::reservedUsernames())->toContain('user448661')
        ->and(app(UsernameService::class)->isReserved('user448661'))->toBeTrue();
});

it('refuses a registration that would claim a recovered username', function (): void {
    $owner = User::factory()->create(['username' => 'holder-of-the-sets']);
    recoverySet($owner, 'tarix-90');

    LegacyUsernameRecoverer::make(recoverySource(['/User448661/tarix' => '2026-04-10']))->apply();
    reloadRecoveredBlockList();

    $this->from('/uz/register')
        ->post('/uz/register', [
            'name' => 'Name Claimer',
            'username' => 'User448661',
            'email' => 'claimer@example.com',
            'password' => 'secret123',
            'password2' => 'secret123',
        ])
        ->assertSessionHasErrors('username');

    expect(User::query()->where('email', 'claimer@example.com')->exists())->toBeFalse();
});

it('frees a recovered username again once its row is withdrawn', function (): void {
    $owner = User::factory()->create(['username' => 'holder-of-the-sets']);
    recoverySet($owner, 'tarix-90');

    $recoverer = LegacyUsernameRecoverer::make(recoverySource(['/User448661/tarix' => '2026-04-10']));
    $recoverer->apply();

    LegacyUsername::query()->where('old_username', 'user448661')->update(['retired_at' => now()]);
    LegacyUsernameRecoverer::make(recoverySource(['/User448661/tarix' => '2026-04-10']))->apply();
    reloadRecoveredBlockList();

    expect(UsernameService::reservedUsernames())->not->toContain('user448661')
        ->and(app(UsernameService::class)->isAvailable('user448661'))->toBeTrue();
});

it('offers no recovered username as a suggestion', function (): void {
    $owner = User::factory()->create(['username' => 'holder-of-the-sets']);
    recoverySet($owner, 'matematika-90');

    LegacyUsernameRecoverer::make(recoverySource(['/user448661/matematika' => '2026-04-10']))->apply();
    reloadRecoveredBlockList();

    expect(app(UsernameService::class)->isAvailable('user448661'))->toBeFalse();
});

it('keeps a normalized admin username inside the block list it is validated against', function (): void {
    // `normalize()` collapses `_+` and trims, so a trailing underscore used to pass
    // every rule and land as the reserved name it was built from.
    $service = app(UsernameService::class);

    expect($service->normalize('admin_'))->toBe('admin')
        ->and($service->isReserved('admin_'))->toBeTrue();
});

it('maps a live teacher url the old sitemap never listed, because the old site noindexed it', function (): void {
    $owner = User::factory()->create(['username' => 'xolida']);
    $noindexed = recoverySet($owner, '5-sinf-tarix-44');

    // Nothing recovered, nothing in the sitemap: this path exists only because the
    // account owns the set under the name it answers to today.
    LegacyRedirectMapBuilder::make(recoverySitemap(['/haqida']))->apply();

    $this->get('/xolida/5-sinf-tarix')
        ->assertRedirect('/uz/games/'.$noindexed->uuid)
        ->assertStatus(301);
});

it('tags a live owner hop as an ordinary set hop, not as a recovered one', function (): void {
    $owner = User::factory()->create(['username' => 'ziyodulla']);
    recoverySet($owner, 'be-safe-2-sinf-12');

    $report = LegacyRedirectMapBuilder::make(recoverySitemap(['/haqida']))->apply();

    expect($report['counts']['set'])->toBe(1)
        ->and($report['counts']['set-renamed'])->toBe(0);
});

it('refuses both names when two of them resolve to one account', function (): void {
    $owner = User::factory()->create(['username' => 'marjorie']);
    recoverySet($owner, 'science-9-40');

    // The bulk rename gave an account one name, so two old names landing on one
    // owner means at most one is right — and the matcher never picks between them.
    $report = LegacyUsernameRecoverer::make(recoverySource([
        '/User877358/science-9' => '2026-04-11',
        '/User273031/science-9' => '2026-04-11',
    ]))->apply();

    expect($report['resolved'])->toBe(0)
        ->and($report['ambiguous'])->toBe(2)
        ->and($report['resolved_urls'])->toBe(0)
        ->and(LegacyUsername::query()->count())->toBe(0);
});

it('withdraws an alias from the command, keeping the row and freeing the name', function (): void {
    $owner = User::factory()->create(['username' => 'withdrawable']);
    recoverySet($owner, 'geografiya-77');

    LegacyUsernameRecoverer::make(recoverySource(['/User591877/geografiya' => '2026-04-11']))->apply();
    reloadRecoveredBlockList();

    expect(UsernameService::reservedUsernames())->toContain('user591877');

    $this->artisan('legacy:retire-username', ['username' => 'User591877', '--apply' => true])
        ->expectsConfirmation(
            'Withdraw user591877? Its redirects stop resolving and the name becomes registerable.',
            'yes',
        )
        ->assertSuccessful();

    reloadRecoveredBlockList();
    LegacyRedirectMapBuilder::make(recoverySitemap(['/haqida']))->apply();

    expect(LegacyUsername::query()->where('old_username', 'user591877')->exists())->toBeTrue()
        ->and(UsernameService::reservedUsernames())->not->toContain('user591877');

    $this->get('/User591877/geografiya')->assertNotFound();
});

/**
 * A minimal legacy dump carrying only the `subjects` contract the reader fails
 * closed on. The rows the importer would have dropped are the point: they exist
 * here and nowhere in `content_sets`.
 *
 * @param  list<array{0: int, 1: string, 2: string}>  $subjects  owner id, slug, created at
 */
function recoveryDump(array $subjects): string
{
    $values = [];

    foreach ($subjects as $index => [$ownerId, $slug, $createdAt]) {
        $values[] = '('.($index + 1).", {$ownerId}, 'Nomi', '{$slug}', '{$createdAt}', '{$createdAt}')";
    }

    $file = tempnam(sys_get_temp_dir(), 'legacy-dump').'.sql';
    file_put_contents(
        $file,
        'INSERT INTO `subjects` (`id`, `user_id`, `name`, `slug`, `created_at`, `updated_at`) VALUES'."\n"
        .implode(",\n", $values).";\n",
    );

    return $file;
}

it('withdraws an alias the full legacy inventory shows two accounts could own', function (): void {
    $owner = User::factory()->create(['username' => 'importedteacher']);
    $rival = User::factory()->create(['username' => 'rivalteacher']);

    // Only the first account's set survived the import, because the importer drops
    // a legacy set holding no questions. The matcher therefore sees one candidate.
    recoverySet($owner, 'matematika-7');

    $source = recoverySource(['/User519401/matematika' => '2026-04-14']);

    expect(LegacyUsernameRecoverer::make($source)->apply()['resolved'])->toBe(1);

    $this->artisan('legacy:verify-recovered-usernames', [
        'dump' => recoveryDump([
            [$owner->getKey(), 'matematika', '2026-01-10 09:00:00'],
            [$rival->getKey(), 'matematika', '2026-01-11 09:00:00'],
        ]),
        '--source' => $source,
    ])
        ->expectsOutputToContain('user519401')
        ->assertFailed();
});

it('confirms an alias the full legacy inventory still resolves to one account', function (): void {
    $owner = User::factory()->create(['username' => 'soleowner']);
    $other = User::factory()->create(['username' => 'unrelated']);
    recoverySet($owner, 'biologiya-9');

    $source = recoverySource(['/User730914/biologiya' => '2026-04-14']);

    expect(LegacyUsernameRecoverer::make($source)->apply()['resolved'])->toBe(1);

    $this->artisan('legacy:verify-recovered-usernames', [
        'dump' => recoveryDump([
            [$owner->getKey(), 'biologiya', '2026-01-10 09:00:00'],
            [$other->getKey(), 'kimyo', '2026-01-11 09:00:00'],
        ]),
        '--source' => $source,
    ])
        ->expectsOutputToContain('1 of 1 live aliases are confirmed')
        ->assertSuccessful();
});

/**
 * A `--source` that names none of the live aliases is the wrong export, not a clean inventory:
 * the gate must refuse rather than report zero of zero as confirmed.
 */
it('fails the verification when the export names none of the live aliases', function (): void {
    $owner = User::factory()->create(['username' => 'exportowner']);
    recoverySet($owner, 'fizika-8');

    $source = recoverySource(['/User604112/fizika' => '2026-04-14']);

    expect(LegacyUsernameRecoverer::make($source)->apply()['resolved'])->toBe(1);

    $this->artisan('legacy:verify-recovered-usernames', [
        'dump' => recoveryDump([
            [$owner->getKey(), 'fizika', '2026-01-10 09:00:00'],
        ]),
        '--source' => recoverySource(['/SomeoneElse/kimyo' => '2026-04-14']),
    ])
        ->expectsOutputToContain('user604112')
        ->assertFailed();
});
