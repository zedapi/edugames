<?php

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

it('gives the authoring form the shared builder chrome', function (): void {
    $user = uiStandardUser();

    $html = (string) $this->actingAs($user)->get('/uz/games/speed-reading/create')->assertOk()->getContent();

    $hubUrl = route('games.speed-reading.hub', ['locale' => 'uz']);

    expect($html)
        // the header's back control, which the page did not have at all before
        ->toContain('href="'.e($hubUrl).'"')
        ->toContain(e(__('speed_reading.actions.back_to_list')))
        // the AI side panel is a titled panel now, not a bare box
        ->toContain(e(__('speed_reading.generate.description')))
        // the standard field vocabulary: 44px controls and the 2xl panel radius
        ->toContain('h-11 w-full rounded-xl')
        ->toContain('rounded-2xl border border-gray-200 bg-white shadow-theme-xs');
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
        ->toContain(e(__('speed_reading.actions.back_to_list')));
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
