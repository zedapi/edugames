<?php

use App\Models\ContentSet;
use App\Models\MediaAsset;
use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\GameHubCacheService;
use App\Services\Games\OnlineQuizService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;
use Tests\Support\OnlineQuizEdit;
use Tests\Support\GameSetEdit;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->owner = User::factory()->create();
});

it('writes every chosen value over a save that came after the set was loaded', function (string $gameKey): void {
    $loaded = GameSetFactory::create($this->owner, $gameKey);
    $chosen = $loaded->only(['title', 'description', 'language', 'visibility', 'grade_id']);
    $loaded->fresh()->forceFill([
        'title' => 'Boshqa oynada yozilgan nom',
        'description' => 'Boshqa oynada yozilgan, yetarlicha uzun tavsif.',
        'language' => 'ru',
        'visibility' => 'public',
        'grade_id' => null,
    ])->save();

    app(GameContentService::class)->update($this->owner, $loaded, GameSetFactory::payload($gameKey), revision: null);

    expect($loaded->fresh()->only(array_keys($chosen)))->toBe($chosen);
})->with([GameContentService::GAME_TUG_OF_WAR, GameContentService::GAME_MATCH_PAIRS, GameContentService::GAME_GROUPING]);

it('keeps the background another save chose when this one names none', function (): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_GROUPING);
    $set->forceFill(['config' => [...(array) $set->config, 'ground' => 'ocean']])->save();
    $loaded = $set->fresh();
    $set->forceFill(['config' => [...(array) $set->config, 'ground' => 'forest']])->save();

    app(GameContentService::class)->update($this->owner, $loaded, GameSetFactory::payload(GameContentService::GAME_GROUPING), revision: null);

    expect(data_get($set->fresh()->config, 'ground'))->toBe('forest');
});

it('writes the chosen background over another save that came after the set was loaded', function (): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_GROUPING);
    app(GameContentService::class)->update($this->owner, $set, GameSetFactory::payload(GameContentService::GAME_GROUPING, ['ground' => 'ocean']), revision: null);
    $loaded = $set->fresh();
    $set->fresh()->forceFill(['config' => [...(array) $loaded->config, 'ground' => 'forest']])->save();

    app(GameContentService::class)->update($this->owner, $loaded, GameSetFactory::payload(GameContentService::GAME_GROUPING, ['ground' => 'ocean']), revision: null);

    expect(data_get($set->fresh()->config, 'ground'))->toBe('ocean');
});

it('never brings back a cover another save removed after the set was loaded', function (): void {
    Storage::fake('local');
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_TUG_OF_WAR);
    $cover = MediaAsset::query()->create([
        'user_id' => $this->owner->getKey(),
        'disk' => 'local',
        'path' => 'covers/old.webp',
        'original_name' => 'old.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 6,
        'kind' => 'content-set-cover',
    ]);
    $set->forceFill(['cover_media_id' => $cover->getKey()])->save();
    $loaded = $set->fresh('coverMedia');
    $set->fresh()->forceFill(['cover_media_id' => null])->save();

    app(GameContentService::class)->update($this->owner, $loaded, GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR), revision: null);

    expect($set->fresh()->cover_media_id)->toBeNull();
});

it('refreshes the public lists when it hides a set another save made public', function (): void {
    $loaded = GameSetFactory::create($this->owner, GameContentService::GAME_TUG_OF_WAR);
    $loaded->fresh()->forceFill(['visibility' => 'public'])->save();
    $generation = app(GameHubCacheService::class)->publicGeneration();

    app(GameContentService::class)->update($this->owner, $loaded, GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR), revision: null);

    expect($loaded->fresh()->visibility)->toBe('private')
        ->and(app(GameHubCacheService::class)->publicGeneration())->not->toBe($generation);
});

it('answers not found when the set is gone before its row is locked', function (): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_GROUPING);
    $bound = false;
    $removed = false;
    ContentSet::retrieved(function (ContentSet $read) use ($set, &$bound): void {
        $bound = $bound || $read->is($set);
    });
    Event::listen(TransactionBeginning::class, function () use ($set, &$bound, &$removed): void {
        if ($bound && ! $removed) {
            $removed = true;
            DB::table('content_sets')->where('id', $set->getKey())->delete();
        }
    });

    $this->actingAs($this->owner)
        ->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, GameSetFactory::payload(GameContentService::GAME_GROUPING)))
        ->assertNotFound();

    expect($removed)->toBeTrue();
});

