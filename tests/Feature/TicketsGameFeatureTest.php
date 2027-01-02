<?php

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GameSetEdit;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(EducationSeeder::class);
    Cache::flush();
    Storage::fake('local');
});

function ticketsPayload(array $overrides = []): array
{
    $subject = EducationSubject::query()->with('grades:id')->whereHas('grades')->first();
    $gradeId = $subject?->grades->first()?->getKey() ?? EducationGrade::query()->value('id');

    return array_replace([
        'game_key' => GameContentService::GAME_TICKETS,
        'title' => 'Tarix biletlari',
        'description' => 'Yakuniy nazorat uchun bilet to‘plami.',
        'language' => 'uz',
        'grade_id' => $gradeId,
        'grade_ids' => [$gradeId],
        'subject_id' => (string) ($subject?->getKey() ?? 'other'),
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'questions' => [
            ['ticket' => 1, 'question' => 'Poytaxt qayer?', 'answer' => 'Toshkent'],
            ['ticket' => 1, 'question' => 'Eng katta sayyora?', 'answer' => 'Yupiter'],
            ['ticket' => 1, 'question' => 'Eng katta okean?', 'answer' => 'Tinch okean'],
            ['ticket' => 2, 'question' => '2+2 nechaga teng?', 'answer' => '4'],
            ['ticket' => 2, 'question' => '3*3 nechaga teng?', 'answer' => '9'],
        ],
    ], $overrides);
}

it('creates and renders a complete ticket set through the standard game flow', function () {
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->get('/uz/games/create?game=tickets')
        ->assertOk()
        ->assertSee('ticketsBuilder', false);

    $this->actingAs($owner)
        ->post('/uz/games', ticketsPayload())
        ->assertRedirect();

    $set = ContentSet::query()->with('items')->firstOrFail();

    expect(data_get($set->config, 'game_key'))->toBe(GameContentService::GAME_TICKETS)
        ->and($set->items_count)->toBe(5)
        ->and($set->items->where('type', GameContentService::ITEM_TICKETS))->toHaveCount(5);

    $board = app(GameContentService::class)->ticketsBoard($set);
    expect($board['ticketCount'])->toBe(2)
        ->and($board['questionCount'])->toBe(5)
        ->and($board['tickets'][0]['questions'])->toHaveCount(3);

    $this->actingAs($owner)
        ->get('/uz/games/tickets?tab=me')
        ->assertOk()
        ->assertSee('Tarix biletlari');

    $this->actingAs($owner)
        ->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertSee('Poytaxt qayer?')
        ->assertSee('Toshkent');

    $this->actingAs($owner)
        ->get('/uz/games/'.$set->uuid.'/edit')
        ->assertOk()
        ->assertSee('ticketsBuilder', false);

    $this->actingAs($owner)
        ->get('/uz/games/tickets/'.$set->uuid)
        ->assertOk()
        ->assertSee('ticketsGame', false);
});

it('updates ticket questions and removes deleted items', function () {
    $owner = User::factory()->create();
    $this->actingAs($owner)->post('/uz/games', ticketsPayload())->assertRedirect();
    $set = ContentSet::query()->with('items')->firstOrFail();
    $existing = app(GameContentService::class)->ticketsEditorQuestions($set);

    $payload = ticketsPayload([
        'title' => 'Yangilangan biletlar',
        'questions' => array_merge(
            [['id' => $existing[0]['persistedId'], 'ticket' => 1, 'question' => 'Yangi savol', 'answer' => 'Yangi javob']],
            collect(range(1, 4))
                ->map(fn (int $i): array => ['ticket' => 2, 'question' => 'Qoshimcha savol '.$i, 'answer' => 'Javob '.$i])
                ->all(),
        ),
    ]);

    $this->actingAs($owner)->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, $payload))->assertRedirect();

    $fresh = $set->fresh('items');
    expect($fresh->title)->toBe('Yangilangan biletlar')
        ->and($fresh->items_count)->toBe(5)
        ->and($fresh->items->pluck('prompt'))->toContain('Yangi savol')
        ->and($fresh->items->pluck('prompt'))->not->toContain('Eng katta sayyora?');
});

it('opens the edit builder of an other-subject set with that subject selected', function () {
    $owner = User::factory()->create();
    $this->actingAs($owner)->post('/uz/games', ticketsPayload(['subject_id' => 'other']))->assertRedirect();
    $set = ContentSet::query()->firstOrFail();

    expect($set->subject_id)->toBeNull()
        ->and(data_get($set->config, 'subject_fallback'))->toBe('other');

    $this->actingAs($owner)
        ->get('/uz/games/'.$set->uuid.'/edit')
        ->assertOk()
        ->assertSee('\u0022subjectId\u0022:\u0022other\u0022', false);
});

