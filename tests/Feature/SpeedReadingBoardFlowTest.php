<?php

use App\Models\Plan;
use App\Models\ReadingPassage;
use App\Models\ReadingProbe;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Reading\ReadingProbeSession;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

/**
 * The reading screen asks for a length before it starts and the hub separates the public
 * passages from the teacher's own, so these cases pin what the server owes both screens:
 * the length choices, the scoped listing, and the reader the result is filed under.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeaders(trustedBrowserContextHeaders());
    $this->seed(PlansSeeder::class);
});

function boardFlowUser(): User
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

function boardFlowPassage(array $overrides = []): ReadingPassage
{
    $body = $overrides['body'] ?? 'Kuz keldi bogda olmalar pishdi';

    return ReadingPassage::query()->create(array_merge([
        'public_id' => (string) Str::uuid(),
        'user_id' => null,
        'title' => 'Kuz',
        'language' => 'uz',
        'body' => $body,
        'word_count' => \App\Services\Reading\ReadingPassageText::wordCount($body),
        'visibility' => ReadingPassage::VISIBILITY_PUBLIC,
        'source' => ReadingPassage::SOURCE_MANUAL,
    ], $overrides, ['body' => $body]));
}

it('asks a signed-in reader whose result it will keep', function (): void {
    $passage = boardFlowPassage();

    $html = (string) $this->actingAs(User::factory()->create())
        ->get('/uz/games/speed-reading/'.$passage->public_id)->assertOk()->getContent();

    expect($html)
        ->toContain('id="speed-reading-reader"')
        ->toContain(e(__('speed_reading.board.reader')))
        ->toContain(e(__('speed_reading.board.reader_hint')));
});

it('asks for a reading length before the first word', function (): void {
    $passage = boardFlowPassage();

    $html = (string) $this->get('/uz/games/speed-reading/'.$passage->public_id)->assertOk()->getContent();

    expect($html)
        ->toContain(e(__('speed_reading.board.prepare_title')))
        // a guest's result is not kept, so the dialog asks for no name to keep it under
        ->not->toContain('id="speed-reading-reader"')
        // every length the server offers is on the dialog, the shortest one in seconds
        ->toContain(e(__('speed_reading.board.duration_option_seconds', ['count' => 30])))
        ->toContain(e(__('speed_reading.board.duration_option', ['count' => 1])))
        ->toContain(e(__('speed_reading.board.duration_option', ['count' => 3])))
        ->not->toContain(e(__('speed_reading.board.duration_option', ['count' => 5])))
        // and the start is counted in, not immediate
        ->toContain(e(__('speed_reading.board.countdown_go')));

    foreach (ReadingProbeSession::durations() as $seconds) {
        expect($html)->toContain('chooseDuration('.$seconds.')');
    }
});

it('gives every word its own control and marks only the one the reader is on', function (): void {
    $passage = boardFlowPassage();

    $html = (string) $this->get('/uz/games/speed-reading/'.$passage->public_id)->assertOk()->getContent();

    // five words, five chips, each refusing the tap until it is the reader's to mark or
    // the reading's to speak
    expect(substr_count($html, 'class="sread-word"'))->toBe(5)
        ->and(substr_count($html, 'x-bind:disabled="!isTappable('))->toBe(5)
        ->and($html)->toContain('isCurrent(0)')
        ->and($html)->toContain(e(__('speed_reading.board.font_larger')))
        ->and($html)->toContain(e(__('speed_reading.board.remaining')));
});

it('keeps the result in a dialog and carries the game sounds', function (): void {
    $passage = boardFlowPassage();

    $html = (string) $this->get('/uz/games/speed-reading/'.$passage->public_id)->assertOk()->getContent();

    expect($html)
        // the result is the shared window over the board, not a panel below it
        ->toContain('id="speedReadingResult"')
        ->toContain('data-result-score')
        ->not->toContain('speed-reading-result-modal-title')
        // and the clips the start and a correct word play are served to the page
        // @js escapes the slashes of the URL it prints
        ->toContain(trim(json_encode(asset('assets/speed-reading/sound')), '"'))
        ->toContain(e(__('speed_reading.board.sound')));
});

it('files the result under the reader the teacher named', function (): void {
    $user = boardFlowUser();
    $passage = boardFlowPassage();

    $this->actingAs($user);
    $token = (string) $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start')
        ->assertOk()
        ->json('data.play_token');

    $response = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => $token,
        'marks' => [
            ['index' => 0, 'state' => 'correct'],
            ['index' => 1, 'state' => 'correct'],
        ],
        'reader_name' => '  Anvar Karimov  ',
    ])->assertOk();

    expect($response->json('data.reader_name'))->toBe('Anvar Karimov')
        ->and(ReadingProbe::query()->value('reader_name'))->toBe('Anvar Karimov');

    $history = (string) $this->get('/uz/games/speed-reading/history')->assertOk()->getContent();

    expect($history)->toContain('Anvar Karimov');
});

it('stores no reader when the field was left empty', function (): void {
    $user = boardFlowUser();
    $passage = boardFlowPassage();

    $this->actingAs($user);
    $token = (string) $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start')
        ->assertOk()
        ->json('data.play_token');

    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => $token,
        'marks' => [['index' => 0, 'state' => 'correct']],
        'reader_name' => '   ',
    ])->assertOk();

    expect(ReadingProbe::query()->value('reader_name'))->toBeNull();
});

it('refuses a reader name longer than the column holds', function (): void {
    $user = boardFlowUser();
    $passage = boardFlowPassage();

    $this->actingAs($user);
    $token = (string) $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start')
        ->assertOk()
        ->json('data.play_token');

    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => $token,
        'marks' => [['index' => 0, 'state' => 'correct']],
        'reader_name' => str_repeat('a', 81),
    ])->assertStatus(422);
});

it('separates the public passages from the teacher own ones', function (): void {
    $user = boardFlowUser();
    $other = boardFlowUser();

    boardFlowPassage(['title' => 'Ommaviy matn']);
    boardFlowPassage([
        'title' => 'Shaxsiy matn',
        'user_id' => $user->getKey(),
        'visibility' => ReadingPassage::VISIBILITY_PRIVATE,
    ]);
    boardFlowPassage([
        'title' => 'Begona shaxsiy matn',
        'user_id' => $other->getKey(),
        'visibility' => ReadingPassage::VISIBILITY_PRIVATE,
    ]);

    $public = (string) $this->actingAs($user)->get('/uz/games/speed-reading')->assertOk()->getContent();
    $mine = (string) $this->actingAs($user)->get('/uz/games/speed-reading?tab=me')->assertOk()->getContent();

    // the public tab is public only — the teacher's own private text is not mixed into it
    expect($public)->toContain('Ommaviy matn')
        ->and($public)->not->toContain('Shaxsiy matn')
        ->and($public)->not->toContain('Begona shaxsiy matn');

    // and the own tab holds the teacher's own texts and nobody else's
    expect($mine)->toContain('Shaxsiy matn')
        ->and($mine)->not->toContain('Begona shaxsiy matn')
        ->and($mine)->not->toContain('Ommaviy matn');
});

it('offers the own tab to a signed-in teacher only', function (): void {
    $user = boardFlowUser();
    boardFlowPassage(['title' => 'Ommaviy matn']);

    $guest = (string) $this->get('/uz/games/speed-reading')->assertOk()->getContent();
    $member = (string) $this->actingAs($user)->get('/uz/games/speed-reading')->assertOk()->getContent();

    expect($guest)->not->toContain(e(__('speed_reading.filters.mine')))
        ->and($member)->toContain(e(__('speed_reading.filters.mine')));
});

it('shows a guest the public passages even when the own tab is asked for', function (): void {
    $owner = boardFlowUser();

    boardFlowPassage(['title' => 'Ommaviy matn']);
    boardFlowPassage([
        'title' => 'Shaxsiy matn',
        'user_id' => $owner->getKey(),
        'visibility' => ReadingPassage::VISIBILITY_PRIVATE,
    ]);

    $html = (string) $this->get('/uz/games/speed-reading?tab=me')->assertOk()->getContent();

    expect($html)->toContain('Ommaviy matn')
        ->and($html)->not->toContain('Shaxsiy matn');
});

it('keeps the open tab on the filter form and on the clear link', function (): void {
    $user = boardFlowUser();
    boardFlowPassage([
        'title' => 'Shaxsiy matn',
        'user_id' => $user->getKey(),
        'visibility' => ReadingPassage::VISIBILITY_PRIVATE,
        'language' => 'uz',
    ]);

    $html = (string) $this->actingAs($user)
        ->get('/uz/games/speed-reading?tab=me&language=uz')
        ->assertOk()
        ->getContent();

    expect($html)
        ->toContain('<input type="hidden" name="tab" value="me">')
        ->toContain(e(route('games.speed-reading.hub', ['locale' => 'uz', 'tab' => 'me'])));
});

it('names the thirty second length in seconds, so no two lengths share a label', function (): void {
    $passage = boardFlowPassage();

    $html = (string) $this->get('/uz/games/speed-reading/'.$passage->public_id)->assertOk()->getContent();
    $labels = [];

    foreach (ReadingProbeSession::durations() as $seconds) {
        $labels[] = $seconds % 60 === 0
            ? (string) __('speed_reading.board.duration_option', ['count' => intdiv($seconds, 60)])
            : (string) __('speed_reading.board.duration_option_seconds', ['count' => $seconds]);

        expect($html)->toContain('chooseDuration('.$seconds.')');
    }

    expect($labels)->toHaveCount(count(array_unique($labels)));
    expect($html)->toContain(e((string) __('speed_reading.board.duration_option_seconds', ['count' => 30])));
});

it('reads the lengths from the configuration', function (): void {
    config()->set('games.speed_reading.durations', [45, 90]);

    expect(ReadingProbeSession::durations())->toBe([45, 90]);

    $passage = boardFlowPassage();
    $html = (string) $this->get('/uz/games/speed-reading/'.$passage->public_id)->assertOk()->getContent();

    expect($html)->toContain('chooseDuration(45)')->toContain('chooseDuration(90)');
});