it('saves a set that was deleted after it was loaded and leaves it deleted', function (): void {
    $loaded = GameSetFactory::create($this->owner, GameContentService::GAME_GROUPING);
    $loaded->fresh()->delete();

    app(GameContentService::class)->update($this->owner, $loaded, GameSetFactory::payload(GameContentService::GAME_GROUPING, ['title' => 'Yangi nom']), revision: null);

    $stored = ContentSet::withTrashed()->findOrFail($loaded->getKey());

    expect($stored->title)->toBe('Yangi nom')
        ->and($stored->trashed())->toBeTrue();
});

function changedOnceLoaded(Model $row, array $values): void
{
    $changed = false;
    $row::retrieved(function (Model $read) use ($row, $values, &$changed): void {
        if (! $changed && $read->is($row)) {
            $changed = true;
            DB::table($row->getTable())->where('id', $row->getKey())->update($values);
        }
    });
}

it('hides a set another save made public after the switch had loaded it', function (): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_TUG_OF_WAR);
    $generation = app(GameHubCacheService::class)->publicGeneration();
    changedOnceLoaded($set, ['visibility' => 'public']);

    $this->actingAs($this->owner)
        ->patchJson('/uz/games/'.$set->uuid.'/visibility', ['visibility' => 'private'])
        ->assertOk()
        ->assertJsonPath('data.visibility', 'private');

    expect($set->fresh()->visibility)->toBe('private')
        ->and(app(GameHubCacheService::class)->publicGeneration())->not->toBe($generation);
});

it('keeps a set private when another save left it too few questions to be public', function (): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_TUG_OF_WAR);
    $set->forceFill(['items_count' => 50])->save();
    changedOnceLoaded($set, ['items_count' => 1]);

    $this->actingAs($this->owner)
        ->patchJson('/uz/games/'.$set->uuid.'/visibility', ['visibility' => 'public'])
        ->assertStatus(422)
        ->assertJsonPath('data.visibility', 'private');

    expect($set->fresh()->visibility)->toBe('private');
});

it('writes the quick title and description over another save', function (): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_TUG_OF_WAR);
    $set->forceFill(['title' => 'Birinchi nom', 'description' => 'Birinchi, yetarlicha uzun tavsif.'])->save();
    changedOnceLoaded($set, ['title' => 'Boshqa nom', 'description' => 'Boshqa oynada yozilgan uzun tavsif.']);

    $this->actingAs($this->owner)
        ->patchJson('/uz/games/'.$set->uuid.'/meta', ['title' => 'Birinchi nom', 'description' => 'Birinchi, yetarlicha uzun tavsif.'])
        ->assertOk()
        ->assertJsonPath('data.title', 'Birinchi nom');

    expect($set->fresh()->only(['title', 'description']))->toBe(['title' => 'Birinchi nom', 'description' => 'Birinchi, yetarlicha uzun tavsif.']);
});

it('writes the quick switches of an online quiz over another save', function (string $path, array $sent, array $stored, array $meanwhile): void {
    $quiz = OnlineQuizSubject::query()->create([
        'user_id' => $this->owner->getKey(),
        'name' => 'Birinchi nom',
        'slug' => 'birinchi-nom',
        'description' => 'Birinchi tavsif',
        'language' => 'uz',
        'visibility' => 'private',
    ]);
    changedOnceLoaded($quiz, $meanwhile);

    $this->actingAs($this->owner)
        ->patchJson('/uz/games/online-quiz/subjects/'.$quiz->getKey().'/'.$path, $sent)
        ->assertOk();

    expect($quiz->fresh()->only(array_keys($stored)))->toBe($stored);
})->with([
    'visibility' => ['visibility', ['visibility' => 'private'], ['visibility' => 'private'], ['visibility' => 'public']],
    'title and description' => ['meta', ['title' => 'Birinchi nom', 'description' => 'Birinchi tavsif'], ['name' => 'Birinchi nom', 'description' => 'Birinchi tavsif'], ['name' => 'Boshqa nom', 'description' => 'Boshqa tavsif']],
]);