it('exposes the tickets language pills as a labelled toggle group', function () {
    $owner = User::factory()->create();

    $html = $this->actingAs($owner)
        ->get('/uz/games/create?game=tickets')
        ->assertOk()
        ->getContent();

    expect($html)->toContain('id="ticketsLanguageLabel"')
        ->and($html)->toContain('role="group" aria-labelledby="ticketsLanguageLabel"')
        ->and($html)->toMatch('/id="ticketsLanguageLabel"(?:(?!<\/div>).)*<span class="text-error-500" aria-hidden="true">\*<\/span>/s');

    foreach (\App\Support\ContentLanguages::quickCodes() as $code) {
        expect($html)->toContain(":aria-pressed=\"language === '{$code}'\"");
    }
});

it('rejects a ticket that exceeds the max questions per ticket', function () {
    $owner = User::factory()->create();
    $max = (int) config('games.tickets.max_questions_per_ticket', 5);

    $tooMany = collect(range(1, $max + 1))
        ->map(fn (int $index): array => ['ticket' => 1, 'question' => 'Savol '.$index, 'answer' => 'Javob '.$index])
        ->all();

    $this->actingAs($owner)
        ->post('/uz/games', ticketsPayload(['questions' => $tooMany]))
        ->assertSessionHasErrors('questions');
});

it('requires at least one complete question', function () {
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->post('/uz/games', ticketsPayload(['questions' => []]))
        ->assertSessionHasErrors('questions');
});

it('enforces private access, ownership, validation, and tickets delete redirect', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $this->actingAs($owner)->post('/uz/games', ticketsPayload())->assertRedirect();
    $set = ContentSet::query()->firstOrFail();

    $this->actingAs($other)->get('/uz/games/'.$set->uuid)->assertNotFound();
    $this->actingAs($other)->get('/uz/games/'.$set->uuid.'/edit')->assertForbidden();
    $this->actingAs($other)->get('/uz/games/tickets/'.$set->uuid)->assertNotFound();
    $this->actingAs($other)->delete('/uz/games/'.$set->uuid)->assertForbidden();

    $this->actingAs($owner)
        ->delete('/uz/games/'.$set->uuid)
        ->assertRedirect('/uz/games/tickets?tab=me');
    $this->assertSoftDeleted('content_sets', ['id' => $set->getKey()]);
});

it('provides tickets interface copy in every enabled locale', function () {
    foreach (array_keys((array) config('localization.enabled', [])) as $locale) {
        app()->setLocale($locale);

        expect(__('tickets.hub_title'))->not->toBe('tickets.hub_title')
            ->and(__('tickets.builder.add_ticket'))->not->toBe('tickets.builder.add_ticket')
            ->and(__('tickets.play.reveal'))->not->toBe('tickets.play.reveal')
            ->and(__('tickets.validation.questions_required'))->not->toBe('tickets.validation.questions_required');
    }
});

