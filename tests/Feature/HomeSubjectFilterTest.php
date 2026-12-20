<?php

use App\Models\ContentSet;
use App\Models\EducationSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:')
        ->and(DB::connection()->getDatabaseName())->toBe(':memory:');
});

function homeSubject(string $slug): EducationSubject
{
    $subject = EducationSubject::query()->where('slug', $slug)->first();

    expect($subject)->not->toBeNull("education subject [{$slug}] is not seeded");

    return $subject;
}

function homePublicSet(
    EducationSubject $subject,
    string $title,
    string $language = 'uz',
    string $visibility = GameContentService::VISIBILITY_PUBLIC,
    string $status = 'published',
): ContentSet {
    return ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => User::factory()->create()->getKey(),
        'subject_id' => $subject->getKey(),
        'title' => $title,
        'description' => $title.' tavsifi',
        'type' => GameContentService::SET_TYPE,
        'visibility' => $visibility,
        'status' => $status,
        'language' => $language,
        'items_count' => 7,
        'config' => [
            'game_key' => GameContentService::GAME_TUG_OF_WAR,
            'supported_games' => [GameContentService::GAME_TUG_OF_WAR],
        ],
    ]);
}

it('offers only the subjects a visitor can actually open', function (): void {
    $withSet = homeSubject('kimyo');
    $withDemoOnly = homeSubject('matematika');
    $withNothing = homeSubject('tarbiya');

    homePublicSet($withSet, 'Kimyo to\'plami');

    $response = $this->get('/uz');

    $response->assertOk()
        ->assertSee('?subject='.$withSet->getKey(), false)
        ->assertSee('?subject='.$withDemoOnly->getKey(), false)
        ->assertDontSee('?subject='.$withNothing->getKey(), false);
});

it('does not offer a subject whose only set is private', function (): void {
    $subject = homeSubject('tarbiya');

    homePublicSet($subject, 'Yopiq to\'plam', visibility: 'private');

    $this->get('/uz')
        ->assertOk()
        ->assertDontSee('?subject='.$subject->getKey(), false);
});

it('does not offer a subject whose only set is an unpublished draft', function (): void {
    $subject = homeSubject('tarbiya');

    homePublicSet($subject, 'Qoralama', status: 'draft');

    $this->get('/uz')
        ->assertOk()
        ->assertDontSee('?subject='.$subject->getKey(), false);
});

it('never lists a private set under a subject it does offer', function (): void {
    $subject = homeSubject('fizika');

    homePublicSet($subject, 'Yopiq fizika to\'plami', visibility: 'private');

    $this->get('/uz?subject='.$subject->getKey())
        ->assertOk()
        ->assertDontSee('Yopiq fizika to\'plami', false);
});

it('lists the selected subject\'s own published sets', function (): void {
    $subject = homeSubject('kimyo');
    $other = homeSubject('biologiya');

    $set = homePublicSet($subject, 'Anorganik kimyo');
    homePublicSet($other, 'Hujayra tuzilishi');

    $response = $this->get('/uz?subject='.$subject->getKey());

    $response->assertOk()
        ->assertSee('Anorganik kimyo', false)
        ->assertDontSee('Hujayra tuzilishi', false)
        ->assertSee(route('games.tug-of-war.play', ['locale' => 'uz', 'contentSet' => $set->uuid]), false);
});

it('marks a set node with the set\'s own language, not the interface locale', function (): void {
    $subject = homeSubject('ingliz-tili');
    homePublicSet($subject, 'Irregular verbs', language: 'en');

    // `hreflang="en"` contains `lang="en"`, so the node itself is matched, and the
    // interface shell is asserted to stay on the locale in the address.
    $html = (string) $this->get('/uz?subject='.$subject->getKey())->assertOk()->getContent();

    expect($html)->toMatch('/<h3\s+lang="en"/')
        ->and($html)->toMatch('/<html\s+lang="uz"/')
        ->and($html)->not->toMatch('/<html\s+lang="en"/');
});

it('falls back to the demo when the selected subject has no published set', function (): void {
    $subject = homeSubject('matematika');

    $response = $this->get('/uz?subject='.$subject->getKey());

    $response->assertOk()
        ->assertSee(route('games.tug-of-war.demo.play', ['locale' => 'uz', 'slug' => 'math']), false);
});

it('renders the unfiltered list when the selected subject does not exist', function (): void {
    $subject = homeSubject('kimyo');
    homePublicSet($subject, 'Anorganik kimyo');

    $response = $this->get('/uz?subject=999999');

    $response->assertOk()
        ->assertSee('Anorganik kimyo', false)
        ->assertSee(__('home.subjects.all'), false);
});

it('offers a guest only cards a guest can open', function (): void {
    $subject = homeSubject('kimyo');
    homePublicSet($subject, 'Anorganik kimyo');

    $html = (string) $this->get('/uz?subject='.$subject->getKey())->assertOk()->getContent();

    // Scoped to this section: the page-wide rule is HomeGuestDestinationsTest's.
    preg_match('/<section aria-labelledby="home-subjects-title".*?<\\/section>/s', $html, $section);
    preg_match_all('/href="([^"]*\\/games\\/[^"]+)"/', (string) ($section[0] ?? ''), $matches);

    $paths = collect($matches[1] ?? [])
        ->map(fn (string $url): string => (string) parse_url(html_entity_decode($url), PHP_URL_PATH))
        ->unique()
        ->values();

    expect($paths)->not->toBeEmpty();

    $refused = [];

    foreach ($paths as $path) {
        $status = $this->get($path)->getStatusCode();

        if ($status !== 200) {
            $refused[] = $path.' => '.$status;
        }
    }

    expect($refused)->toBe([]);
});