it('shows the new title of an online quiz in the list a host picks from', function (): void {
    $quiz = OnlineQuizSubject::query()->create([
        'user_id' => $this->owner->getKey(),
        'name' => 'Birinchi nom',
        'slug' => 'birinchi-nom',
        'language' => 'uz',
        'visibility' => 'private',
    ]);
    $names = fn (): array => array_column(app(OnlineQuizService::class)->subjectCatalog($this->owner)['data'], 'name');
    expect($names())->toBe(['Birinchi nom']);

    app(OnlineQuizService::class)->changeMeta($quiz, 'Yangi nom', null);

    expect($names())->toBe(['Yangi nom']);
});

function staleQuiz(User $owner, array $values = []): OnlineQuizSubject
{
    return OnlineQuizSubject::query()->create([
        'user_id' => $owner->getKey(),
        'name' => 'Birinchi nom',
        'slug' => 'birinchi-nom',
        'description' => 'Birinchi tavsif',
        'language' => 'uz',
        'visibility' => 'private',
        ...$values,
    ]);
}

function staleQuizPayload(array $values = []): array
{
    return [
        'name' => 'Birinchi nom',
        'description' => 'Birinchi tavsif',
        'language' => 'uz',
        'visibility' => 'private',
        'questions' => array_map(fn (int $number): array => [
            'question_text' => 'Savol '.$number,
            'option_a' => 'A',
            'option_b' => 'B',
            'correct_option' => 0,
            'time_limit_sec' => 30,
            'points' => 100,
        ], [1, 2, 3]),
        ...$values,
    ];
}

it('writes every chosen value of an online quiz over a save that came after it was loaded', function (): void {
    $loaded = staleQuiz($this->owner)->fresh(['questions', 'coverMedia']);
    $chosen = $loaded->only(['name', 'description', 'language', 'visibility']);
    $loaded->fresh()->forceFill([
        'name' => 'Boshqa nom',
        'description' => 'Boshqa tavsif',
        'language' => 'ru',
        'visibility' => 'public',
    ])->save();

    $saved = app(OnlineQuizService::class)->updateSubject($loaded, OnlineQuizEdit::opened($loaded, staleQuizPayload()));

    expect($loaded->fresh()->only(array_keys($chosen)))->toBe($chosen)
        ->and($saved->only(array_keys($chosen)))->toBe($chosen)
        ->and($saved->questions)->toHaveCount(3)
        ->and($loaded->only(array_keys($chosen)))->toBe($chosen)
        ->and($loaded->questions)->toHaveCount(3);
});

it('keeps the theme of an online quiz another save chose when this one names none', function (): void {
    $loaded = staleQuiz($this->owner);
    $quizzes = app(OnlineQuizService::class);
    $theme = ['preset' => 'ocean'];
    $quizzes->updateSubject($loaded->fresh(), OnlineQuizEdit::opened($loaded, staleQuizPayload(['theme' => $theme])));
    $stored = data_get($loaded->fresh()->config, 'theme');

    $quizzes->updateSubject($loaded, OnlineQuizEdit::opened($loaded, staleQuizPayload()));

    expect($stored)->not->toBe($quizzes->normalizeThemeConfig([]))
        ->and(data_get($loaded->fresh()->config, 'theme'))->toBe($stored);
});

it('never brings back a cover of an online quiz another save removed', function (): void {
    Storage::fake('local');
    $cover = MediaAsset::query()->create([
        'user_id' => $this->owner->getKey(),
        'disk' => 'local',
        'path' => 'covers/old.webp',
        'original_name' => 'old.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 6,
        'kind' => 'content-set-cover',
    ]);
    $loaded = staleQuiz($this->owner, ['cover_media_id' => $cover->getKey()])->fresh('coverMedia');
    $loaded->fresh()->forceFill(['cover_media_id' => null])->save();

    app(OnlineQuizService::class)->updateSubject($loaded, OnlineQuizEdit::opened($loaded, staleQuizPayload()));

    expect($loaded->fresh()->cover_media_id)->toBeNull()
        ->and($loaded->coverMedia)->toBeNull();
});

it('reads the questions of an online quiz only after its row is locked', function (): void {
    $quiz = staleQuiz($this->owner);
    $payload = OnlineQuizEdit::opened($quiz, staleQuizPayload());
    $outermost = DB::transactionLevel();
    $reads = [];
    DB::listen(function (QueryExecuted $query) use (&$reads, $outermost): void {
        if (DB::transactionLevel() > $outermost && str_starts_with($query->sql, 'select')) {
            $reads[] = Str::match('/from "(\w+)"/', $query->sql);
        }
    });

    app(OnlineQuizService::class)->updateSubject($quiz, $payload);

    expect(array_slice($reads, 0, 2))->toBe(['online_quiz_subjects', 'online_quiz_questions']);
});

