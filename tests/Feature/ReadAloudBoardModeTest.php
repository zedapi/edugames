<?php

use App\Models\Plan;
use App\Models\ReadingPassage;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Reading\ReadingPassageText;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    config()->set('speech.enabled', true);
    config()->set('speech.languages', ['uz']);
    config()->set('speech.socket_origin', 'https://speech.test-origin.uz');
});

function modePassage(string $language = 'uz'): ReadingPassage
{
    $body = 'Bir kuni kichkina quyon ormonga chiqdi va katta daraxtni kordi';

    return ReadingPassage::query()->create([
        'public_id' => (string) Str::uuid(),
        'user_id' => null,
        'title' => 'Quyon',
        'language' => $language,
        'body' => $body,
        'word_count' => ReadingPassageText::wordCount($body),
        'visibility' => ReadingPassage::VISIBILITY_PUBLIC,
        'source' => ReadingPassage::SOURCE_MANUAL,
    ]);
}

function modeReader(string $planCode): User
{
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', $planCode)->firstOrFail();
    $now = now();

    Subscription::query()->create([
        'user_id' => $user->id,
        'plan_id' => $plan->id,
        'status' => 'active',
        'source' => 'test',
        'starts_at' => $now,
        'ends_at' => $now->copy()->addMonth()->endOfDay(),
        'current_period_starts_at' => $now,
        'current_period_ends_at' => $now->copy()->addMonth()->endOfDay(),
    ]);

    $user->unsetRelation('activeSubscription');

    return $user;
}

function modeBoard(ReadingPassage $passage, ?User $user = null): string
{
    $request = $user === null ? test() : test()->actingAs($user);
    $html = (string) $request->get('/uz/games/speed-reading/'.$passage->public_id)->assertOk()->getContent();

    return (string) preg_replace('/\\\\+/', '', html_entity_decode($html, ENT_QUOTES));
}

it('offers the mode group to a paying reader with the socket it will open', function (): void {
    $html = modeBoard(modePassage(), modeReader('premium'));

    expect($html)->toContain('data-sread-read-aloud="open"');
    expect($html)->toContain(__('speed_reading.board.mode_read_aloud'));
    expect($html)->toContain('wss://speech.test-origin.uz/speech/v1/stt/live');
    expect($html)->toContain('reanchor_after');
    expect($html)->not->toContain(__('speed_reading.board.mode_locked'));
});

it('keeps the option out of the toggle group while it cannot be chosen', function (): void {
    $passage = modePassage();

    $locked = modeBoard($passage, modeReader('free'));
    expect($locked)->toContain(__('speed_reading.board.mode_locked_action'));
    expect($locked)->not->toContain('readAloudChosen ? \'true\' : \'false\'');

    $open = modeBoard($passage, modeReader('premium'));
    expect($open)->toContain('readAloudChosen ? \'true\' : \'false\'');
    expect($open)->not->toContain(__('speed_reading.board.mode_locked_action'));
});

it('names the reader own allowance once today is spent', function (): void {
    $reader = modeReader('premium');
    $state = app(App\Services\Games\GameSessionState::class);
    $scope = $state->userScope((int) $reader->getKey());
    $state->putIn($scope, 'speech:day:'.now()->toDateString(), config('speech.daily_seconds_per_reader'), 3600);

    $html = modeBoard(modePassage(), $reader);

    expect($html)->toContain('data-sread-read-aloud="spent"');
    expect($html)->toContain(__('speed_reading.board.mode_spent'));
    expect($html)->toContain(__('speed_reading.board.mode_spent_action'));
    expect($html)->not->toContain('/pricing');
});

it('locks the option and names the plan for a free reader and for a guest', function (): void {
    $passage = modePassage();

    foreach ([modeReader('free'), null] as $reader) {
        $html = modeBoard($passage, $reader);

        expect($html)->toContain('data-sread-read-aloud="locked"');
        expect($html)->toContain(__('speed_reading.board.mode_locked'));
        expect($html)->toContain('/pricing');
    }
});

it('leaves the board untouched where no pack covers the passage', function (): void {
    $html = modeBoard(modePassage('de'), modeReader('premium'));

    expect($html)->not->toContain('data-sread-read-aloud');
    expect($html)->not->toContain(__('speed_reading.board.mode_read_aloud'));
    expect($html)->not->toContain('/v1/stt/live');
});

it('leaves the board untouched while the feature is off', function (): void {
    config()->set('speech.enabled', false);

    $html = modeBoard(modePassage(), modeReader('premium'));

    expect($html)->not->toContain('data-sread-read-aloud');
    expect($html)->not->toContain('/v1/stt/live');
});

it('hands the board the passage, its language and the claim it must release', function (): void {
    $passage = modePassage();
    $html = modeBoard($passage, modeReader('premium'));

    expect($html)->toContain('u0022passageu0022:u0022'.$passage->public_id.'u0022');
    expect($html)->toContain('u0022languageu0022:u0022uzu0022');
    expect($html)->toContain('/uz/games/speech/release');
    expect($html)->toContain('u0022microphone_allowedu0022:true');
    expect($html)->toContain('u0022Biru0022,u0022kuniu0022');
});

it('keeps the review group and the Stop control on every board', function (): void {
    // Both are rendered either way and shown by state, not by the server: the mode's own
    // server-side marker is data-sread-read-aloud, asserted above.
    $withMode = modeBoard(modePassage(), modeReader('premium'));
    expect($withMode)->toContain(__('speed_reading.board.review_correct'));
    expect($withMode)->toContain(__('speed_reading.board.stop_reading'));

    $withoutMode = modeBoard(modePassage('de'), modeReader('premium'));
    expect($withoutMode)->toContain(__('speed_reading.board.review_correct'));
    expect($withoutMode)->toContain(__('speed_reading.board.stop_reading'));
});