it('claims only an owner uploaded temporary image for a ticket question', function () {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();

    $ownedAsset = ticketsUploadTempQuestionImage($this, $owner);
    $foreignAsset = ticketsUploadTempQuestionImage($this, $stranger);

    $payload = ticketsPayload();
    $payload['questions'][0]['temp_image_uuid'] = (string) $ownedAsset->uuid;
    $payload['questions'][1]['temp_image_uuid'] = (string) $foreignAsset->uuid;

    $this->actingAs($owner)
        ->post('/uz/games', $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $set = ContentSet::query()->where('owner_id', $owner->getKey())->latest('id')->firstOrFail();
    $items = $set->items()->orderBy('sort_order')->get();

    expect((int) $items[0]->media_id)->toBe((int) $ownedAsset->getKey())
        ->and($items[1]->media_id)->toBeNull()
        ->and((int) $foreignAsset->fresh()->user_id)->toBe((int) $stranger->getKey());

    $board = app(GameContentService::class)->ticketsBoard($set->fresh(), 'uz');

    expect($board['tickets'][0]['questions'][0]['imageUrl'])->not->toBe('')
        ->and($board['tickets'][0]['questions'][1]['imageUrl'])->toBe('');
});

it('rejects an oversized ticket question image on the server', function () {
    $owner = User::factory()->create();

    $payload = ticketsPayload();
    $payload['questions'][0]['image'] = UploadedFile::fake()
        ->create('huge.png', (int) config('games.questions.image_max_kb', 2048) + 512, 'image/png');

    $this->actingAs($owner)
        ->post('/uz/games', $payload)
        ->assertSessionHasErrors('questions.0.image');

    expect(ContentSet::query()->count())->toBe(0);
});

function ticketsBuilderBootQuestions(string $html): array
{
    preg_match('/x-data="ticketsBuilder\(JSON\.parse\(\'(.*?)\'\), JSON\.parse\(/s', $html, $match);
    $boot = json_decode((string) json_decode('"'.html_entity_decode($match[1] ?? '', ENT_QUOTES).'"'), true);

    return (array) ($boot['questions'] ?? []);
}

it('keeps an old-input question image visible after a refused save on create and edit', function () {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $ownedAsset = ticketsUploadTempQuestionImage($this, $owner);
    $foreignAsset = ticketsUploadTempQuestionImage($this, $stranger);

    $oldInput = ticketsPayload();
    $oldInput['questions'][0]['temp_image_uuid'] = (string) $ownedAsset->uuid;
    $oldInput['questions'][1]['temp_image_uuid'] = (string) $foreignAsset->uuid;

    $created = ticketsBuilderBootQuestions($this->actingAs($owner)
        ->withSession(['_old_input' => $oldInput])
        ->get('/uz/games/create?game=tickets')
        ->assertOk()
        ->getContent());

    expect($created[0]['temp_image_uuid'])->toBe((string) $ownedAsset->uuid)
        ->and($created[0]['imagePreviewUrl'])->toContain((string) $ownedAsset->uuid)
        ->and($created[0]['imageName'])->toBe((string) $ownedAsset->original_name)
        ->and($created[1]['temp_image_uuid'])->toBe('')
        ->and($created[1]['imagePreviewUrl'])->toBe('');

    $payload = ticketsPayload();
    $payload['questions'][0]['temp_image_uuid'] = (string) ticketsUploadTempQuestionImage($this, $owner)->uuid;
    $this->actingAs($owner)->post('/uz/games', $payload)->assertRedirect();
    $set = ContentSet::query()->where('owner_id', $owner->getKey())->latest('id')->firstOrFail();
    $existing = app(GameContentService::class)->ticketsEditorQuestions($set);
    expect($existing[0]['existing_media_uuid'])->not->toBe('');

    $editOldInput = ticketsPayload();
    $editOldInput['questions'] = collect($existing)->map(fn (array $row): array => [
        'id' => $row['persistedId'],
        'ticket' => $row['ticket'],
        'question' => $row['question'],
        'answer' => $row['answer'],
        'existing_media_uuid' => $row['existing_media_uuid'],
        'temp_image_uuid' => '',
    ])->all();

    $edited = ticketsBuilderBootQuestions($this->actingAs($owner)
        ->withSession(['_old_input' => $editOldInput])
        ->get('/uz/games/'.$set->uuid.'/edit')
        ->assertOk()
        ->getContent());

    expect($edited[0]['existing_media_uuid'])->toBe($existing[0]['existing_media_uuid'])
        ->and($edited[0]['imagePreviewUrl'])->not->toBe('')
        ->and($edited[0]['imageName'])->not->toBe('');
});

function ticketsUploadTempQuestionImage(Tests\TestCase $test, User $user): App\Models\MediaAsset
{
    $data = $test->actingAs($user)
        ->post('/uz/games/questions/image/upload', [
            'image' => UploadedFile::fake()->image('ticket-'.Illuminate\Support\Str::random(6).'.png', 640, 640),
        ])
        ->assertOk()
        ->json('data');

    return App\Models\MediaAsset::query()->where('uuid', (string) $data['media_uuid'])->firstOrFail();
}

it('sends the tickets play page to the set language and canonicals it to the set page', function (): void {
    $owner = User::factory()->create();
    $this->actingAs($owner)->post('/uz/games', ticketsPayload())->assertRedirect();
    $set = ContentSet::query()->firstOrFail();
    $set->forceFill(['language' => 'uz'])->save();

    $this->actingAs($owner)
        ->get("/ru/games/tickets/{$set->uuid}")
        ->assertRedirect("http://localhost/uz/games/tickets/{$set->uuid}")
        ->assertStatus(301);

    $html = $this->actingAs($owner)->get("/uz/games/tickets/{$set->uuid}")->assertOk()->getContent();

    expect($html)
        ->toContain('<link rel="canonical" href="http://localhost/uz/games/'.$set->uuid.'">')
        ->not->toContain('hreflang=');
});
