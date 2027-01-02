<?php

use App\Models\Plan;
use App\Models\ReadingPassage;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ReadingPassageEdit;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeaders(trustedBrowserContextHeaders());
    $this->seed(PlansSeeder::class);
});

function authoringUser(string $planCode = 'premium'): User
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
        'ends_at' => $now->copy()->addMonths((int) $plan->duration_months)->endOfDay(),
        'current_period_starts_at' => $now,
        'current_period_ends_at' => $now->copy()->addMonth()->endOfDay(),
    ]);

    return $user;
}

function passagePayload(array $overrides = []): array
{
    return array_merge([
        'title' => 'Kuzgi bog',
        'language' => 'uz',
        'grade_label' => '3-sinf',
        'body' => "Kuzda bog sarg'ayadi va daraxtlar barglarini to'kadi. Bolalar bog ichida yurib, tushgan barglarni yig'ishadi.",
        'visibility' => 'private',
    ], $overrides);
}

it('lets a subscriber write a passage by hand and counts its words on the server', function (): void {
    $user = authoringUser();

    $response = $this->actingAs($user)->post('/uz/games/speed-reading', passagePayload());

    $passage = ReadingPassage::query()->firstOrFail();
    $response->assertRedirect(route('games.speed-reading.play', ['locale' => 'uz', 'passage' => $passage->public_id]));
    expect($passage->user_id)->toBe($user->getKey());
    expect($passage->source)->toBe(ReadingPassage::SOURCE_MANUAL);
    expect($passage->word_count)->toBe(14);
});

it('refuses a passage shorter than ten words', function (): void {
    $user = authoringUser();

    $this->actingAs($user)
        ->post('/uz/games/speed-reading', passagePayload(['body' => 'Kuzda bog sargayadi va daraxtlar barglarini tokadi hamda']))
        ->assertSessionHasErrors('body');

    expect(ReadingPassage::query()->count())->toBe(0);
});

it('keeps the authoring pages behind the subscription gate', function (): void {
    $this->get('/uz/games/speed-reading/create')->assertRedirect();

    $withoutSubscription = User::factory()->create();
    Subscription::query()->create([
        'user_id' => $withoutSubscription->getKey(),
        'plan_id' => Plan::query()->where('code', 'free')->firstOrFail()->getKey(),
        'status' => 'refunded',
        'source' => 'payment',
        'starts_at' => now()->subMonths(2),
        'ends_at' => now(),
        'current_period_starts_at' => now()->subMonths(2),
        'current_period_ends_at' => now(),
    ]);

    $this->actingAs($withoutSubscription)
        ->get('/uz/games/speed-reading/create')
        ->assertRedirect(\App\Support\Localization::path('/pricing'));

    $this->actingAs($withoutSubscription)
        ->postJson('/uz/games/speed-reading', passagePayload())
        ->assertStatus(402)
        ->assertJsonPath('message', __('billing.subscription_required'));

    expect(ReadingPassage::query()->count())->toBe(0);
});

it('refuses to edit a passage owned by another account', function (): void {
    $owner = authoringUser();
    $other = authoringUser();

    $this->actingAs($owner)->post('/uz/games/speed-reading', passagePayload());
    $passage = ReadingPassage::query()->firstOrFail();

    $this->actingAs($other)
        ->put('/uz/games/speed-reading/'.$passage->public_id, passagePayload(['title' => 'O‘zgartirildi']))
        ->assertNotFound();

    expect($passage->fresh()->title)->toBe('Kuzgi bog');
});

it('publishes a passage to every reader when the teacher makes it public', function (): void {
    $owner = authoringUser();

    $this->actingAs($owner)->post('/uz/games/speed-reading', passagePayload(['visibility' => 'public']));
    $passage = ReadingPassage::query()->firstOrFail();

    expect($passage->visibility)->toBe(ReadingPassage::VISIBILITY_PUBLIC);

    $this->post('/logout');
    $this->get('/uz/games/speed-reading/'.$passage->public_id)->assertOk();
});

it('carries the interface strings in all five locales and the admin strings in two', function (): void {
    $reference = array_keys(dotKeys(require base_path('lang/en/speed_reading.php')));

    foreach (['uz', 'ru', 'de', 'es'] as $locale) {
        $keys = array_keys(dotKeys(require base_path('lang/'.$locale.'/speed_reading.php')));

        expect(array_diff($reference, $keys))->toBe([]);
        expect(array_diff($keys, $reference))->toBe([]);
    }

    foreach (['uz', 'en'] as $locale) {
        expect(data_get(require base_path('lang/'.$locale.'/admin.php'), 'reading.navigation_label'))->not->toBeEmpty();
    }

    foreach (['ru', 'de', 'es'] as $locale) {
        expect(file_exists(base_path('lang/'.$locale.'/admin.php')))->toBeFalse();
    }
});