it('gives an online quiz one fingerprint however it was loaded', function (): void {
    $quiz = staleQuiz($this->owner, ['grade_id' => null, 'config' => null]);
    $quizzes = app(OnlineQuizService::class);
    $quizzes->saveQuestion($quiz, [...staleQuizPayload()['questions'][0], 'option_c' => null]);
    $quizzes->saveQuestion($quiz, staleQuizPayload()['questions'][1]);
    $texts = $quiz->fresh();
    $texts->setRawAttributes(array_map(fn (mixed $value): mixed => is_int($value) ? (string) $value : $value, $texts->getAttributes()), true);
    $questions = $texts->questions()->orderByDesc('id')->get()->each(
        fn ($question) => $question->setRawAttributes(array_map(fn (mixed $value): mixed => is_int($value) ? (string) $value : $value, $question->getAttributes()), true),
    );
    $opened = OnlineQuizEdit::revision($quiz);

    expect($opened)->toMatch('/^[a-f0-9]{64}$/')
        ->and($quizzes->revision($texts, $questions))->toBe($opened);

    $quizzes->updateSubject($quiz, ['revision' => $opened, ...staleQuizPayload([
        'questions' => $quiz->fresh()->questions->map->only(['question_text', 'option_a', 'option_b', 'option_c', 'option_d', 'correct_option', 'time_limit_sec', 'points'])->all(),
    ])]);

    expect($quiz->fresh()->config)->not->toBeNull()
        ->and(OnlineQuizEdit::revision($quiz))->toBe($opened);
});

it('sees every edited value of an online quiz in its fingerprint', function (string $table, array $values): void {
    $quiz = staleQuiz($this->owner);
    $question = app(OnlineQuizService::class)->saveQuestion($quiz, [...staleQuizPayload()['questions'][0], 'option_c' => 'C', 'option_d' => 'D']);
    $opened = OnlineQuizEdit::revision($quiz);
    Schema::disableForeignKeyConstraints();

    DB::table($table)->where('id', $table === 'online_quiz_subjects' ? $quiz->getKey() : $question->getKey())->update($values);

    expect(OnlineQuizEdit::revision($quiz))->not->toBe($opened);
})->with([
    'grade' => ['online_quiz_subjects', ['grade_id' => 7]],
    'grades' => ['online_quiz_subjects', ['config' => '{"grade_ids":[7,8]}']],
    'subject' => ['online_quiz_subjects', ['subject_id' => 7]],
    'other subject' => ['online_quiz_subjects', ['config' => '{"subject_selection":"other"}']],
    'cover' => ['online_quiz_subjects', ['cover_media_id' => 7]],
    'language' => ['online_quiz_subjects', ['language' => 'ru']],
    'theme' => ['online_quiz_subjects', ['config' => '{"theme":{"preset":"ocean"}}']],
    'another setting' => ['online_quiz_subjects', ['config' => '{"another":1}']],
    'question' => ['online_quiz_questions', ['question_text' => 'X']],
    'option a' => ['online_quiz_questions', ['option_a' => 'X']],
    'option b' => ['online_quiz_questions', ['option_b' => 'X']],
    'option c' => ['online_quiz_questions', ['option_c' => 'X']],
    'option d' => ['online_quiz_questions', ['option_d' => 'X']],
    'time' => ['online_quiz_questions', ['time_limit_sec' => 31]],
    'points' => ['online_quiz_questions', ['points' => 101]],
    'picture' => ['online_quiz_questions', ['image_media_id' => 7]],
]);

it('leaves the fingerprint of an online quiz alone when nothing edited changed', function (): void {
    $quiz = staleQuiz($this->owner);
    $opened = OnlineQuizEdit::revision($quiz);

    DB::table('online_quiz_subjects')->where('id', $quiz->getKey())->update(['updated_at' => now()->addHour(), 'slug' => 'boshqa', 'is_active' => false]);

    expect(OnlineQuizEdit::revision($quiz))->toBe($opened);
});
