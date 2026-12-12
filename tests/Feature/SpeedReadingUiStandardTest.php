<?php

use App\Models\MediaAsset;
use App\Models\Plan;
use App\Models\ReadingPassage;
use App\Models\ReadingProbe;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

/**
 * The speed-reading screens were built before the shared builder chrome and drifted
 * from every other authoring page: no back link, no panels, ad-hoc field classes and a
 * four-column table that is unreadable on a phone. These cases pin the standard
 * vocabulary each screen now uses, so a later edit cannot quietly drop it again.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeaders(trustedBrowserContextHeaders());
    $this->seed(PlansSeeder::class);
});

function uiStandardUser(): User
{
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $now = now();

    Subscription::query()->create([
        'user_id' => $user->id,
        'plan_id' => $plan->id,
        'status' => 'active',
        'source' => 'test',
        'starts_at' => $now,
        'ends_at' => $now->copy()->addMonths((int) $plan->duration_months)->endOfDay(),
        'current_period_starts_at' => $now,
        'current_period_ends_at' => $now->copy()->addMonth()->endOfDay(),
    ]);

    return $user;
}

function uiStandardPassage(User $user): ReadingPassage
{
    return ReadingPassage::query()->create([
        'public_id' => (string) Str::uuid(),
        'user_id' => $user->getKey(),
        'title' => 'Kuzgi bog',
        'language' => 'uz',
        'grade_label' => '3-sinf',
        'body' => "Kuzda bog sarg'ayadi va daraxtlar barglarini to'kadi. Bolalar bog ichida yurib, barglarni yig'ishadi.",
        'word_count' => 14,
        'visibility' => 'public',
        'source' => ReadingPassage::SOURCE_MANUAL,
    ]);
}

it('gives the authoring form the shared builder chrome in one column', function (): void {
    $user = uiStandardUser();

    $html = (string) $this->actingAs($user)->get('/uz/games/speed-reading/create')->assertOk()->getContent();

    $hubUrl = route('games.speed-reading.hub', ['locale' => 'uz']);

    expect($html)
        // the header's back control, which the page did not have at all before
        ->toContain('href="'.e($hubUrl).'"')
        ->toContain(e(__('speed_reading.actions.back_to_list')))
        // the generation block is a titled panel, not a bare box
        ->toContain(e(__('speed_reading.generate.description')))
        // the standard field vocabulary: 44px controls and the 2xl panel radius
        ->toContain('h-11 w-full rounded-xl')
        ->toContain('rounded-2xl border border-gray-200 bg-white shadow-theme-xs')
        // the builder is one full-width column: the sticky side rail is gone
        ->not->toContain('xl:grid-cols-[minmax(0,1fr)_minmax(320px,380px)]')
        ->not->toContain('xl:sticky xl:top-24');

    // generation comes before the fields it fills, so the panels read in work order
    expect(strpos($html, 'id="generate-topic"'))->toBeLessThan(strpos($html, 'id="passage-title"'));
});

it('keeps the delete dialog inside the page component on the edit screen', function (): void {
    $user = uiStandardUser();
    $passage = uiStandardPassage($user);

    $html = (string) $this->actingAs($user)
        ->get('/uz/games/speed-reading/'.$passage->public_id.'/edit')
        ->assertOk()
        ->getContent();

    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    libxml_clear_errors();

    $xpath = new DOMXPath($document);
    $root = $xpath->query('//div[contains(@x-data, "speedReadingForm")]')->item(0);
    $deleteForm = $xpath->query('//form[@x-ref="deleteForm"]')->item(0);

    expect($root)->not->toBeNull()
        ->and($deleteForm)->not->toBeNull();

    // Alpine only walks a root's own subtree, so a dialog left outside it never
    // sees `deleteOpen` and the delete button goes dead.
    expect($root->contains($deleteForm))->toBeTrue();
});

it('builds the passage list from the shared card and grid vocabulary', function (): void {
    $user = uiStandardUser();
    uiStandardPassage($user);

    $html = (string) $this->actingAs($user)->get('/uz/games/speed-reading')->assertOk()->getContent();

    expect($html)
        // the cards sit inside the surface body on the hub grid, not loose on the page
        ->toContain('dashboard-surface-body')
        ->toContain('grid w-full grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4')
        // the house card shape: 10px radius, a 16/9 image and the hover lift
        ->toContain('rounded-[10px]')
        ->toContain('aspect-[16/9]')
        ->toContain('hover:-translate-y-1')
        // the two actions are stacked full-width buttons, as on every other hub card
        ->toContain('h-11 w-full items-center justify-center gap-2 whitespace-nowrap rounded-2xl bg-brand-500');
});

it('falls back to the catalog picture the games config names', function (): void {
    $user = uiStandardUser();
    uiStandardPassage($user);

    config(['games.catalog.speed_reading.image' => 'images/games/probe-cover.webp']);

    $html = (string) $this->actingAs($user)->get('/uz/games/speed-reading')->assertOk()->getContent();

    expect($html)->toContain('src="'.e(asset('images/games/probe-cover.webp')).'"');
});

it('keeps the cover picture on the card and off the reading screen', function (): void {
    $user = uiStandardUser();
    $passage = uiStandardPassage($user);

    $cover = MediaAsset::query()->create([
        'user_id' => $user->getKey(),
        'disk' => 'public',
        'path' => 'reading/cover.webp',
        'original_name' => 'cover.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 2048,
        'kind' => 'reading-passage-cover',
    ]);

    $passage->forceFill(['cover_media_id' => $cover->getKey()])->save();

    $coverUrl = route('games.speed-reading.cover-image', ['locale' => 'uz', 'passage' => $passage->public_id], false);

    $hub = (string) $this->actingAs($user)->get('/uz/games/speed-reading')->assertOk()->getContent();
    $board = (string) $this->actingAs($user)->get('/uz/games/speed-reading/'.$passage->public_id)->assertOk()->getContent();

    // the card shows the author's own cover rather than the catalog fallback
    expect($hub)->toContain('src="'.e($coverUrl).'"');
    // and the reading screen stays text only, so nothing competes with the words
    expect($board)->not->toContain($coverUrl);
});

it('counts the title and the body for the author', function (): void {
    $user = uiStandardUser();

    $html = (string) $this->actingAs($user)->get('/uz/games/speed-reading/create')->assertOk()->getContent();

    expect($html)
        ->toContain("titleLength + '/120'")
        ->toContain('wordCountLabel(');
});

it('offers to clear the filters only once one is applied', function (): void {
    $user = uiStandardUser();
    uiStandardPassage($user);

    $plain = (string) $this->actingAs($user)->get('/uz/games/speed-reading')->assertOk()->getContent();
    $filtered = (string) $this->actingAs($user)->get('/uz/games/speed-reading?language=uz')->assertOk()->getContent();

    expect($plain)->not->toContain(e(__('speed_reading.filters.clear')))
        ->and($filtered)->toContain(e(__('speed_reading.filters.clear')));
});

it('renders the reading history as cards on a phone and as a table above it', function (): void {
    $user = uiStandardUser();
    $passage = uiStandardPassage($user);

    ReadingProbe::query()->create([
        'public_id' => (string) Str::uuid(),
        'reading_passage_id' => $passage->getKey(),
        'user_id' => $user->getKey(),
        'words_read' => 14,
        'correct_count' => 13,
        'errors_count' => 1,
        'elapsed_seconds' => 30,
        'wcpm' => 26,
        'accuracy' => 93,
        'marks' => [],
        'started_at' => now()->subMinute(),
        'submitted_at' => now(),
    ]);

    $html = (string) $this->actingAs($user)->get('/uz/games/speed-reading/history')->assertOk()->getContent();

    expect($html)
        ->toContain('sm:hidden')
        ->toContain('hidden overflow-x-auto sm:block')
        ->toContain(e(__('speed_reading.history.subtitle')))
        ->toContain(e(__('speed_reading.actions.back_to_list')))
        // the history wears the hub's surface, so the module has one chrome
        ->toContain('dashboard-surface-header')
        ->toContain('dashboard-surface-body');
});

it('keeps the catalog card out of the games hub until the environment lists it', function (): void {
    expect(array_key_exists('speed_reading', config('games.catalog')))->toBeFalse();

    $hub = (string) $this->get('/uz/games')->assertOk()->getContent();
    expect($hub)->not->toContain(e(__('speed_reading.hub_title')));

    config([
        'games.catalog' => [
            ...config('games.catalog'),
            'speed_reading' => [
                'guest_playable' => true,
                'label' => 'speed_reading.hub_title',
                'description' => 'speed_reading.hub_description',
                'image' => 'images/games/speed-reading.webp',
                'route_name' => 'games.speed-reading.hub',
            ],
        ],
    ]);

    $listed = (string) $this->get('/uz/games')->assertOk()->getContent();
    expect($listed)->toContain(e(__('speed_reading.hub_title')));
});