function dotKeys(array $values, string $prefix = ''): array
{
    $keys = [];

    foreach ($values as $key => $value) {
        $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;

        if (is_array($value)) {
            $keys += dotKeys($value, $path);

            continue;
        }

        $keys[$path] = $value;
    }

    return $keys;
}

it('renders the catalogue and the history pages', function (): void {
    $user = authoringUser();
    $this->actingAs($user)->post('/uz/games/speed-reading', passagePayload(['visibility' => 'public']));

    $this->actingAs($user)->get('/uz/games/speed-reading')->assertOk()->assertSee('Kuzgi bog');
    $this->actingAs($user)->get('/uz/games/speed-reading/history')->assertOk();
});

it('keeps the history page behind a sign-in', function (): void {
    $this->get('/uz/games/speed-reading/history')->assertRedirect();
});

it('renders the authoring form for a subscriber', function (): void {
    $user = authoringUser();

    $this->actingAs($user)->get('/uz/games/speed-reading/create')->assertOk()->assertSee('speedReadingForm', false);

    $this->actingAs($user)->post('/uz/games/speed-reading', passagePayload());
    $passage = ReadingPassage::query()->firstOrFail();

    $this->actingAs($user)->get('/uz/games/speed-reading/'.$passage->public_id.'/edit')->assertOk();
});

it('stores the syllable split for an Uzbek passage and renders the words divided', function (): void {
    $user = authoringUser();

    $this->actingAs($user)->post('/uz/games/speed-reading', passagePayload([
        'body' => "Salom bolalar. Bugun biz maktabga boramiz va yangi kitob o'qiymiz. Kuzda bog sarg'ayadi.",
        'syllable_split' => '1',
    ]));

    $passage = ReadingPassage::query()->firstOrFail();
    expect($passage->syllable_split)->toBeTrue();

    $board = $this->actingAs($user)->get('/uz/games/speed-reading/'.$passage->public_id);

    $board->assertOk()
        ->assertSee('<span class="sread-syllable">Sa</span><span class="sread-syllable">lom</span>', false)
        ->assertSee('<span class="sread-syllable">mak</span><span class="sread-syllable">tab</span><span class="sread-syllable">ga</span>', false)
        ->assertSee("wordLabel(0, 'Salom')", false)
        ->assertDontSee('Sa-lom');
});

it('leaves the words whole when the passage does not carry the flag', function (): void {
    $user = authoringUser();

    $this->actingAs($user)->post('/uz/games/speed-reading', passagePayload([
        'body' => "Salom bolalar. Bugun biz maktabga boramiz va yangi kitob o'qiymiz. Kuzda bog sarg'ayadi.",
        'syllable_split' => '0',
    ]));

    $passage = ReadingPassage::query()->firstOrFail();
    expect($passage->syllable_split)->toBeFalse();

    $this->actingAs($user)->get('/uz/games/speed-reading/'.$passage->public_id)
        ->assertOk()
        ->assertDontSee('sread-syllable', false);
});

it('forces the flag off for a passage written in another language', function (): void {
    $user = authoringUser();

    $this->actingAs($user)->post('/uz/games/speed-reading', passagePayload([
        'language' => 'en',
        'body' => 'The children read this short passage aloud every morning before the first lesson begins.',
        'syllable_split' => '1',
    ]))->assertRedirect();

    expect(ReadingPassage::query()->firstOrFail()->syllable_split)->toBeFalse();
});

it('clears the flag when the box is unticked on an edit', function (): void {
    $user = authoringUser();

    $this->actingAs($user)->post('/uz/games/speed-reading', passagePayload(['syllable_split' => '1']));
    $passage = ReadingPassage::query()->firstOrFail();
    expect($passage->syllable_split)->toBeTrue();

    $this->actingAs($user)->put('/uz/games/speed-reading/'.$passage->public_id, ReadingPassageEdit::opened($passage, passagePayload([
        'syllable_split' => '0',
    ])))->assertRedirect();

    expect($passage->fresh()->syllable_split)->toBeFalse();
});

it('folds a curly apostrophe into the ascii one the splitter reads', function (): void {
    $user = authoringUser();

    $this->actingAs($user)->post('/uz/games/speed-reading', passagePayload([
        'body' => "Bolalar bog\u{2BB}da o\u{2019}ynashdi va kitob o\u{2BB}qishdi. Ular yangi she\u{2BC}rni yod olishdi birga.",
        'syllable_split' => '1',
    ]));

    $passage = ReadingPassage::query()->firstOrFail();

    expect($passage->body)->not->toContain("\u{2BB}")
        ->and($passage->body)->not->toContain("\u{2019}")
        ->and($passage->body)->not->toContain("\u{2BC}")
        ->and($passage->body)->toContain("o'qishdi");
});
