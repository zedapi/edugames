<?php

use App\Console\Commands\ImportOfficialSetsCommand;
use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\EducationSubjectLevel;
use App\Models\FeatureUsage;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\GameProjectionService;
use App\Services\Games\OfficialSetImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;
use Tests\Support\GameSetEdit;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->setsDir = storage_path('framework/testing/official-sets-'.Str::random(8));
    File::ensureDirectoryExists($this->setsDir);

    $subject = EducationSubject::query()->create([
        'source_uuid' => 'official-subject-english',
        'code' => 'ENGLISH',
        'category' => 'curriculum',
        'name' => 'Ingliz tili (English)',
        'name_en' => 'English',
        'slug' => 'english',
        'is_active' => true,
        'sort_order' => 1,
    ]);

    EducationGrade::query()->where('number', '>=', 1)->get()->each(function (EducationGrade $grade) use ($subject): void {
        EducationSubjectLevel::query()->create([
            'subject_id' => $subject->id,
            'grade_id' => $grade->id,
            'grade_number' => $grade->number,
        ]);
    });

    $this->owner = User::factory()->create();
    config(['edugames.official_sets.owner_id' => $this->owner->id]);
});

afterEach(fn () => File::deleteDirectory($this->setsDir));

function officialSet(string $source, array $overrides = []): array
{
    return array_replace([
        'source' => $source,
        'game_key' => 'tug_of_war',
        'title' => 'English Vocabulary: Animals — Easy (A1)',
        'description' => 'Twelve easy questions about animal names for grades 1-4.',
        'language' => 'en',
        'subject_code' => 'ENGLISH',
        'grades' => [1, 2, 3, 4],
        'level' => 'easy',
        'cefr' => 'A1',
        'questions' => array_map(fn (int $n): array => [
            'prompt' => "Which animal is number {$n}?",
            'options' => ["Cat {$n}", "Dog {$n}", "Cow {$n}", "Hen {$n}"],
            'correct_option' => $n % 4,
        ], range(1, 12)),
    ], $overrides);
}

function writeOfficialSet(string $dir, array $set, ?string $name = null): void
{
    File::put($dir.'/'.($name ?? $set['source']).'.json', json_encode($set, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

function writeOfficialCover(string $dir, string $name = 'animals.webp'): string
{
    $covers = $dir.'/covers';
    File::ensureDirectoryExists($covers);
    File::copy(base_path('database/official-sets/covers/en-vocab-animals-a1.webp'), $covers.'/'.$name);

    return 'covers/'.$name;
}

function officialSetsFor(User $owner)
{
    return ContentSet::withTrashed()->where('owner_id', $owner->getKey())->get();
}

it('reports a dry run without writing anything', function (): void {
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));

    $this->artisan('content:import-official-sets', ['path' => $this->setsDir])
        ->expectsOutputToContain('Dry run')
        ->assertSuccessful();

    expect(officialSetsFor($this->owner))->toHaveCount(0);
});

it('imports a tug of war set past the free question cap without spending the owner quota', function (): void {
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));

    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])
        ->assertSuccessful();

    $set = officialSetsFor($this->owner)->sole();
    $expectedGradeIds = EducationGrade::query()->whereIn('number', [1, 2, 3, 4])->orderBy('number')->pluck('id')->all();

    expect($set->visibility)->toBe('public')
        ->and($set->language)->toBe('en')
        ->and($set->items()->count())->toBe(12)
        ->and(data_get($set->config, OfficialSetImporter::SOURCE_KEY))->toBe('en-vocab-animals-a1')
        ->and(data_get($set->config, 'grade_ids'))->toBe($expectedGradeIds)
        ->and($expectedGradeIds)->not->toBe([1, 2, 3, 4])
        ->and(FeatureUsage::query()->where('user_id', $this->owner->id)->count())->toBe(0);

    $first = $set->items()->orderBy('sort_order')->first();
    expect($first->options()->where('is_correct', true)->value('text'))->toBe('Dog 1');
});

it('imports a declared cover and reuses it when only set content changes', function (): void {
    $cover = writeOfficialCover($this->setsDir);
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1', ['cover' => $cover]));

    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])
        ->assertSuccessful();

    $set = officialSetsFor($this->owner)->sole();
    $coverId = $set->cover_media_id;

    expect($coverId)->not->toBeNull()
        ->and($set->coverMedia->kind)->toBe('content-set-cover')
        ->and($set->coverMedia->mime_type)->toBe('image/webp')
        ->and(data_get($set->config, OfficialSetImporter::COVER_HASH_KEY))->toBe(hash_file('sha256', $this->setsDir.'/'.$cover))
        ->and(MediaAsset::query()->count())->toBe(1);

    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1', [
        'cover' => $cover,
        'title' => 'English Vocabulary: Farm Animals — Easy (A1)',
    ]));

    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])
        ->assertSuccessful();

    expect($set->fresh()->cover_media_id)->toBe($coverId)
        ->and(MediaAsset::query()->count())->toBe(1);
});

it('reads a cover from the shared directory above the language directory', function (): void {
    $languageDir = $this->setsDir.'/en';
    File::ensureDirectoryExists($languageDir);
    $cover = writeOfficialCover($this->setsDir);
    writeOfficialSet($languageDir, officialSet('en-vocab-animals-a1', ['cover' => $cover]));

    $this->artisan('content:import-official-sets', ['path' => $languageDir, '--apply' => true])
        ->assertSuccessful();

    expect(ContentSet::query()->where('config->'.OfficialSetImporter::SOURCE_KEY, 'en-vocab-animals-a1')->firstOrFail()->cover_media_id)->not->toBeNull();
});

it('uploads a cover shared by several sets once and points every set at it', function (): void {
    $cover = writeOfficialCover($this->setsDir);
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1', ['cover' => $cover]));
    writeOfficialSet($this->setsDir, officialSet('en-vocab-pets-a1', ['cover' => $cover, 'title' => 'English Vocabulary: Pets — Easy (A1)']));

    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])
        ->assertSuccessful();

    $coverIds = ContentSet::query()->whereNotNull('config->'.OfficialSetImporter::SOURCE_KEY)->pluck('cover_media_id');

    expect($coverIds)->toHaveCount(2)
        ->and($coverIds->unique())->toHaveCount(1)
        ->and(MediaAsset::query()->where('kind', 'content-set-cover')->count())->toBe(1);
});

it('never shares a cover the builder replaced after the import', function (): void {
    $cover = writeOfficialCover($this->setsDir);
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1', ['cover' => $cover]));
    $import = fn () => $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])->assertSuccessful();
    $import();

    $first = ContentSet::query()->where('config->'.OfficialSetImporter::SOURCE_KEY, 'en-vocab-animals-a1')->firstOrFail();
    $manual = $first->coverMedia->replicate()->fill(['uuid' => (string) Str::uuid()]);
    $manual->save();
    $first->forceFill(['cover_media_id' => $manual->getKey()])->save();

    expect(app(OfficialSetImporter::class)->plan($this->setsDir.'/en-vocab-animals-a1.json', $this->owner)['status'])
        ->toBe(OfficialSetImporter::STATUS_UPDATE);

    writeOfficialSet($this->setsDir, officialSet('en-vocab-pets-a1', ['cover' => $cover, 'title' => 'English Vocabulary: Pets — Easy (A1)']));
    $import();

    $second = ContentSet::query()->where('config->'.OfficialSetImporter::SOURCE_KEY, 'en-vocab-pets-a1')->firstOrFail();

    expect($second->cover_media_id)->not->toBeNull()->not->toBe($manual->getKey())
        ->and($first->fresh()->cover_media_id)->toBe($second->cover_media_id);
});

it('never borrows another owner\'s cover for a shared image', function (): void {
    $other = User::factory()->create();
    $cover = writeOfficialCover($this->setsDir);
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1', ['cover' => $cover]));

    config(['edugames.official_sets.owner_id' => $other->getKey()]);
    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])->assertSuccessful();
    config(['edugames.official_sets.owner_id' => $this->owner->getKey()]);
    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])->assertSuccessful();

    $mine = ContentSet::query()->where('owner_id', $this->owner->getKey())->firstOrFail();

    expect($mine->coverMedia)->not->toBeNull()
        ->and((int) $mine->coverMedia->user_id)->toBe((int) $this->owner->getKey());
});

it('prefers the language directory\'s own cover over the shared one', function (): void {
    $languageDir = $this->setsDir.'/en';
    File::ensureDirectoryExists($languageDir.'/covers');
    File::ensureDirectoryExists($this->setsDir.'/covers');
    File::copy(base_path('database/official-sets/covers/en-vocab-animals-a1.webp'), $languageDir.'/covers/animals.webp');
    File::copy(base_path('database/official-sets/covers/en-vocab-colors-shapes-a1.webp'), $this->setsDir.'/covers/animals.webp');
    writeOfficialSet($languageDir, officialSet('en-vocab-animals-a1', ['cover' => 'covers/animals.webp']));

    $plan = app(OfficialSetImporter::class)->plan($languageDir.'/en-vocab-animals-a1.json', $this->owner);

    expect($plan['cover_hash'])->toBe(hash_file('sha256', $languageDir.'/covers/animals.webp'));
});

it('rejects a cover that escapes only the shared directory', function (): void {
    $languageDir = $this->setsDir.'/en';
    File::ensureDirectoryExists($languageDir);
    $outside = dirname($this->setsDir).'/outside-'.Str::random(6).'.webp';
    File::copy(base_path('database/official-sets/covers/en-vocab-animals-a1.webp'), $outside);
    writeOfficialSet($languageDir, officialSet('en-vocab-animals-a1', ['cover' => '../'.basename($outside)]));

    try {
        expect(app(OfficialSetImporter::class)->plan($languageDir.'/en-vocab-animals-a1.json', $this->owner)['errors'])
            ->toBe(['cover must stay inside the official set directory.']);
    } finally {
        File::delete($outside);
    }
});

it('paces real cover uploads under the CDN rate limit and never paces a reused cover', function (): void {
    $waits = [];
    $pacer = new App\Support\CdnUploadPacer(1, function (float $seconds) use (&$waits): void {
        $waits[] = $seconds;
    });
    $importer = app(OfficialSetImporter::class)->usePacer($pacer);

    File::ensureDirectoryExists($this->setsDir.'/covers');
    File::copy(base_path('database/official-sets/covers/en-vocab-animals-a1.webp'), $this->setsDir.'/covers/one.webp');
    File::copy(base_path('database/official-sets/covers/en-vocab-colors-shapes-a1.webp'), $this->setsDir.'/covers/two.webp');
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1', ['cover' => 'covers/one.webp']));
    writeOfficialSet($this->setsDir, officialSet('en-vocab-pets-a1', ['cover' => 'covers/one.webp', 'title' => 'English Vocabulary: Pets — Easy (A1)']));
    writeOfficialSet($this->setsDir, officialSet('en-vocab-shapes-a1', ['cover' => 'covers/two.webp', 'title' => 'English Vocabulary: Shapes — Easy (A1)']));

    foreach (glob($this->setsDir.'/*.json') as $file) {
        $importer->apply($this->owner, $importer->plan($file, $this->owner));
    }

    expect($waits)->toHaveCount(1)
        ->and(MediaAsset::query()->where('kind', 'content-set-cover')->count())->toBe(2);
});

it('rejects a cover path that escapes the official set directory', function (): void {
    $outside = $this->setsDir.'-outside.webp';
    File::copy(
        base_path('database/official-sets/covers/en-vocab-animals-a1.webp'),
        $outside,
    );
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1', ['cover' => '../'.basename($outside)]));

    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])
        ->expectsOutputToContain('cover must stay inside the official set directory')
        ->assertFailed();
    File::delete($outside);

    expect(officialSetsFor($this->owner))->toHaveCount(0)
        ->and(MediaAsset::query()->count())->toBe(0);
});

it('rejects a non-image cover without importing a valid sibling set', function (): void {
    File::ensureDirectoryExists($this->setsDir.'/covers');
    File::put($this->setsDir.'/covers/not-an-image.webp', 'not an image');
    writeOfficialSet($this->setsDir, officialSet('a-valid-set'));
    writeOfficialSet($this->setsDir, officialSet('b-invalid-cover', ['cover' => 'covers/not-an-image.webp']));

    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])
        ->expectsOutputToContain('cover_image')
        ->expectsOutputToContain('nothing was written')
        ->assertFailed();

    expect(officialSetsFor($this->owner))->toHaveCount(0)
        ->and(MediaAsset::query()->count())->toBe(0);
});

it('applies the validated cover snapshot even if the source path changes afterward', function (): void {
    $cover = writeOfficialCover($this->setsDir);
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1', ['cover' => $cover]));
    $original = File::get($this->setsDir.'/'.$cover);
    $importer = app(OfficialSetImporter::class);
    $plan = $importer->plan($this->setsDir.'/en-vocab-animals-a1.json', $this->owner);

    File::copy(
        base_path('database/official-sets/covers/en-vocab-colors-shapes-a1.webp'),
        $this->setsDir.'/'.$cover,
    );

    $set = $importer->apply($this->owner, $plan);
    $asset = $set->coverMedia;

    expect($asset)->not->toBeNull()
        ->and(hash('sha256', Storage::disk('local')->get($asset->path)))->toBe(hash('sha256', $original))
        ->and(data_get($set->config, OfficialSetImporter::COVER_HASH_KEY))->toBe(hash('sha256', $original));
});

it('imports every supported game type with the builder item shapes', function (): void {
    writeOfficialSet($this->setsDir, officialSet('en-grammar-tf', [
        'game_key' => 'true_false',
        'questions' => array_map(fn (int $n): array => ['prompt' => "Statement number {$n} is grammatical.", 'correct' => $n % 2 === 0], range(1, 5)),
    ]));
    writeOfficialSet($this->setsDir, officialSet('en-vocab-pairs', [
        'game_key' => 'match_pairs',
        'questions' => array_map(fn (int $n): array => ['left' => "word {$n}", 'right' => "meaning {$n}"], range(1, 5)),
    ]));
    writeOfficialSet($this->setsDir, officialSet('en-board', [
        'game_key' => 'jeopardy',
        'board_rows' => 3,
        'point_step' => 100,
        'categories' => ['Nouns', 'Verbs', 'Adjectives'],
        'questions' => collect(['Nouns', 'Verbs', 'Adjectives'])
            ->flatMap(fn (string $category): array => array_map(fn (int $row): array => [
                'category' => $category,
                'points' => $row * 100,
                'prompt' => "{$category} clue {$row}",
                'answer' => "{$category} answer {$row}",
            ], [1, 2, 3]))
            ->all(),
    ]));

    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])
        ->assertSuccessful();

    $sets = officialSetsFor($this->owner)->keyBy(fn (ContentSet $set): string => data_get($set->config, OfficialSetImporter::SOURCE_KEY));

    expect($sets->keys()->sort()->values()->all())->toBe(['en-board', 'en-grammar-tf', 'en-vocab-pairs'])
        ->and($sets['en-grammar-tf']->items()->count())->toBe(5)
        ->and($sets['en-vocab-pairs']->items()->count())->toBe(5)
        ->and($sets['en-board']->items()->count())->toBe(9)
        ->and(data_get($sets['en-board']->config, 'categories'))->toBe(['Nouns', 'Verbs', 'Adjectives']);

    $labels = $sets['en-grammar-tf']->items()->orderBy('sort_order')->first()->options()->orderBy('sort_order')->pluck('text')->all();
    expect($labels)->toBe([__('games.true_label', [], 'en'), __('games.false_label', [], 'en')]);
});

it('leaves an unchanged set untouched and updates a changed one in place', function (): void {
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));
    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])->assertSuccessful();
    $set = officialSetsFor($this->owner)->sole();

    $this->travel(5)->minutes();
    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])
        ->expectsOutputToContain('Imported 0 set(s)')
        ->assertSuccessful();

    expect(officialSetsFor($this->owner))->toHaveCount(1)
        ->and($set->fresh()->updated_at->equalTo($set->updated_at))->toBeTrue();

    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1', ['title' => 'English Vocabulary: Farm Animals — Easy (A1)']));
    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])->assertSuccessful();

    expect(officialSetsFor($this->owner))->toHaveCount(1)
        ->and($set->fresh()->title)->toBe('English Vocabulary: Farm Animals — Easy (A1)')
        ->and(data_get($set->fresh()->config, OfficialSetImporter::SOURCE_KEY))->toBe('en-vocab-animals-a1');
});

it('writes nothing when any file in the batch is invalid', function (array $broken): void {
    writeOfficialSet($this->setsDir, officialSet('a-valid-set'));
    writeOfficialSet($this->setsDir, officialSet('b-broken-set', $broken), 'b-broken-set');

    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])
        ->expectsOutputToContain('nothing was written')
        ->assertFailed();

    expect(officialSetsFor($this->owner))->toHaveCount(0);
})->with([
    'correct option out of range' => [['questions' => array_map(fn (int $n): array => ['prompt' => "Q {$n}?", 'options' => ['a', 'b', 'c', 'd'], 'correct_option' => 4], range(1, 5))]],
    'duplicate prompt' => [['questions' => array_map(fn (int $n): array => ['prompt' => 'Same question?', 'options' => ["a{$n}", 'b', 'c', 'd'], 'correct_option' => 0], range(1, 5))]],
    'three options' => [['questions' => array_map(fn (int $n): array => ['prompt' => "Q {$n}?", 'options' => ['a', 'b', 'c'], 'correct_option' => 0], range(1, 5))]],
    'unknown grade number' => [['grades' => [42]]],
    'unknown subject' => [['subject_code' => 'NOPE']],
    'jeopardy board mismatch' => [['game_key' => 'jeopardy', 'board_rows' => 3, 'point_step' => 100, 'categories' => ['A', 'B', 'C'], 'questions' => [['category' => 'A', 'points' => 100, 'prompt' => 'p', 'answer' => 'a']]]],
    'source differs from file name' => [['source' => 'another-source']],
]);

it('rewrites the stored level when only the level of a set changes', function (): void {
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));
    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])->assertSuccessful();
    $set = officialSetsFor($this->owner)->sole();

    expect(data_get($set->config, 'official_level'))->toBe('easy');

    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1', ['level' => 'hard']));
    $plan = app(OfficialSetImporter::class)->plan($this->setsDir.'/en-vocab-animals-a1.json', $this->owner);

    expect($plan['status'])->toBe(OfficialSetImporter::STATUS_UPDATE);

    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])->assertSuccessful();

    expect(data_get($set->fresh()->config, 'official_level'))->toBe('hard');
});

function storeOfficialSetWithoutFlags(object $test): ContentSet
{
    writeOfficialSet($test->setsDir, officialSet('en-vocab-animals-a1'));
    $test->artisan('content:import-official-sets', ['path' => $test->setsDir, '--apply' => true])->assertSuccessful();

    $set = officialSetsFor($test->owner)->sole();
    $config = (array) $set->config;
    unset($config['official_ranked'], $config['official_indexed']);
    $set->forceFill(['config' => $config])->save();

    return $set->refresh();
}

it('leaves a set stored before the flags existed unchanged when its file carries none', function (): void {
    $set = storeOfficialSetWithoutFlags($this);

    expect($set->config)->not->toHaveKeys(['official_ranked'])
        ->and($set->config)->not->toHaveKeys(['official_indexed'])
        ->and(app(OfficialSetImporter::class)->plan($this->setsDir.'/en-vocab-animals-a1.json', $this->owner)['status'])->toBe('unchanged');

    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])
        ->expectsOutputToContain('Imported 0 set(s)')
        ->assertSuccessful();
});

it('updates and stores a flag that changed alone without touching the content hash', function (string $flag, string $storedKey, string $otherKey): void {
    $set = storeOfficialSetWithoutFlags($this);
    $file = $this->setsDir.'/en-vocab-animals-a1.json';
    $hash = data_get($set->config, 'official_hash');
    $status = fn (): string => app(OfficialSetImporter::class)->plan($file, $this->owner)['status'];
    $import = fn () => $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])->assertSuccessful();

    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1', [$flag => false]));
    expect($status())->toBe('update');
    $import();

    expect($set->fresh()->config)->toMatchArray([$storedKey => false, $otherKey => true, 'official_hash' => $hash])
        ->and($hash)->toBeString()->not->toBe('')
        ->and($status())->toBe('unchanged');

    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));
    expect($status())->toBe('update');
    $import();

    expect($set->fresh()->config)->toMatchArray([$storedKey => true, $otherKey => true])
        ->and($status())->toBe('unchanged');
})->with([
    'ranked' => ['ranked', 'official_ranked', 'official_indexed'],
    'indexed' => ['indexed', 'official_indexed', 'official_ranked'],
]);

it('refuses a flag that is not a boolean', function (string $flag, mixed $value): void {
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1', [$flag => $value]));

    $plan = app(OfficialSetImporter::class)->plan($this->setsDir.'/en-vocab-animals-a1.json', $this->owner);

    expect($plan['status'])->toBe('invalid')
        ->and($plan['errors'])->toBe([$flag.' must be true or false.']);

    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])
        ->expectsOutputToContain('nothing was written')
        ->assertFailed();

    expect(officialSetsFor($this->owner))->toHaveCount(0);
})->with(['ranked', 'indexed'])->with([
    'text' => ['false'],
    'zero' => [0],
    'null' => [null],
]);

it('keeps both flags when the owner edits an imported set in the builder', function (): void {
    writeOfficialSet($this->setsDir, officialSet('en-odd-one-out-animals', [
        'game_key' => 'odd_one_out',
        'ranked' => false,
        'indexed' => false,
    ]));
    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])->assertSuccessful();
    $set = officialSetsFor($this->owner)->sole();

    $this->actingAs($this->owner)
        ->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, GameSetFactory::payload(GameContentService::GAME_ODD_ONE_OUT, [
            'title' => 'Edited in the builder',
            'visibility' => 'public',
        ])))
        ->assertRedirect()
        ->assertSessionHasNoErrors()
        ->assertSessionMissing('error');

    $edited = $set->fresh();

    expect($edited->title)->toBe('Edited in the builder')
        ->and($edited->items()->orderBy('sort_order')->value('prompt'))->toBe('QA-PROMPT-01')
        ->and($edited->config)->toMatchArray([
            'official_ranked' => false,
            'official_indexed' => false,
        ]);
});

it('stores no level for an unranked set, reports it unchanged and restores the level once it is ranked again', function (): void {
    $file = $this->setsDir.'/en-odd-one-out-animals.json';
    $write = fn (array $flags) => writeOfficialSet($this->setsDir, officialSet('en-odd-one-out-animals', ['game_key' => 'odd_one_out', 'level' => 'medium', ...$flags]));
    $status = fn (): string => app(OfficialSetImporter::class)->plan($file, $this->owner)['status'];
    $import = fn () => $this->artisan('content:import-official-sets', ['path' => $file, '--apply' => true])->assertSuccessful();

    $write(['ranked' => false]);
    $import();
    $set = officialSetsFor($this->owner)->sole();

    expect($set->config)->toHaveKey('official_level')
        ->and($set->config['official_level'])->toBeNull()
        ->and($set->config['official_source'])->toBe('en-odd-one-out-animals')
        ->and($status())->toBe('unchanged');

    $write([]);
    expect($status())->toBe('update');
    $import();

    expect($set->fresh()->config)->toMatchArray(['official_level' => 'medium', 'official_ranked' => true])
        ->and($status())->toBe('unchanged');

    $write(['ranked' => false]);
    expect($status())->toBe('update');
    $import();

    expect($set->fresh()->config['official_level'])->toBeNull()
        ->and($status())->toBe('unchanged');
});

it('removes the level an unranked set was stored with before the rule', function (): void {
    writeOfficialSet($this->setsDir, officialSet('en-odd-one-out-animals', ['game_key' => 'odd_one_out', 'level' => 'medium', 'ranked' => false]));
    $status = fn (): string => app(OfficialSetImporter::class)->plan($this->setsDir.'/en-odd-one-out-animals.json', $this->owner)['status'];
    $import = fn () => $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])->assertSuccessful();
    $import();
    $set = officialSetsFor($this->owner)->sole();
    $set->forceFill(['config' => [...(array) $set->config, 'official_level' => 'medium']])->save();

    expect($set->fresh()->config)->toMatchArray(['official_level' => 'medium', 'official_ranked' => false])
        ->and($status())->toBe('update');

    $import();

    expect($set->fresh()->config)->toHaveKey('official_level', null)
        ->and($status())->toBe('unchanged');
});

it('leaves a set stored without a level key unchanged', function (array $flags): void {
    writeOfficialSet($this->setsDir, officialSet('en-odd-one-out-animals', ['game_key' => 'odd_one_out', 'level' => 'medium', ...$flags]));
    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])->assertSuccessful();
    $set = officialSetsFor($this->owner)->sole();
    $config = (array) $set->config;
    unset($config['official_level']);
    $set->forceFill(['config' => $config])->save();

    expect($set->fresh()->config)->not->toHaveKey('official_level')
        ->and(app(OfficialSetImporter::class)->plan($this->setsDir.'/en-odd-one-out-animals.json', $this->owner)['status'])->toBe('unchanged');
})->with([
    'ranked' => [[]],
    'unranked' => [['ranked' => false]],
]);

function failWhenOfficialKeysAreStored(object $test): void
{
    $test->storingFails = true;

    ContentSet::updating(function (ContentSet $set) use ($test): void {
        if ($test->storingFails && $set->isDirty('config') && data_get($set->config, 'official_hash') !== data_get($set->getOriginal('config'), 'official_hash')) {
            throw new RuntimeException('The process stopped before the official keys were stored.');
        }
    });
}

it('leaves no set and no cover file when storing the official keys fails, so the next run creates one set', function (): void {
    $cover = writeOfficialCover($this->setsDir);
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1', ['cover' => $cover]));
    $import = fn () => $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true]);
    failWhenOfficialKeysAreStored($this);

    expect(fn () => $import()->run())->toThrow(RuntimeException::class, 'The process stopped before the official keys were stored.')
        ->and(officialSetsFor($this->owner))->toHaveCount(0)
        ->and(MediaAsset::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);

    $this->storingFails = false;
    $import()->assertSuccessful();

    expect(officialSetsFor($this->owner)->sole()->config)->toHaveKey('official_source', 'en-vocab-animals-a1')
        ->and(Storage::disk('local')->allFiles())->toHaveCount(1);
});

it('keeps the stored set as it was when storing the official keys of an update fails', function (): void {
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));
    $import = fn () => $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true]);
    $import()->assertSuccessful();
    $before = officialSetsFor($this->owner)->sole();

    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1', ['title' => 'English Vocabulary: Farm Animals — Easy (A1)']));
    failWhenOfficialKeysAreStored($this);

    expect(fn () => $import()->run())->toThrow(RuntimeException::class, 'The process stopped before the official keys were stored.');

    $after = officialSetsFor($this->owner)->sole();

    expect($after->title)->toBe('English Vocabulary: Animals — Easy (A1)')
        ->and($after->config)->toBe($before->config);
});

it('raises the public version of the game only after the official keys are committed', function (string $title): void {
    $version = fn (): int => (int) Cache::store((string) config('games.hub_cache.store'))->get('games:hub:tug_of_war:public:version', 0);
    $level = DB::transactionLevel();
    $duringSave = [];

    if ($title !== '') {
        writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1', ['title' => $title]));
        $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])->assertSuccessful();
    }

    ContentSet::updated(function (ContentSet $set) use (&$duringSave, $version): void {
        if ($set->wasChanged('config') && data_get($set->config, 'official_source') !== null) {
            $duringSave = [$version(), DB::transactionLevel()];
        }
    });

    $before = $version();
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));
    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])->assertSuccessful();

    expect($duringSave)->toBe([$before, $level + 1])
        ->and($version())->toBeGreaterThan($before);
})->with([
    'created set' => [''],
    'updated set' => ['English Vocabulary: Farm Animals — Easy (A1)'],
]);

it('refuses to re-create a set its owner deleted', function (): void {
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));
    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])->assertSuccessful();
    officialSetsFor($this->owner)->sole()->delete();

    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])
        ->expectsOutputToContain('was deleted')
        ->assertFailed();

    expect(officialSetsFor($this->owner))->toHaveCount(1);
});

it('keeps question ids by position when a changed set is re-imported', function (): void {
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));
    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])->assertSuccessful();
    $set = officialSetsFor($this->owner)->sole();
    $before = $set->items()->orderBy('sort_order')->pluck('id')->all();

    $changed = officialSet('en-vocab-animals-a1');
    $changed['questions'][0]['prompt'] = 'Which animal says moo?';
    writeOfficialSet($this->setsDir, $changed);
    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])->assertSuccessful();

    expect($set->items()->orderBy('sort_order')->pluck('id')->all())->toBe($before)
        ->and($set->items()->orderBy('sort_order')->value('prompt'))->toBe('Which animal says moo?');
});

it('never touches a set of another owner that carries the same source', function (): void {
    $other = User::factory()->create();
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));
    config(['edugames.official_sets.owner_id' => $other->id]);
    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])->assertSuccessful();
    config(['edugames.official_sets.owner_id' => $this->owner->id]);
    $foreign = officialSetsFor($other)->sole();

    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1', ['title' => 'English Vocabulary: Pets — Easy (A1)']));
    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])->assertSuccessful();

    expect($foreign->fresh()->title)->toBe('English Vocabulary: Animals — Easy (A1)')
        ->and(officialSetsFor($this->owner)->sole()->title)->toBe('English Vocabulary: Pets — Easy (A1)');
});

it('refuses a banned owner, a missing path and unreadable files', function (): void {
    $this->artisan('content:import-official-sets', ['path' => $this->setsDir.'/missing'])
        ->expectsOutputToContain('No set JSON files found')
        ->assertFailed();

    File::put($this->setsDir.'/not-json.json', '{oops');
    $this->artisan('content:import-official-sets', ['path' => $this->setsDir])
        ->expectsOutputToContain('Invalid JSON')
        ->assertFailed();
    File::delete($this->setsDir.'/not-json.json');

    $set = officialSet('array-fields');
    $set['title'] = ['not', 'text'];
    $set['questions'][0]['options'][0] = ['nested'];
    writeOfficialSet($this->setsDir, $set);
    $this->artisan('content:import-official-sets', ['path' => $this->setsDir])
        ->expectsOutputToContain('title must be a string')
        ->assertFailed();
    File::delete($this->setsDir.'/array-fields.json');

    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));
    $banned = User::factory()->create();
    $banned->forceFill(['is_ban' => true])->save();
    config(['edugames.official_sets.owner_id' => $banned->id]);
    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])
        ->expectsOutputToContain('banned')
        ->assertFailed();

    expect(ContentSet::withTrashed()->count())->toBe(0);
});

it('takes no author from the operator', function (): void {
    $other = User::factory()->create();
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));

    expect(fn () => $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--owner' => $other->id, '--apply' => true])->run())
        ->toThrow(Symfony\Component\Console\Exception\InvalidOptionException::class, '--owner');

    expect(ContentSet::withTrashed()->count())->toBe(0);
});

it('fails when the configured official account does not exist', function (): void {
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));
    config(['edugames.official_sets.owner_id' => User::query()->max('id') + 1000]);

    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])
        ->expectsOutputToContain('does not exist or is banned')
        ->assertFailed();

    expect(ContentSet::withTrashed()->count())->toBe(0);
});

it('fails when the configured official account is banned', function (): void {
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));
    $this->owner->forceFill(['is_ban' => true])->save();

    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])
        ->expectsOutputToContain('does not exist or is banned')
        ->assertFailed();

    expect(ContentSet::withTrashed()->count())->toBe(0);
});

function linkOfficialSubjects(): void
{
    $links = [
        'matematika' => range(1, 7),
        'algebra' => range(8, 11),
        'tabiiy_fanlar' => range(1, 6),
        'geografiya' => range(7, 10),
        'informatika' => range(1, 11),
        'fizika' => range(7, 11),
        'astronomiya' => [11],
        'biologiya' => range(7, 11),
        'iqtisodiy_bilim' => range(8, 9),
        'rus_tili' => range(1, 11),
        'DE_LANG' => range(1, 11),
        'ES_LANG' => range(1, 11),
        'tarbiya' => range(1, 11),
    ];

    foreach ($links as $code => $numbers) {
        $subject = EducationSubject::query()->firstOrCreate(['code' => $code], [
            'source_uuid' => 'official-subject-'.$code,
            'category' => 'curriculum',
            'name' => $code,
            'slug' => 'official-'.$code,
            'is_active' => true,
            'sort_order' => 1,
        ]);

        EducationGrade::query()->whereIn('number', $numbers)->get()->each(fn (EducationGrade $grade) => EducationSubjectLevel::query()->firstOrCreate(
            ['subject_id' => $subject->id, 'grade_id' => $grade->id],
            ['grade_number' => $grade->number],
        ));
    }
}

/**
 * @return list<string>
 */
function officialSetShape(string $file, string $language): array
{
    $set = json_decode((string) file_get_contents($file), true);
    $direction = preg_replace(['/^'.$language.'-(vocab|grammar)-.*$/', '/^(math|science|geo|it)-'.$language.'-.*$/'], ['$1', '$1'], $set['source']);
    $languageSubjects = ['en' => 'ENGLISH', 'ru' => 'rus_tili', 'de' => 'DE_LANG', 'es' => 'ES_LANG'];

    return [
        $direction,
        $set['game_key'],
        $set['level'],
        implode(',', $set['grades']),
        $set['subject_code'] === $languageSubjects[$language] ? 'language' : $set['subject_code'],
        $set['cefr'] ?? '',
    ];
}

function mathSetImportCounts(): array
{
    return [
        'math-uz-g1-within-10' => 30,
        'math-uz-g1-cross-ten' => 30,
        'math-uz-g2-times-2-5' => 30,
        'math-uz-g2-times-6-9' => 30,
        'math-uz-g3-remainder' => 30,
        'math-uz-g3-long-division' => 30,
        'math-uz-g1-mixed' => 40,
        'math-uz-g2-mixed' => 40,
        'math-uz-g3-mixed' => 40,
        'math-uz-g4-mixed' => 40,
        'math-uz-g5-mixed' => 40,
    ];
}

function groupingSetCardCounts(): array
{
    return [
        'uz-grouping-animal-worlds' => 16,
        'uz-grouping-animals-home-wild' => 12,
        'uz-grouping-body-organs' => 12,
        'uz-grouping-clothes-shoes' => 11,
        'uz-grouping-colors' => 16,
        'uz-grouping-food-drinks' => 12,
        'uz-grouping-fruit-vegetables' => 14,
        'uz-grouping-habitats' => 16,
        'uz-grouping-healthy-food' => 12,
        'uz-grouping-home-kitchen' => 12,
        'uz-grouping-hygiene' => 12,
        'uz-grouping-light-sound' => 12,
        'uz-grouping-living-made' => 12,
        'uz-grouping-materials' => 12,
        'uz-grouping-music-sport' => 12,
        'uz-grouping-national' => 12,
        'uz-grouping-plant-groups' => 12,
        'uz-grouping-profession-tools' => 12,
        'uz-grouping-school-toys' => 12,
        'uz-grouping-seasons' => 16,
        'uz-grouping-shapes' => 16,
        'uz-grouping-transport-kinds' => 12,
    ];
}

function officialSetCount(string $source): ?int
{
    if ($source === 'lesson-uz-g4-order-of-operations') {
        return 30;
    }

    return mathSetImportCounts()[$source] ?? groupingSetCardCounts()[$source] ?? null;
}

function mathSetImport(string $path, array $options = []): array
{
    $status = Artisan::call('content:import-official-sets', ['path' => $path, ...$options]);

    return [$status, Artisan::output()];
}

function officialSetDigest(string $file): string
{
    [, $output] = mathSetImport($file);

    expect(preg_match('/^Digest: ([0-9a-f]{64})$/m', $output, $match))->toBe(1, $output);

    return $match[1];
}

function mathSetNewOptions(string $file): array
{
    return ['--only-new' => true, '--digest' => officialSetDigest($file), '--apply' => true];
}

it('plans every committed official set file without errors', function (string $language, int $count): void {
    linkOfficialSubjects();

    $files = glob(base_path("database/official-sets/{$language}/*.json"));
    $importer = app(OfficialSetImporter::class);

    expect($files)->toHaveCount($count);

    foreach ($files as $file) {
        $plan = $importer->plan($file, $this->owner);

        expect($plan['errors'])->toBe([], basename($file).': '.implode(' | ', $plan['errors']))
            ->and($plan['status'])->toBe(OfficialSetImporter::STATUS_CREATE)
            ->and($plan['data']['language'])->toBe($language)
            ->and(count($plan['data']['questions']))->toBe(officialSetCount(basename($file, '.json')) ?? 20);

        $declared = json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR)['cover'] ?? null;

        if (is_string($declared)) {
            expect($plan['cover_path'])->toBe(realpath(dirname($file, 2).'/'.$declared))
                ->and($plan['cover_hash'])->toBe(hash_file('sha256', $plan['cover_path']));
        } else {
            expect($plan['cover_path'])->toBeNull()
                ->and($plan['cover_hash'])->toBeNull();
        }
    }
})->with([
    'en' => ['en', 80],
    'ru' => ['ru', 69],
    'uz' => ['uz', 95],
    'de' => ['de', 54],
    'es' => ['es', 54],
]);

it('gives every language its previews from the one shared covers directory', function (string $language, int $withCover): void {
    $covers = collect(glob(base_path("database/official-sets/{$language}/*.json")))
        ->map(fn (string $file): ?string => json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR)['cover'] ?? null)
        ->filter();

    expect($covers)->toHaveCount($withCover)
        ->and($covers->every(fn (string $cover): bool => is_file(base_path('database/official-sets/'.$cover))))->toBeTrue()
        ->and(glob(base_path("database/official-sets/{$language}/covers/*")))->toBe([]);
})->with([
    'en' => ['en', 41],
    'ru' => ['ru', 38],
    'de' => ['de', 38],
    'es' => ['es', 38],
    'uz' => ['uz', 31],
]);

it('ships exactly one valid shared cover file per declared cover, 77 in all', function (): void {
    $files = glob(base_path('database/official-sets/covers/*.webp'));
    $declared = collect(glob(base_path('database/official-sets/*/*.json')))
        ->map(fn (string $file): ?string => json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR)['cover'] ?? null);

    expect($declared)->toHaveCount(352)
        ->and($declared->filter())->toHaveCount(186)
        ->and($files)->toHaveCount(77)
        ->and($declared->filter()->unique()->sort()->values()->all())
        ->toBe(collect($files)->map(fn (string $file): string => 'covers/'.basename($file))->sort()->values()->all());

    $hashes = [];

    foreach ($files as $file) {
        $info = getimagesize($file);

        expect([$info[0], $info[1], $info['mime']])->toBe([1672, 941, 'image/webp'], basename($file))
            ->and(filesize($file))->toBeLessThanOrEqual((int) config('games.cover.max_kb', App\Support\UploadPolicy::DEFAULT_IMAGE_MAX_KB) * 1024, basename($file));

        $hashes[] = hash_file('sha256', $file);
    }

    expect($hashes)->toBe(array_unique($hashes));
});

it('ships one unique 16:9 WebP preview for every English set that names one', function (): void {
    $files = array_values(array_filter(
        glob(base_path('database/official-sets/en/*.json')),
        fn (string $file): bool => isset(json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR)['cover']),
    ));
    $hashes = [];

    expect(glob(base_path('database/official-sets/en/*.json')))->toHaveCount(80)
        ->and($files)->toHaveCount(41);

    foreach ($files as $file) {
        $set = json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
        $cover = realpath(dirname($file, 2).'/'.$set['cover']);
        $info = is_string($cover) ? getimagesize($cover) : false;

        expect($cover)->not->toBeFalse(basename($file).' has no preview')
            ->and($info)->not->toBeFalse(basename($file).' preview is not an image')
            ->and([$info[0], $info[1], $info['mime']])->toBe([1672, 941, 'image/webp']);

        $hashes[] = hash_file('sha256', $cover);
    }

    expect($hashes)->toBe(array_unique($hashes));
});

it('gives every board of a language a cover of its own', function (string $language, int $boards): void {
    $covers = collect(glob(base_path("database/official-sets/{$language}/*.json")))
        ->mapWithKeys(fn (string $file): array => [basename($file) => json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR)])
        ->where('game_key', GameContentService::GAME_JEOPARDY)
        ->map(fn (array $set): ?string => $set['cover'] ?? null);

    expect($covers)->toHaveCount($boards)
        ->and($covers->reject(fn (?string $cover): bool => is_string($cover) && $cover !== '')->keys()->all())->toBe([])
        ->and($covers->duplicates()->all())->toBe([]);
})->with([
    'en' => ['en', 10],
    'ru' => ['ru', 7],
    'de' => ['de', 7],
    'es' => ['es', 7],
    'uz' => ['uz', 9],
]);

it('mirrors the English set matrix in every other language', function (string $language): void {
    $englishOnly = [
        'en-grammar-there-is-are-a1.json',
        'en-grammar-comparatives-a2.json',
        'en-grammar-prepositions-a2.json',
        'en-vocab-everyday-board-a1.json',
        'en-vocab-word-power-board-a2.json',
        'en-grammar-mixed-board-a2.json',
    ];
    $shapes = fn (string $lang): array => collect(glob(base_path("database/official-sets/{$lang}/*.json")))
        ->reject(fn (string $file): bool => str_contains(basename($file), '-odd-one-out-') || str_starts_with(basename($file), 'lesson-'))
        ->reject(fn (string $file): bool => in_array(basename($file), $englishOnly, true))
        ->map(fn (string $file): string => implode('|', officialSetShape($file, $lang)))
        ->sort()
        ->values()
        ->all();

    expect($shapes($language))->toBe($shapes('en'));
})->with(['ru', 'de', 'es']);

it('keeps official sources, titles and prompts unique', function (): void {
    $sources = [];
    $titles = [];

    foreach (glob(base_path('database/official-sets/*/*.json')) as $file) {
        $set = json_decode((string) file_get_contents($file), true);
        $sources[] = $set['source'];
        $titles[] = $set['title'];
        $prompts = array_filter(array_map(fn (array $question): ?string => isset($question['prompt']) ? mb_strtolower(trim($question['prompt'])) : null, $set['questions']));

        if ($set['game_key'] !== 'odd_one_out') {
            expect($prompts)->toBe(array_unique($prompts), basename($file).' repeats a prompt');
        }

        if (in_array($set['game_key'], ['tug_of_war', 'odd_one_out'], true)) {
            $positions = array_count_values(array_column($set['questions'], 'correct_option'));
            ksort($positions);
            $count = officialSetCount($set['source']);

            if ($count === null) {
                expect($positions)->toBe([0 => 5, 1 => 5, 2 => 5, 3 => 5], basename($file).' correct options are unbalanced');
            } else {
                $spread = array_values($positions);
                sort($spread);

                expect(array_keys($positions))->toBe([0, 1, 2, 3], basename($file))
                    ->and($spread)->toBe($count === 30 ? [7, 7, 8, 8] : [10, 10, 10, 10], basename($file).' correct options are unbalanced');
            }
        }
    }

    expect($sources)->toBe(array_unique($sources))
        ->and($titles)->toBe(array_unique($titles));
});

it('keeps every odd one out question distinct by its four items', function (): void {
    $files = glob(base_path('database/official-sets/*/*-odd-one-out-*.json'));

    expect($files)->toHaveCount(75);

    foreach ($files as $file) {
        $set = json_decode((string) file_get_contents($file), true);
        $quadruples = array_map(function (array $question): string {
            $items = array_map(fn (string|array $option): string => mb_strtolower(trim(is_array($option) ? $option['text'] : $option)), $question['options']);
            sort($items);

            return implode("\n", $items);
        }, $set['questions']);

        expect($set['game_key'])->toBe('odd_one_out')
            ->and($quadruples)->toBe(array_unique($quadruples), basename($file).' repeats an item quadruple');
    }
});

/**
 * @return array<string, array<string, mixed>>
 */
function committedOfficialSets(string $pattern): array
{
    $sets = [];

    foreach (glob(base_path('database/official-sets/*/'.$pattern)) as $file) {
        $sets[basename(dirname($file)).'/'.basename($file)] = json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
    }

    return $sets;
}

function recomputedValue(string $expression, string $where): int
{
    expect(preg_match('/^(\d+) ([+−×÷]) (\d+)$/u', $expression, $parts))->toBe(1, $where.' is not one expression: '.$expression);

    [$left, $right] = [(int) $parts[1], (int) $parts[3]];

    if ($parts[2] === '÷') {
        expect($right)->toBeGreaterThan(0, $where)
            ->and($left % $right)->toBe(0, $where.' does not divide exactly: '.$expression);
    }

    return match ($parts[2]) {
        '+' => $left + $right,
        '−' => $left - $right,
        '×' => $left * $right,
        '÷' => intdiv($left, $right),
    };
}

it('marks every maths equation true or false as the arithmetic says', function (): void {
    $sets = committedOfficialSets('math-*-true-false-*.json');
    $checked = 0;

    expect($sets)->toHaveCount(25);

    foreach ($sets as $name => $set) {
        foreach ($set['questions'] as $question) {
            expect(preg_match('/^(.+) = (\d+)$/u', $question['prompt'], $sides))->toBe(1, $name.': '.$question['prompt']);
            expect($question['correct'])->toBe(recomputedValue($sides[1], $name) === (int) $sides[2], $name.': '.$question['prompt']);
            $checked++;
        }
    }

    expect($checked)->toBe(500);
});

it('gives three maths expressions one value and marks the fourth as the odd one', function (): void {
    $sets = committedOfficialSets('math-*-odd-one-out-*.json');
    $checked = 0;

    expect($sets)->toHaveCount(25);

    foreach ($sets as $name => $set) {
        foreach ($set['questions'] as $question) {
            $where = $name.': '.implode(' | ', $question['options']);
            $values = array_map(fn (string $option): int => recomputedValue($option, $name), $question['options']);
            $odd = $values[$question['correct_option']];
            unset($values[$question['correct_option']]);

            expect($values)->toHaveCount(3, $where)
                ->and(array_unique($values))->toHaveCount(1, $where)
                ->and($values)->not->toContain($odd);
            $checked++;
        }
    }

    expect($checked)->toBe(500);
});

it('answers every maths board question with the recomputed number and never the same one twice', function (): void {
    $sets = committedOfficialSets('math-*-arithmetic-board-*.json');
    $results = 0;
    $unknowns = 0;

    expect($sets)->toHaveCount(11);

    foreach ($sets as $name => $set) {
        $answers = array_column($set['questions'], 'answer');

        expect($answers)->toHaveCount(20, $name)
            ->and(array_unique($answers))->toHaveCount(20, $name.' repeats an answer');

        foreach ($set['questions'] as $question) {
            $where = $name.': '.$question['prompt'];

            expect($question['answer'])->toMatch('/^[1-9]\d*$/', $where);

            if (preg_match('/^(?:\? [+−×÷] \d+|\d+ [+−×÷] \?) = (\d+)$/u', $question['prompt'], $equation) === 1) {
                $filled = str_replace(['?', ' = '.$equation[1]], [$question['answer'], ''], $question['prompt']);

                expect(recomputedValue($filled, $where))->toBe((int) $equation[1], $where);
                $unknowns++;

                continue;
            }

            expect(preg_match_all('/\d+ [+−×÷] \d+/u', $question['prompt'], $expressions))->toBe(1, $where)
                ->and(preg_match_all('/\d+/', $question['prompt']))->toBe(2, $where)
                ->and((int) $question['answer'])->toBe(recomputedValue($expressions[0][0], $where), $where);
            $results++;
        }
    }

    expect([$results, $unknowns])->toBe([176, 44]);
});

it('keeps every generated maths set out of search and every maths odd one out set out of the ranking', function (): void {
    $maths = committedOfficialSets('math-*-true-false-*.json')
        + committedOfficialSets('math-*-odd-one-out-*.json')
        + committedOfficialSets('math-*-arithmetic-board-*.json');
    $oddOneOut = committedOfficialSets('math-*-odd-one-out-*.json');
    $flags = fn (array $sets, string $key): array => array_map(fn (array $set): mixed => $set[$key] ?? 'absent', $sets);

    expect($maths)->toHaveCount(61)
        ->and($flags($maths, 'indexed'))->toBe(array_fill_keys(array_keys($maths), false))
        ->and($oddOneOut)->toHaveCount(25)
        ->and($flags($oddOneOut, 'ranked'))->toBe(array_fill_keys(array_keys($oddOneOut), false));

    foreach ([
        'en-grammar-there-is-are-a1',
        'en-grammar-comparatives-a2',
        'en-grammar-prepositions-a2',
        'en-vocab-everyday-board-a1',
        'en-vocab-word-power-board-a2',
        'en-grammar-mixed-board-a2',
    ] as $source) {
        $set = committedOfficialSets($source.'.json')['en/'.$source.'.json'];

        expect(array_intersect(['ranked', 'indexed'], array_keys($set)))->toBe([], $source);
    }
});

it('keeps the home card manifest to the five games, the two topics and their sizes', function (): void {
    $manifest = json_decode((string) file_get_contents(base_path('database/official-sets/home-card-pools.json')), true, 32, JSON_THROW_ON_ERROR);
    $languages = fn (int $uz, int $en, int $ru, int $de, int $es): array => array_filter(compact('uz', 'en', 'ru', 'de', 'es'));

    expect(array_keys($manifest))->toBe(['added', 'pools', 'titles'])
        ->and(array_map(
            fn (array $topics): array => array_map(fn (array $byLanguage): array => array_map('count', $byLanguage), $topics),
            $manifest['pools'],
        ))->toEqual([
            'tug_of_war' => ['math' => $languages(5, 5, 5, 5, 5), 'other' => $languages(0, 17, 17, 17, 17)],
            'true_false' => ['math' => $languages(8, 5, 5, 5, 5), 'other' => $languages(9, 7, 4, 4, 4)],
            'odd_one_out' => ['math' => $languages(6, 5, 5, 5, 5), 'other' => $languages(9, 5, 0, 0, 0)],
            'jeopardy' => ['math' => $languages(9, 4, 4, 4, 4), 'other' => $languages(0, 6, 3, 3, 3)],
            'baraban' => ['math' => $languages(8, 5, 5, 5, 5), 'other' => $languages(9, 17, 17, 17, 17)],
        ]);
});

it('lists in the home card pools only files of the right game, language, size and subject, and a title for each set of the builder', function (): void {
    $manifest = json_decode((string) file_get_contents(base_path('database/official-sets/home-card-pools.json')), true, 32, JSON_THROW_ON_ERROR);
    $uuids = [];
    $sources = [];
    $listed = [];

    foreach ($manifest['pools'] as $pool => $topics) {
        foreach ($topics as $topic => $byLanguage) {
            foreach ($byLanguage as $language => $identifiers) {
                foreach ($identifiers as $identifier) {
                    $where = "{$pool} {$topic} {$language}: {$identifier}";
                    $listed[$pool === 'baraban' ? 'baraban' : 'question'][$language][] = $identifier;
                    $stored = $pool;

                    if ($pool === 'baraban') {
                        $holders = array_values(array_filter(
                            ['tug_of_war', 'true_false'],
                            fn (string $game): bool => in_array($identifier, $manifest['pools'][$game][$topic][$language] ?? [], true),
                        ));

                        expect($holders)->toHaveCount(1, $where);
                        $stored = $holders[0];
                    }

                    if (Str::isUuid($identifier)) {
                        expect($manifest['titles'][$identifier] ?? '')->not->toBe('', $where);
                        $uuids[$identifier] = true;

                        continue;
                    }

                    $file = base_path("database/official-sets/{$language}/{$identifier}.json");

                    expect(is_file($file))->toBeTrue("{$where} has no file");

                    $set = json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);

                    expect([$set['source'], $set['game_key'], $set['language'], count($set['questions'])])
                        ->toBe([$identifier, $stored, $language, 20], $where)
                        ->and(in_array($set['subject_code'], ['matematika', 'algebra'], true))->toBe($topic === 'math', $where);

                    $sources[$identifier] = true;
                }
            }
        }
    }

    foreach ($listed as $group => $byLanguage) {
        foreach ($byLanguage as $language => $identifiers) {
            expect(array_unique($identifiers))->toHaveCount(count($identifiers), "{$group} {$language}");
        }
    }

    expect(array_keys($manifest['titles']))->toEqualCanonicalizing(array_keys($uuids))
        ->and($manifest['added'])->toHaveCount(67)
        ->and(array_unique($manifest['added']))->toHaveCount(67)
        ->and(array_values(array_diff($manifest['added'], array_keys($sources))))->toBe([]);
});

/*
 * The generator resolves its root from its own path, so a copy of the script beside a copy
 * of the sets checks the committed bytes without ever being able to write to the repository.
 */
it('checks the committed maths sets against their generator and names the one file that drifted', function (string $drifted, string $field): void {
    $script = $this->setsDir.'/scripts/build-home-card-sets.php';
    File::ensureDirectoryExists(dirname($script));
    File::copy(base_path('scripts/build-home-card-sets.php'), $script);

    foreach (glob(base_path('database/official-sets/*/math-*.json')) as $file) {
        $copy = $this->setsDir.'/database/official-sets/'.basename(dirname($file)).'/'.basename($file);
        File::ensureDirectoryExists(dirname($copy));
        File::copy($file, $copy);
    }

    $check = function () use ($script): array {
        $output = [];
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($script).' --check 2>&1', $output, $status);

        return [$status, (string) end($output)];
    };

    expect($check())->toBe([0, 'Checked 61 home card sets.']);

    $path = $this->setsDir.'/database/official-sets/'.$drifted;
    $committed = File::get($path);
    $changed = preg_replace_callback(
        '/("'.$field.'": (?:\[\s*)?"[^"]*?)(\d+)/u',
        fn (array $match): string => $match[1].((int) $match[2] + 1),
        $committed,
        1,
        $replaced,
    );

    expect($replaced)->toBe(1)
        ->and($changed)->not->toBe($committed);

    File::put($path, $changed);

    expect($check())->toBe([1, 'Out of date: database/official-sets/'.$drifted])
        ->and(File::get($path))->toBe($changed);
})->with([
    'true or false' => ['en/math-en-true-false-01.json', 'prompt'],
    'odd one out' => ['ru/math-ru-odd-one-out-04.json', 'options'],
    'board of one language only' => ['uz/math-uz-arithmetic-board-03.json', 'answer'],
]);

it('checks the committed maths sets by grade against their generator and names the one file that drifted', function (string $drifted): void {
    $script = $this->setsDir.'/scripts/build-math-sets.php';
    File::ensureDirectoryExists(dirname($script));
    File::copy(base_path('scripts/build-math-sets.php'), $script);
    File::ensureDirectoryExists($this->setsDir.'/database/official-sets/uz');

    foreach (glob(base_path('database/official-sets/uz/math-uz-g[1-5]-*.json')) as $file) {
        File::copy($file, $this->setsDir.'/database/official-sets/uz/'.basename($file));
    }

    $check = function () use ($script): array {
        $output = [];
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($script).' --check 2>&1', $output, $status);

        return [$status, (string) end($output)];
    };

    expect($check())->toBe([0, 'Checked 11 maths sets.']);

    $path = $this->setsDir.'/database/official-sets/'.$drifted;
    $committed = File::get($path);
    $changed = preg_replace_callback(
        '/("prompt": "[^"]*?)(\d+)/u',
        fn (array $match): string => $match[1].((int) $match[2] + 1),
        $committed,
        1,
        $replaced,
    );

    expect($replaced)->toBe(1)
        ->and($changed)->not->toBe($committed);

    File::put($path, $changed);

    expect($check())->toBe([1, 'Out of date: differs database/official-sets/'.$drifted])
        ->and(File::get($path))->toBe($changed);
})->with([
    'one topic' => ['uz/math-uz-g1-within-10.json'],
    'mixed' => ['uz/math-uz-g5-mixed.json'],
]);

it('adds the Spanish language subject for grades 1-11 once', function (): void {
    foreach (range(0, 11) as $number) {
        EducationGrade::query()->firstOrCreate(['number' => $number], ['name' => "{$number}-sinf", 'sort_order' => $number]);
    }

    EducationSubject::query()->where('code', 'ES_LANG')->delete();
    $migration = require database_path('migrations/2026_10_14_120000_add_spanish_language_subject.php');

    $migration->up();
    $migration->up();

    $subject = EducationSubject::query()->where('code', 'ES_LANG')->sole();

    expect($subject->grades()->pluck('number')->sort()->values()->all())->toBe(range(1, 11));
});

it('rolls the Spanish subject back only while nothing references it', function (): void {
    $migration = require database_path('migrations/2026_10_14_120000_add_spanish_language_subject.php');
    $migration->up();
    $subject = EducationSubject::query()->where('code', 'ES_LANG')->sole();
    $topicId = DB::table('education_topics')->insertGetId(['subject_id' => $subject->id, 'name' => 'Saludos', 'slug' => 'saludos']);

    $migration->down();

    expect(EducationSubject::query()->whereKey($subject->id)->exists())->toBeTrue();

    DB::table('education_topics')->where('id', $topicId)->delete();
    $migration->down();

    expect(EducationSubject::query()->whereKey($subject->id)->exists())->toBeFalse();
});

it('keeps the content hash of a set without option pictures exactly as it was', function (string $source, string $hash): void {
    linkOfficialSubjects();

    $plan = app(OfficialSetImporter::class)->plan(base_path("database/official-sets/en/{$source}.json"), $this->owner);

    expect($plan['errors'])->toBe([])
        ->and($plan['hash'])->toBe($hash);
})->with([
    'without a cover' => ['en-odd-one-out-easy-01', '050742d10e905b6133b72f7606ce292fb07378d3e6fe5b602669f8407882cd02'],
    'with a cover' => ['en-vocab-animals-a1', 'e8ec611692771132119baf70a7792f9cd5008cd68bd1a2b822b44fae16065ac3'],
    'a board' => ['en-vocab-everyday-board-a1', '297ba0d9355dcee5931a1d24f4c07f673442202373e9feba7659fcddf584676b'],
    'a board with a cover' => ['math-en-algebra-basics-hard', 'b42da9da3282e4edca331e93af3e36f544d3291e8c5f7748e21ee73821c93b54'],
]);

it('keeps the content hash of a committed set with option pictures exactly as it was', function (): void {
    linkOfficialSubjects();

    $plan = app(OfficialSetImporter::class)->plan(base_path('database/official-sets/en/en-odd-one-out-pictures-01.json'), $this->owner);

    expect($plan['errors'])->toBe([])
        ->and($plan['hash'])->toBe('2d8a8775e2374b5de28cbc1601d7b2f3a14572bf1bfee19437dcaf6ea505cff8');
});

function writeOfficialPicture(string $dir, string $name, int $shade): string
{
    File::ensureDirectoryExists($dir.'/pictures');
    $canvas = imagecreatetruecolor(8, 8);
    imagefill($canvas, 0, 0, imagecolorallocate($canvas, $shade, 40, 90));
    imagewebp($canvas, $dir.'/pictures/'.$name.'.webp');
    imagedestroy($canvas);

    return 'pictures/'.$name.'.webp';
}

/**
 * The first two questions share the "apple" picture, so nineteen files fill twenty options.
 */
function pictureSet(string $dir, string $source = 'en-odd-one-out-pictures', array $overrides = []): array
{
    $words = [
        ['apple', 'pear', 'plum', 'car'],
        ['apple', 'cat', 'dog', 'cow'],
        ['red', 'blue', 'green', 'one'],
        ['bus', 'van', 'bike', 'fig'],
        ['pen', 'book', 'bag', 'sun'],
    ];

    return officialSet($source, [
        'game_key' => 'odd_one_out',
        'questions' => array_map(fn (array $four, int $correct): array => [
            'prompt' => 'Which one does not belong?',
            'options' => array_map(fn (string $word): array => [
                'text' => ucfirst($word),
                'image' => is_file($dir.'/pictures/'.$word.'.webp')
                    ? 'pictures/'.$word.'.webp'
                    : writeOfficialPicture($dir, $word, 10 * (int) array_search($word, array_values(array_unique(array_merge(...$words))), true)),
            ], $four),
            'correct_option' => $correct,
        ], $words, [3, 0, 3, 3, 3]),
        ...$overrides,
    ]);
}

function optionPictureIds(ContentSet $set): array
{
    return $set->items()->orderBy('sort_order')->get()
        ->map(fn ($item): array => $item->options()->orderBy('sort_order')->pluck('media_id')->all())
        ->all();
}

function importOfficialDir(object $test)
{
    return $test->artisan('content:import-official-sets', ['path' => $test->setsDir, '--apply' => true])->assertSuccessful();
}

it('refuses a wrongly shaped picture option', function (string $game, Closure $break, string $error): void {
    $set = pictureSet($this->setsDir, overrides: ['game_key' => $game]);
    $set['questions'][0]['options'] = $break($set['questions'][0]['options'], $this->setsDir);
    writeOfficialSet($this->setsDir, $set);

    $plan = app(OfficialSetImporter::class)->plan($this->setsDir.'/en-odd-one-out-pictures.json', $this->owner);
    File::delete($this->setsDir.'-outside.webp');

    expect($plan['status'])->toBe(OfficialSetImporter::STATUS_INVALID)
        ->and(implode(' | ', $plan['errors']))->toContain($error);
})->with([
    'pictures on some options only' => ['odd_one_out', fn (array $o) => [$o[0], $o[1], $o[2], 'Car'], 'must either all carry a picture or none'],
    'no image' => ['odd_one_out', fn (array $o) => [['text' => 'Kiwi'], $o[1], $o[2], $o[3]], 'must be text or an object with a text and a non-empty image path'],
    'no text' => ['odd_one_out', fn (array $o) => [['image' => $o[0]['image']], $o[1], $o[2], $o[3]], 'must be text or an object with a text and a non-empty image path'],
    'unknown key' => ['odd_one_out', fn (array $o) => [[...$o[0], 'alt' => 'x'], $o[1], $o[2], $o[3]], 'must be text or an object with a text and a non-empty image path'],
    'long text' => ['odd_one_out', fn (array $o) => [[...$o[0], 'text' => str_repeat('a', 61)], $o[1], $o[2], $o[3]], 'options.0 must be 1-60 characters'],
    'repeated text' => ['odd_one_out', fn (array $o) => [$o[0], [...$o[1], 'text' => 'apple'], $o[2], $o[3]], 'options must be distinct'],
    'the same picture twice' => ['odd_one_out', fn (array $o) => [$o[0], [...$o[1], 'image' => $o[0]['image']], $o[2], $o[3]], 'must carry four different pictures'],
    'missing file' => ['odd_one_out', fn (array $o) => [[...$o[0], 'image' => 'pictures/none.webp'], $o[1], $o[2], $o[3]], 'questions.0.options.0.image file does not exist.'],
    'outside the directory' => ['odd_one_out', function (array $o, string $dir): array {
        File::copy($dir.'/'.$o[0]['image'], $dir.'-outside.webp');

        return [[...$o[0], 'image' => '../'.basename($dir).'-outside.webp'], $o[1], $o[2], $o[3]];
    }, 'image must stay inside the official set directory.'],
    'absolute path' => ['odd_one_out', fn (array $o) => [[...$o[0], 'image' => '/etc/hostname'], $o[1], $o[2], $o[3]], 'image must be a relative path'],
    'not a picture' => ['odd_one_out', function (array $o, string $dir): array {
        File::put($dir.'/pictures/fake.webp', 'plain text');

        return [[...$o[0], 'image' => 'pictures/fake.webp'], $o[1], $o[2], $o[3]];
    }, 'questions.0.options.0.image:'],
    'another game' => ['tug_of_war', fn (array $o) => $o, 'may carry pictures only in an odd_one_out set'],
]);

it('still takes plain text options in an odd one out set', function (): void {
    writeOfficialSet($this->setsDir, officialSet('en-odd-one-out-words', ['game_key' => 'odd_one_out']));

    importOfficialDir($this);

    expect(optionPictureIds(officialSetsFor($this->owner)->sole())[0])->toBe([null, null, null, null])
        ->and(data_get(officialSetsFor($this->owner)->sole()->config, OfficialSetImporter::PICTURES_KEY))->toBeNull();
});

it('checks every picture in a dry run and writes nothing', function (): void {
    Storage::fake('local');
    writeOfficialSet($this->setsDir, pictureSet($this->setsDir));

    $this->artisan('content:import-official-sets', ['path' => $this->setsDir])
        ->expectsOutputToContain('Dry run')
        ->assertSuccessful();

    expect(officialSetsFor($this->owner))->toHaveCount(0)
        ->and(MediaAsset::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('uploads each picture once, shares it, and uploads nothing on a re-import or a text change', function (): void {
    Storage::fake('local');
    writeOfficialSet($this->setsDir, pictureSet($this->setsDir));
    $waits = [];
    app()->instance(OfficialSetImporter::class, app(OfficialSetImporter::class)->usePacer(
        new App\Support\CdnUploadPacer(1, function (float $seconds) use (&$waits): void {
            $waits[] = $seconds;
        }),
    ));
    $plan = fn (): array => app(OfficialSetImporter::class)->plan($this->setsDir.'/en-odd-one-out-pictures.json', $this->owner);

    importOfficialDir($this);

    $set = officialSetsFor($this->owner)->sole();
    $ids = optionPictureIds($set);

    expect($ids[0][0])->toBe($ids[1][0])
        ->and(collect($ids)->flatten()->unique())->toHaveCount(19)
        ->and(MediaAsset::query()->count())->toBe(19)
        ->and(MediaAsset::query()->pluck('kind')->unique()->all())->toBe([GameContentService::QUESTION_IMAGE_KIND])
        ->and($waits)->toHaveCount(18)
        ->and($plan()['status'])->toBe(OfficialSetImporter::STATUS_UNCHANGED);

    importOfficialDir($this);

    writeOfficialSet($this->setsDir, pictureSet($this->setsDir, overrides: ['title' => 'English Words: Fruit and Animals']));
    writeOfficialSet($this->setsDir, pictureSet($this->setsDir, 'en-odd-one-out-pictures-more', ['title' => 'English Words: More Fruit']));
    importOfficialDir($this);

    expect(MediaAsset::query()->count())->toBe(19)
        ->and($waits)->toHaveCount(18)
        ->and(optionPictureIds($set->fresh()))->toBe($ids)
        ->and(ContentSet::query()->where('config->'.OfficialSetImporter::SOURCE_KEY, 'en-odd-one-out-pictures-more')->count())->toBe(1);
});

it('replaces one picture whose bytes changed and drops the old one', function (): void {
    Storage::fake('local');
    writeOfficialSet($this->setsDir, pictureSet($this->setsDir));
    importOfficialDir($this);
    $set = officialSetsFor($this->owner)->sole();
    $before = optionPictureIds($set);
    $hash = data_get($set->config, OfficialSetImporter::HASH_KEY);
    $old = MediaAsset::query()->findOrFail($before[0][1]);

    writeOfficialPicture($this->setsDir, 'pear', 251);

    $plan = app(OfficialSetImporter::class)->plan($this->setsDir.'/en-odd-one-out-pictures.json', $this->owner);
    expect($plan['status'])->toBe(OfficialSetImporter::STATUS_UPDATE)
        ->and($plan['hash'])->not->toBe($hash);

    importOfficialDir($this);
    $after = optionPictureIds($set->fresh());

    expect($after[0][1])->not->toBe($before[0][1])
        ->and([$after[0][0], $after[0][2], $after[0][3], $after[1]])->toBe([$before[0][0], $before[0][2], $before[0][3], $before[1]])
        ->and(MediaAsset::withTrashed()->whereKey($old->getKey())->exists())->toBeFalse()
        ->and(Storage::disk('local')->exists($old->path))->toBeFalse()
        ->and(MediaAsset::query()->count())->toBe(19);
});

it('takes the pictures off a set whose file no longer carries them', function (): void {
    Storage::fake('local');
    $set = pictureSet($this->setsDir);
    writeOfficialSet($this->setsDir, $set);
    importOfficialDir($this);

    foreach ($set['questions'] as $index => $question) {
        $set['questions'][$index]['options'] = array_column($question['options'], 'text');
    }

    writeOfficialSet($this->setsDir, $set);
    importOfficialDir($this);
    $stored = officialSetsFor($this->owner)->sole();

    expect(collect(optionPictureIds($stored))->flatten()->filter())->toHaveCount(0)
        ->and(data_get($stored->config, OfficialSetImporter::PICTURES_KEY))->toBeNull()
        ->and(MediaAsset::query()->count())->toBe(0);
});

it('puts back a picture the builder replaced after the import', function (): void {
    Storage::fake('local');
    writeOfficialSet($this->setsDir, pictureSet($this->setsDir));
    importOfficialDir($this);
    $set = officialSetsFor($this->owner)->sole();
    $ids = optionPictureIds($set);
    $set->items()->orderBy('sort_order')->first()->options()->orderBy('sort_order')->skip(1)->first()
        ->forceFill(['media_id' => $ids[0][2]])->save();

    expect(app(OfficialSetImporter::class)->plan($this->setsDir.'/en-odd-one-out-pictures.json', $this->owner)['status'])
        ->toBe(OfficialSetImporter::STATUS_UPDATE);

    importOfficialDir($this);

    expect(optionPictureIds($set->fresh()))->toBe($ids)
        ->and(MediaAsset::query()->count())->toBe(19);
});

it('writes no set when saving fails and leaves only temporary pictures the pruner removes', function (): void {
    Storage::fake('local');
    failWhenOfficialKeysAreStored($this);
    writeOfficialSet($this->setsDir, pictureSet($this->setsDir));
    $importer = app(OfficialSetImporter::class);

    expect(fn () => $importer->apply($this->owner, $importer->plan($this->setsDir.'/en-odd-one-out-pictures.json', $this->owner)))
        ->toThrow(RuntimeException::class);

    expect(officialSetsFor($this->owner))->toHaveCount(0)
        ->and(MediaAsset::query()->where('kind', '!=', GameContentService::TEMP_QUESTION_IMAGE_KIND)->count())->toBe(0)
        ->and(MediaAsset::query()->count())->toBe(19)
        ->and(app(GameContentService::class)->pruneExpiredTemporaryMedia(now()->addMinute()))->toBe(19)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('shows the option pictures of an imported set to a guest on its play page', function (): void {
    Storage::fake('local');
    writeOfficialSet($this->setsDir, pictureSet($this->setsDir));
    importOfficialDir($this);
    $set = officialSetsFor($this->owner)->sole();
    $uuids = MediaAsset::query()->pluck('uuid')->all();

    $page = $this->get('/en/games/odd-one-out/'.$set->uuid)->assertOk();
    $options = collect($page->viewData('questions'))->flatMap(fn (array $question): array => $question['options']);

    expect($options)->toHaveCount(20)
        ->and($options->every(fn (array $option): bool => collect($uuids)->contains(fn (string $uuid): bool => str_contains((string) ($option['imageUrl'] ?? ''), $uuid))))->toBeTrue();

    $this->get($options->first()['imageUrl'])->assertOk();
});

it('imports the five committed picture sets with four pictures on each of their twenty questions', function (): void {
    Storage::fake('local');
    $files = glob(base_path('database/official-sets/en/en-odd-one-out-pictures-*.json'));
    $importer = app(OfficialSetImporter::class);

    expect($files)->toHaveCount(5);

    foreach ($files as $file) {
        $set = $importer->apply($this->owner, $importer->plan($file, $this->owner));
        $ids = optionPictureIds($set);

        expect($set->visibility)->toBe('public')
            ->and($ids)->toHaveCount(20)
            ->and(collect($ids)->every(fn (array $four): bool => count(array_unique(array_filter($four))) === 4))->toBeTrue();
    }

    expect(MediaAsset::query()->count())->toBe(180);

    foreach ($files as $file) {
        expect($importer->plan($file, $this->owner)['status'])->toBe(OfficialSetImporter::STATUS_UNCHANGED);
    }
});

it('ships every picture the sets use and no picture that none of them uses', function (): void {
    $used = collect(glob(base_path('database/official-sets/*/*.json')))
        ->flatMap(fn (string $file): array => json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR)['questions'])
        ->flatMap(fn (array $question): array => [
            ...array_column(array_filter($question['options'] ?? [], 'is_array'), 'image'),
            ...(isset($question['image']) ? [$question['image']] : []),
        ])
        ->unique()
        ->sort()
        ->values()
        ->all();
    $shipped = collect(glob(base_path('database/official-sets/pictures/*')))
        ->map(fn (string $file): string => 'pictures/'.basename($file))
        ->sort()
        ->values()
        ->all();

    expect($used)->toBe($shipped);
});

function questionPictureSet(string $dir, string $source = 'en-tug-pictures', array $overrides = []): array
{
    $shades = ['apple' => 10, 'pear' => 60, 'plum' => 110, 'car' => 160];
    $set = officialSet($source, $overrides);
    $set['questions'] = array_map(fn (array $question, string $name): array => [
        ...$question,
        'image' => is_file($dir.'/pictures/'.$name.'.webp')
            ? 'pictures/'.$name.'.webp'
            : writeOfficialPicture($dir, $name, $shades[$name]),
    ], array_slice($set['questions'], 0, 5), ['apple', 'pear', 'plum', 'apple', 'car']);

    return $set;
}

function itemPictureIds(ContentSet $set): array
{
    return $set->items()->orderBy('sort_order')->pluck('media_id')->all();
}

function questionPicturePlan(object $test): array
{
    return app(OfficialSetImporter::class)->plan($test->setsDir.'/en-tug-pictures.json', $test->owner);
}

it('refuses a wrong question picture', function (string $game, Closure $image, string $error): void {
    Storage::fake('local');
    $set = questionPictureSet($this->setsDir, overrides: ['game_key' => $game]);

    if ($game === 'true_false') {
        $set['questions'] = array_map(fn (array $question): array => ['prompt' => $question['prompt'], 'correct' => true], $set['questions']);
    } else {
        $set['questions'] = array_map(fn (array $question): array => array_diff_key($question, ['image' => true]), $set['questions']);
    }

    $set['questions'][0]['image'] = $image($this->setsDir);
    writeOfficialSet($this->setsDir, $set);

    $plan = questionPicturePlan($this);
    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])->assertFailed();
    File::delete($this->setsDir.'-outside.webp');

    expect($plan['status'])->toBe(OfficialSetImporter::STATUS_INVALID)
        ->and(implode(' | ', $plan['errors']))->toContain($error)
        ->and(officialSetsFor($this->owner))->toHaveCount(0)
        ->and(MediaAsset::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
})->with([
    'a true or false question' => ['true_false', fn (string $dir): string => 'pictures/apple.webp', 'questions.0.image is allowed only in a tug_of_war, jeopardy or grouping set.'],
    'an odd one out question' => ['odd_one_out', fn (string $dir): string => 'pictures/apple.webp', 'questions.0.image is allowed only in a tug_of_war, jeopardy or grouping set.'],
    'an empty string' => ['tug_of_war', fn (string $dir): string => '  ', 'questions.0.image must be a non-empty relative path.'],
    'not a string' => ['tug_of_war', fn (string $dir): int => 7, 'questions.0.image must be a non-empty relative path.'],
    'a missing file' => ['tug_of_war', fn (string $dir): string => 'pictures/none.webp', 'questions.0.image file does not exist.'],
    'not a picture' => ['tug_of_war', function (string $dir): string {
        File::put($dir.'/pictures/fake.webp', 'plain text');

        return 'pictures/fake.webp';
    }, 'questions.0.image:'],
    'outside the directory' => ['tug_of_war', function (string $dir): string {
        File::copy($dir.'/pictures/apple.webp', $dir.'-outside.webp');

        return '../'.basename($dir).'-outside.webp';
    }, 'questions.0.image must stay inside the official set directory.'],
]);

it('gives each question its own picture, uploads a shared one once and then reports unchanged', function (): void {
    Storage::fake('local');
    writeOfficialSet($this->setsDir, questionPictureSet($this->setsDir));

    importOfficialDir($this);

    $set = officialSetsFor($this->owner)->sole();
    $ids = itemPictureIds($set);

    expect($ids)->toHaveCount(5)
        ->and(array_filter($ids))->toHaveCount(5)
        ->and($ids[0])->toBe($ids[3])
        ->and(array_unique($ids))->toHaveCount(4)
        ->and(collect(optionPictureIds($set))->flatten()->filter())->toHaveCount(0)
        ->and(MediaAsset::query()->count())->toBe(4)
        ->and(data_get($set->config, OfficialSetImporter::PICTURES_KEY))->toHaveCount(4)
        ->and(questionPicturePlan($this)['status'])->toBe(OfficialSetImporter::STATUS_UNCHANGED);
});

it('re-uploads only a changed question picture and clears the ones a file drops', function (): void {
    Storage::fake('local');
    $file = questionPictureSet($this->setsDir);
    writeOfficialSet($this->setsDir, $file);
    importOfficialDir($this);
    $set = officialSetsFor($this->owner)->sole();
    $before = itemPictureIds($set);

    $file['title'] = 'English Vocabulary: Pictured Animals';
    $file['questions'][2]['prompt'] = 'Which animal is in the picture?';
    writeOfficialSet($this->setsDir, $file);
    importOfficialDir($this);

    expect(itemPictureIds($set->fresh()))->toBe($before)
        ->and(MediaAsset::query()->max('id'))->toBe(max($before));

    writeOfficialPicture($this->setsDir, 'pear', 251);
    importOfficialDir($this);
    $changed = itemPictureIds($set->fresh());

    expect($changed[1])->toBeGreaterThan(max($before))
        ->and(array_replace($changed, [1 => $before[1]]))->toBe($before)
        ->and(MediaAsset::query()->whereKey($before[1])->exists())->toBeFalse()
        ->and(MediaAsset::query()->count())->toBe(4);

    unset($file['questions'][0]['image'], $file['questions'][1]['image']);
    writeOfficialSet($this->setsDir, $file);
    importOfficialDir($this);

    expect(itemPictureIds($set->fresh()))->toBe([null, null, $before[2], $before[3], $before[4]])
        ->and(MediaAsset::query()->count())->toBe(3)
        ->and(questionPicturePlan($this)['status'])->toBe(OfficialSetImporter::STATUS_UNCHANGED);

    unset($file['questions'][2]['image'], $file['questions'][3]['image'], $file['questions'][4]['image']);
    writeOfficialSet($this->setsDir, $file);
    importOfficialDir($this);

    expect(itemPictureIds($set->fresh()))->toBe([null, null, null, null, null])
        ->and(data_get($set->fresh()->config, OfficialSetImporter::PICTURES_KEY))->toBeNull()
        ->and(MediaAsset::query()->count())->toBe(0);
});

it('puts back a question picture the builder replaced or removed after the import', function (Closure $replacement): void {
    Storage::fake('local');
    writeOfficialSet($this->setsDir, questionPictureSet($this->setsDir));
    importOfficialDir($this);
    $set = officialSetsFor($this->owner)->sole();
    $ids = itemPictureIds($set);
    $set->items()->orderBy('sort_order')->skip(1)->first()->forceFill(['media_id' => $replacement($ids)])->save();

    expect(questionPicturePlan($this)['status'])->toBe(OfficialSetImporter::STATUS_UPDATE);

    importOfficialDir($this);

    expect(itemPictureIds($set->fresh()))->toBe($ids)
        ->and(MediaAsset::query()->count())->toBe(4);
})->with([
    'replaced' => [fn (array $ids): int => $ids[2]],
    'removed' => [fn (array $ids) => null],
]);

it('takes away a picture the builder gave to a question the file leaves without one', function (): void {
    Storage::fake('local');
    $file = questionPictureSet($this->setsDir);
    unset($file['questions'][3]['image']);
    writeOfficialSet($this->setsDir, $file);
    importOfficialDir($this);
    $set = officialSetsFor($this->owner)->sole();
    $ids = itemPictureIds($set);

    expect($ids[3])->toBeNull()
        ->and(questionPicturePlan($this)['status'])->toBe(OfficialSetImporter::STATUS_UNCHANGED);

    $set->items()->orderBy('sort_order')->skip(3)->first()->forceFill(['media_id' => $ids[0]])->save();

    expect(questionPicturePlan($this)['status'])->toBe(OfficialSetImporter::STATUS_UPDATE);

    importOfficialDir($this);

    expect(itemPictureIds($set->fresh()))->toBe($ids);
});

it('imports the nine committed Uzbek picture sets with a picture on each of their twenty questions', function (): void {
    Storage::fake('local');
    linkOfficialSubjects();
    $files = preg_grep('/-picture-board-/', glob(base_path('database/official-sets/uz/math-uz-picture-*.json')), PREG_GREP_INVERT);
    $importer = app(OfficialSetImporter::class);

    expect($files)->toHaveCount(9);

    foreach ($files as $file) {
        $set = $importer->apply($this->owner, $importer->plan($file, $this->owner));
        $ids = itemPictureIds($set);

        expect($set->visibility)->toBe('public')
            ->and($ids)->toHaveCount(20)
            ->and(array_filter($ids))->toHaveCount(20);
    }

    expect(MediaAsset::query()->count())->toBe(177);

    foreach ($files as $file) {
        expect($importer->plan($file, $this->owner)['status'])->toBe(OfficialSetImporter::STATUS_UNCHANGED);
    }
});

function pictureBoard(string $dir, array $overrides = []): array
{
    $shades = ['apple' => 10, 'pear' => 60, 'car' => 160];
    $pictures = [0 => 'apple', 1 => 'pear', 3 => 'apple', 7 => 'car'];
    $categories = ['Fruit', 'Cars', 'Trees'];

    return officialSet('en-picture-board', [
        'game_key' => 'jeopardy',
        'board_rows' => 3,
        'point_step' => 100,
        'categories' => $categories,
        'questions' => array_map(fn (int $n): array => [
            'category' => $categories[intdiv($n, 3)],
            'points' => ($n % 3 + 1) * 100,
            'prompt' => "What is number {$n}?",
            ...(isset($pictures[$n]) ? ['image' => is_file("{$dir}/pictures/{$pictures[$n]}.webp")
                ? "pictures/{$pictures[$n]}.webp"
                : writeOfficialPicture($dir, $pictures[$n], $shades[$pictures[$n]])] : []),
            'answer' => "Answer {$n}",
        ], range(0, 8)),
        ...$overrides,
    ]);
}

function pictureBoardPlan(object $test): array
{
    return app(OfficialSetImporter::class)->plan($test->setsDir.'/en-picture-board.json', $test->owner);
}

/**
 * @return list<array{0: string, 1: string, 2: string}>
 */
function boardItemTexts(ContentSet $set): array
{
    return $set->items()->orderBy('sort_order')->get()
        ->map(fn ($item): array => [$item->answer_payload['content_type'], (string) $item->prompt, $item->answer_payload['caption']])
        ->all();
}

it('stores a pictured board question as a picture with the prompt under it and reports it unchanged', function (): void {
    Storage::fake('local');
    $file = pictureBoard($this->setsDir);
    $file['questions'][0]['prompt'] = str_repeat('a', 160);
    writeOfficialSet($this->setsDir, $file);

    importOfficialDir($this);

    $set = officialSetsFor($this->owner)->sole();
    $ids = itemPictureIds($set);
    $texts = boardItemTexts($set);

    expect(array_keys(array_filter($ids)))->toBe([0, 1, 3, 7])
        ->and($ids[0])->toBe($ids[3])
        ->and($texts[0])->toBe(['image', '', str_repeat('a', 160)])
        ->and($texts[7])->toBe(['image', '', 'What is number 7?'])
        ->and($texts[2])->toBe(['text', 'What is number 2?', ''])
        ->and(MediaAsset::query()->count())->toBe(3)
        ->and(data_get($set->config, OfficialSetImporter::PICTURES_KEY))->toHaveCount(3)
        ->and(pictureBoardPlan($this)['status'])->toBe(OfficialSetImporter::STATUS_UNCHANGED);

    importOfficialDir($this);

    expect(itemPictureIds($set->fresh()))->toBe($ids)
        ->and(MediaAsset::query()->max('id'))->toBe(max($ids));
});

it('re-uploads a changed board picture and turns a question without one back into text', function (): void {
    Storage::fake('local');
    $file = pictureBoard($this->setsDir);
    writeOfficialSet($this->setsDir, $file);
    importOfficialDir($this);
    $set = officialSetsFor($this->owner)->sole();
    $before = itemPictureIds($set);

    $file['questions'][7]['prompt'] = 'Which car is it?';
    writeOfficialSet($this->setsDir, $file);
    writeOfficialPicture($this->setsDir, 'pear', 251);

    expect(pictureBoardPlan($this)['status'])->toBe(OfficialSetImporter::STATUS_UPDATE);

    importOfficialDir($this);
    $changed = itemPictureIds($set->fresh());

    expect($changed[1])->toBeGreaterThan(max($before))
        ->and(array_replace($changed, [1 => $before[1]]))->toBe($before)
        ->and(boardItemTexts($set)[7])->toBe(['image', '', 'Which car is it?'])
        ->and(MediaAsset::query()->whereKey($before[1])->exists())->toBeFalse()
        ->and(MediaAsset::query()->count())->toBe(3);

    unset($file['questions'][1]['image']);
    writeOfficialSet($this->setsDir, $file);
    importOfficialDir($this);

    expect(itemPictureIds($set->fresh()))->toBe(array_replace($before, [1 => null]))
        ->and(boardItemTexts($set)[1])->toBe(['text', 'What is number 1?', ''])
        ->and(MediaAsset::query()->count())->toBe(2)
        ->and(pictureBoardPlan($this)['status'])->toBe(OfficialSetImporter::STATUS_UNCHANGED);

    $file['questions'] = array_map(fn (array $question): array => array_diff_key($question, ['image' => true]), $file['questions']);
    writeOfficialSet($this->setsDir, $file);
    importOfficialDir($this);

    expect(array_filter(itemPictureIds($set->fresh())))->toBe([])
        ->and(array_unique(array_column(boardItemTexts($set), 0)))->toBe(['text'])
        ->and(data_get($set->fresh()->config, OfficialSetImporter::PICTURES_KEY))->toBeNull()
        ->and(MediaAsset::query()->count())->toBe(0);
});

it('refuses a wrong picture of a board question', function (Closure $image, string $error): void {
    Storage::fake('local');
    $file = pictureBoard($this->setsDir);
    $file['questions'][2]['image'] = $image($this->setsDir);
    writeOfficialSet($this->setsDir, $file);

    $plan = pictureBoardPlan($this);
    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])->assertFailed();
    File::delete($this->setsDir.'-outside.webp');

    expect($plan['status'])->toBe(OfficialSetImporter::STATUS_INVALID)
        ->and(implode(' | ', $plan['errors']))->toContain($error)
        ->and(officialSetsFor($this->owner))->toHaveCount(0)
        ->and(MediaAsset::query()->count())->toBe(0);
})->with([
    'an empty string' => [fn (string $dir): string => '  ', 'questions.2.image must be a non-empty relative path.'],
    'a missing file' => [fn (string $dir): string => 'pictures/none.webp', 'questions.2.image file does not exist.'],
    'outside the directory' => [function (string $dir): string {
        File::copy($dir.'/pictures/apple.webp', $dir.'-outside.webp');

        return '../'.basename($dir).'-outside.webp';
    }, 'questions.2.image must stay inside the official set directory.'],
]);

it('imports the six committed Uzbek picture boards and shows their pictures and prompts to a guest', function (): void {
    Storage::fake('local');
    linkOfficialSubjects();
    $files = glob(base_path('database/official-sets/uz/math-uz-picture-board-*.json'));
    $importer = app(OfficialSetImporter::class);
    $pictures = 0;

    expect($files)->toHaveCount(6);

    foreach ($files as $file) {
        $set = $importer->apply($this->owner, $importer->plan($file, $this->owner));
        $declared = collect(json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR)['questions']);
        $pictures += $declared->whereNotNull('image')->count();

        $this->get('/uz/games/jeopardy/'.$set->uuid)->assertOk();
        $shown = collect($this->getJson('/uz/games/jeopardy/'.$set->uuid.'/board')->assertOk()->json('questions'));
        $this->get($shown->firstWhere('type', 'image')['imageUrl'])->assertOk();

        expect($declared->whereNotNull('image')->count())->toBeGreaterThanOrEqual(14, basename($file))
            ->and($set->cover_media_id)->not->toBeNull(basename($file))
            ->and($shown->map(fn (array $question): array => [$question['type'], $question['caption'] ?: $question['content'], $question['answer'], isset($question['imageUrl'])])->all())
            ->toBe($declared->map(fn (array $question): array => [isset($question['image']) ? 'image' : 'text', $question['prompt'], $question['answer'], isset($question['image'])])->all())
            ->and($importer->plan($file, $this->owner)['status'])->toBe(OfficialSetImporter::STATUS_UNCHANGED);
    }

    expect($pictures)->toBe(116)
        ->and(MediaAsset::query()->where('kind', GameContentService::QUESTION_IMAGE_KIND)->count())->toBe($pictures);
});

it('carries the prompt of a pictured board question into the other games and the pages of the set', function (): void {
    Storage::fake('local');
    writeOfficialSet($this->setsDir, pictureBoard($this->setsDir));
    importOfficialDir($this);
    $set = officialSetsFor($this->owner)->sole();
    $prompts = array_map(fn (int $n): string => "What is number {$n}?", range(0, 8));
    $projection = app(GameProjectionService::class);

    $this->actingAs($this->owner);
    $this->followingRedirects()->get('/uz/games/'.$set->uuid)->assertOk()->assertSee('What is number 0?');
    $this->get('/uz/games/'.$set->uuid.'/edit')->assertOk()->assertSee('What is number 0?');

    $tug = $projection->payloadFor($set, GameContentService::GAME_TUG_OF_WAR, 'uz');
    $baraban = $projection->payloadFor($set, GameContentService::GAME_BARABAN, 'uz')['questions'];
    $pairs = $projection->payloadFor($set, GameContentService::GAME_MATCH_PAIRS, 'uz');
    $statements = $projection->payloadFor($set, GameContentService::GAME_TRUE_FALSE, 'uz');
    $elements = $projection->payloadFor($set, GameContentService::GAME_GROUPING, 'uz')['elements'];
    $tickets = collect($projection->payloadFor($set, GameContentService::GAME_TICKETS, 'uz')['tickets'])->flatMap(fn (array $ticket): array => $ticket['questions'])->all();

    expect(array_map(fn (array $pair): string => $pair['left']['caption'] ?: $pair['left']['value'], $pairs))->toBe($prompts)
        ->and(array_map(fn (array $statement): string => Str::before($statement['caption'] ?? $statement['content'], ' — '), $statements))->toBe($prompts)
        ->and(array_column($tug, 'question'))->toBe($prompts)
        ->and(array_column($baraban, 'question'))->toBe($prompts)
        ->and(array_column($elements, 'text'))->toBe($prompts)
        ->and(array_column($tickets, 'question'))->toBe($prompts)
        ->and(array_keys(array_filter(array_column($tickets, 'imageUrl'))))->toBe([0, 1, 3, 7]);
});

it('shows the question pictures of an imported set to a guest who plays it', function (): void {
    Storage::fake('local');
    linkOfficialSubjects();
    $importer = app(OfficialSetImporter::class);
    $set = $importer->apply($this->owner, $importer->plan(base_path('database/official-sets/uz/math-uz-picture-pizza.json'), $this->owner));
    $uuids = MediaAsset::query()->pluck('uuid')->all();

    $this->get('/uz/games/tug-of-war/'.$set->uuid)->assertOk();
    $questions = collect($this->getJson('/uz/games/tug-of-war/'.$set->uuid.'/questions')->assertOk()->json());

    expect($questions)->toHaveCount(20)
        ->and($questions->every(fn (array $question): bool => collect($uuids)->contains(fn (string $uuid): bool => str_contains((string) ($question['imageUrl'] ?? ''), $uuid))))->toBeTrue();

    $this->get($questions->first()['imageUrl'])->assertOk();
});

function fakePictureCdn(): stdClass
{
    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.edugames.uz');
    config()->set('edugames.media.cdn.base_url', 'https://cdn.edugames.uz');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    config()->set('edugames.media.cdn.ca_bundle', null);
    config()->set('edugames.media.cdn.poll_ready_attempts', 0);
    config()->set('edugames.media.cdn.uploads_per_minute', 0);

    $cdn = (object) ['uploads' => 0, 'failAfter' => null, 'uploadStatus' => 'ready', 'readStatus' => 'ready', 'reads' => 0, 'levels' => []];
    $asset = fn (string $uuid, string $status): array => ['data' => [
        'uuid' => $uuid,
        'status' => $status,
        'scan_status' => $status === 'ready' ? 'clean' : 'pending',
        'size' => 100,
    ]];

    Http::fake(function (Illuminate\Http\Client\Request $request) use ($cdn, $asset) {
        $cdn->levels[] = DB::transactionLevel();

        if ($request->method() === 'POST' && str_ends_with($request->url(), '/media/upload')) {
            if ($cdn->failAfter !== null && $cdn->uploads >= $cdn->failAfter) {
                return Http::response([], 500);
            }

            $cdn->uploads++;

            return Http::response($asset((string) Str::uuid(), $cdn->uploadStatus), 201);
        }

        if ($request->method() === 'GET') {
            $cdn->reads++;

            return Http::response($asset(Str::afterLast(Str::before($request->url(), '?'), '/'), $cdn->readStatus), 200);
        }

        return Http::response(['data' => ['status' => 'deleted']], 200);
    });

    return $cdn;
}

function planAndApplyPictureSet(object $test, string $source = 'en-odd-one-out-pictures'): ContentSet
{
    $importer = app(OfficialSetImporter::class);

    return $importer->apply($test->owner, $importer->plan($test->setsDir.'/'.$source.'.json', $test->owner));
}

it('never reuses a picture that no longer belongs to the owner', function (): void {
    Storage::fake('local');
    writeOfficialSet($this->setsDir, pictureSet($this->setsDir));
    $first = planAndApplyPictureSet($this);
    MediaAsset::query()->update(['user_id' => User::factory()->create()->getKey()]);

    writeOfficialSet($this->setsDir, pictureSet($this->setsDir, 'en-odd-one-out-pictures-more', ['title' => 'English Words: More Fruit']));
    $second = planAndApplyPictureSet($this, 'en-odd-one-out-pictures-more');

    expect(array_intersect(collect(optionPictureIds($second))->flatten()->all(), collect(optionPictureIds($first))->flatten()->all()))->toBe([])
        ->and(MediaAsset::query()->where('user_id', $this->owner->getKey())->count())->toBe(19);
});

it('never reuses a picture that cannot be served and replaces it on the next import', function (Closure $break): void {
    $cdn = fakePictureCdn();
    writeOfficialSet($this->setsDir, pictureSet($this->setsDir));
    $first = planAndApplyPictureSet($this);
    $before = optionPictureIds($first);
    $break(MediaAsset::query()->findOrFail($before[0][1]));
    $plan = fn (): string => app(OfficialSetImporter::class)->plan($this->setsDir.'/en-odd-one-out-pictures.json', $this->owner)['status'];

    expect($plan())->toBe(OfficialSetImporter::STATUS_UPDATE);

    writeOfficialSet($this->setsDir, pictureSet($this->setsDir, 'en-odd-one-out-pictures-more', ['title' => 'English Words: More Fruit']));
    $second = planAndApplyPictureSet($this, 'en-odd-one-out-pictures-more');

    expect(optionPictureIds($second)[0][1])->not->toBe($before[0][1])
        ->and($cdn->uploads)->toBe(20);

    planAndApplyPictureSet($this);
    $after = optionPictureIds($first->fresh());

    expect($after[0][1])->toBe(optionPictureIds($second)[0][1])
        ->and($after[1])->toBe($before[1])
        ->and($cdn->uploads)->toBe(20)
        ->and($plan())->toBe(OfficialSetImporter::STATUS_UNCHANGED);
})->with([
    'blocked' => [fn (MediaAsset $asset) => $asset->forceFill(['metadata' => ['cdn' => [...$asset->metadata['cdn'], 'status' => 'failed', 'unavailable_reason' => 'blocked']]])->save()],
    'failed' => [fn (MediaAsset $asset) => $asset->forceFill(['metadata' => ['cdn' => [...$asset->metadata['cdn'], 'status' => 'failed']]])->save()],
    'missing' => [fn (MediaAsset $asset) => $asset->delete()],
]);

it('keeps the pictures two sets share when one of the sets is deleted', function (): void {
    Storage::fake('local');
    writeOfficialSet($this->setsDir, pictureSet($this->setsDir));
    $first = planAndApplyPictureSet($this);
    $other = pictureSet($this->setsDir, 'en-odd-one-out-pictures-more', ['title' => 'English Words: More Fruit']);
    $other['questions'][4]['options'][3] = ['text' => 'Moon', 'image' => writeOfficialPicture($this->setsDir, 'moon', 251)];
    writeOfficialSet($this->setsDir, $other);
    $second = planAndApplyPictureSet($this, 'en-odd-one-out-pictures-more');
    $onlyFirst = optionPictureIds($first)[4][3];

    app(GameContentService::class)->delete($first);
    $this->travel(31)->days();
    $this->artisan('media:prune-orphans', ['--apply' => true])->assertSuccessful();

    $kept = MediaAsset::query()->whereIn('id', collect(optionPictureIds($second))->flatten())->get();

    expect(MediaAsset::query()->whereKey($onlyFirst)->exists())->toBeFalse()
        ->and($kept)->toHaveCount(19)
        ->and($kept->every(fn (MediaAsset $asset): bool => Storage::disk('local')->exists($asset->path)))->toBeTrue();
});

it('writes nothing of a set whose uploads fail midway and finishes it on the next run', function (): void {
    $cdn = fakePictureCdn();
    $cdn->failAfter = 7;
    writeOfficialSet($this->setsDir, pictureSet($this->setsDir));

    expect(fn () => Artisan::call('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true]))
        ->toThrow(RuntimeException::class, 'en-odd-one-out-pictures: picture red.webp could not be uploaded (cdn_media_upload_failed)')
        ->and(officialSetsFor($this->owner))->toHaveCount(0)
        ->and(MediaAsset::query()->where('kind', GameContentService::QUESTION_IMAGE_KIND)->count())->toBe(0);

    $cdn->failAfter = null;
    importOfficialDir($this);

    expect(collect(optionPictureIds(officialSetsFor($this->owner)->sole()))->flatten()->filter())->toHaveCount(20)
        ->and($cdn->uploads)->toBe(26);
});

it('fails a set whose picture stays unready before anything of it is written', function (): void {
    Sleep::fake(syncWithCarbon: true);
    $cdn = fakePictureCdn();
    $cdn->uploadStatus = $cdn->readStatus = 'processing';
    writeOfficialSet($this->setsDir, pictureSet($this->setsDir));
    $outside = DB::transactionLevel();

    expect(fn () => planAndApplyPictureSet($this))
        ->toThrow(RuntimeException::class, 'en-odd-one-out-pictures: picture apple.webp is not ready on the CDN')
        ->and(officialSetsFor($this->owner))->toHaveCount(0)
        ->and(array_values(array_unique($cdn->levels)))->toBe([$outside]);
    Sleep::assertSleptTimes(12);
});

it('waits for a picture that the CDN is still processing', function (): void {
    Sleep::fake(syncWithCarbon: true);
    $cdn = fakePictureCdn();
    $cdn->uploadStatus = $cdn->readStatus = 'processing';
    writeOfficialSet($this->setsDir, pictureSet($this->setsDir));
    Sleep::whenFakingSleep(function () use ($cdn): void {
        $cdn->readStatus = 'ready';
    });

    planAndApplyPictureSet($this);

    expect(officialSetsFor($this->owner))->toHaveCount(1);
    Sleep::assertSleptTimes(1);
});

it('reads an unready picture again before the save and never inside it', function (): void {
    $cdn = fakePictureCdn();
    $cdn->uploadStatus = 'processing';
    writeOfficialSet($this->setsDir, pictureSet($this->setsDir));
    $outside = DB::transactionLevel();

    planAndApplyPictureSet($this);

    expect(officialSetsFor($this->owner))->toHaveCount(1)
        ->and($cdn->reads)->toBe(19)
        ->and(array_values(array_unique($cdn->levels)))->toBe([$outside]);
});

it('refuses a second import while one is running and reports the uploads of its own', function (): void {
    Storage::fake('local');
    writeOfficialSet($this->setsDir, pictureSet($this->setsDir));
    $running = Cache::lock(ImportOfficialSetsCommand::LOCK_KEY, 60);
    expect($running->get())->toBeTrue();

    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])
        ->expectsOutputToContain('Another official set import is running')
        ->assertFailed();
    $this->artisan('content:import-official-sets', ['path' => $this->setsDir])->assertSuccessful();

    expect(officialSetsFor($this->owner))->toHaveCount(0);

    $running->release();

    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])
        ->expectsOutputToContain('en-odd-one-out-pictures: 19 picture(s) to upload')
        ->expectsOutputToContain('en-odd-one-out-pictures: uploaded 10/19')
        ->expectsOutputToContain('en-odd-one-out-pictures: uploaded 19/19')
        ->assertSuccessful();

    expect(Cache::lock(ImportOfficialSetsCommand::LOCK_KEY, 60)->get())->toBeTrue();
});

it('does not create a source a second time from a plan that went stale', function (bool $trashed): void {
    Storage::fake('local');
    writeOfficialSet($this->setsDir, pictureSet($this->setsDir));
    $importer = app(OfficialSetImporter::class);
    $plan = $importer->plan($this->setsDir.'/en-odd-one-out-pictures.json', $this->owner);
    $set = $importer->apply($this->owner, $plan);

    if ($trashed) {
        $set->delete();
    }

    expect(fn () => $importer->apply($this->owner, $plan))
        ->toThrow(RuntimeException::class, 'appeared after the plan was made')
        ->and(officialSetsFor($this->owner))->toHaveCount(1);
})->with(['live' => false, 'trashed' => true]);

it('creates one new set with the only-new option', function (): void {
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));
    $file = $this->setsDir.'/en-vocab-animals-a1.json';

    [$status, $output] = mathSetImport($file, mathSetNewOptions($file));

    expect($status)->toBe(0, $output)
        ->and(officialSetsFor($this->owner))->toHaveCount(1);
});

it('refuses a second only-new run and changes nothing', function (): void {
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));
    $file = $this->setsDir.'/en-vocab-animals-a1.json';
    $options = mathSetNewOptions($file);
    mathSetImport($file, $options);
    $before = officialSetsFor($this->owner)->sole()->getAttributes();
    $this->travel(5)->minutes();

    [$status, $output] = mathSetImport($file, $options);

    expect($status)->toBe(1)
        ->and($output)->toContain('already has a set with the source en-vocab-animals-a1')
        ->and(officialSetsFor($this->owner)->sole()->getAttributes())->toBe($before);
});

it('refuses to update an existing set with the only-new option', function (): void {
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));
    $file = $this->setsDir.'/en-vocab-animals-a1.json';
    mathSetImport($file, ['--apply' => true]);
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1', ['title' => 'English Vocabulary: Farm Animals — Easy (A1)']));

    [$status, $output] = mathSetImport($file, mathSetNewOptions($file));

    expect($status)->toBe(1)
        ->and($output)->toContain('nothing was written')
        ->and(officialSetsFor($this->owner)->sole()->title)->toBe('English Vocabulary: Animals — Easy (A1)');
});

it('refuses a source whose set was deleted with the only-new option', function (): void {
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));
    $file = $this->setsDir.'/en-vocab-animals-a1.json';
    $options = mathSetNewOptions($file);
    mathSetImport($file, ['--apply' => true]);
    officialSetsFor($this->owner)->sole()->delete();

    foreach ([$options, ['--only-new' => true]] as $attempt) {
        [$status, $output] = mathSetImport($file, $attempt);

        expect($status)->toBe(1)
            ->and($output)->toContain('holds a deleted set with the source en-vocab-animals-a1')
            ->and($output)->not->toContain('Digest:');
    }

    expect(officialSetsFor($this->owner)->sole()->trashed())->toBeTrue();
});

it('prints the errors of an invalid file with the only-new option and writes nothing', function (array $options): void {
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1', ['description' => 'Short.']));

    [$status, $output] = mathSetImport($this->setsDir.'/en-vocab-animals-a1.json', ['--only-new' => true, ...$options]);

    expect($status)->toBe(1)
        ->and($output)->toContain('en-vocab-animals-a1:')
        ->and($output)->toContain('  - description must be at least 20 characters.')
        ->and($output)->toContain('1 invalid file(s); nothing was written.')
        ->and($output)->not->toContain('Digest:')
        ->and(officialSetsFor($this->owner))->toHaveCount(0);
})->with([
    'dry run' => [[]],
    'apply without a digest' => [['--apply' => true]],
    'apply with a digest' => [['--apply' => true, '--digest' => str_repeat('0', 64)]],
]);

it('prints the digest of the plan in a dry run of one file and writes nothing', function (array $options): void {
    Storage::fake('local');
    writeOfficialSet($this->setsDir, pictureSet($this->setsDir));
    $file = $this->setsDir.'/en-odd-one-out-pictures.json';
    $plan = app(OfficialSetImporter::class)->plan($file, $this->owner);
    $digest = hash('sha256', json_encode([hash_file('sha256', $file), $plan['cover_hash'], $plan['picture_slots']]));

    [$status, $output] = mathSetImport($file, $options);

    expect($status)->toBe(0, $output)
        ->and($output)->toContain('Digest: '.$digest)
        ->and($output)->toContain('Dry run')
        ->and(officialSetsFor($this->owner))->toHaveCount(0)
        ->and(MediaAsset::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
})->with([
    'plain' => [[]],
    'only new' => [['--only-new' => true]],
]);

it('prints no digest for a directory', function (): void {
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));

    [$status, $output] = mathSetImport($this->setsDir);

    expect($status)->toBe(0, $output)
        ->and($output)->not->toContain('Digest:');
});

it('accepts the same digest where the subject and grade rows have other ids', function (): void {
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));
    $file = $this->setsDir.'/en-vocab-animals-a1.json';
    $options = mathSetNewOptions($file);
    $plan = fn (): array => app(OfficialSetImporter::class)->plan($file, $this->owner);
    $before = $plan();

    EducationSubjectLevel::query()->delete();
    DB::table('education_subjects')->where('code', 'ENGLISH')->update(['id' => 900]);
    DB::table('education_grades')->update(['id' => DB::raw('id + 100')]);
    EducationGrade::query()->where('number', '>=', 1)->get()->each(fn (EducationGrade $grade) => EducationSubjectLevel::query()->create([
        'subject_id' => 900,
        'grade_id' => $grade->id,
        'grade_number' => $grade->number,
    ]));
    $after = $plan();

    expect($after['errors'])->toBe([])
        ->and($after['data']['subject_id'])->not->toBe($before['data']['subject_id'])
        ->and($after['data']['grade_ids'])->not->toBe($before['data']['grade_ids'])
        ->and(officialSetDigest($file))->toBe($options['--digest']);

    [$status, $output] = mathSetImport($file, $options);

    expect($status)->toBe(0, $output)
        ->and(officialSetsFor($this->owner))->toHaveCount(1);
});

it('refuses a file that changed while it was read', function (array $options): void {
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));
    $file = $this->setsDir.'/en-vocab-animals-a1.json';
    app()->instance(OfficialSetImporter::class, new class(app(GameContentService::class)) extends OfficialSetImporter
    {
        public function plan(string $file, User $owner): array
        {
            $plan = parent::plan($file, $owner);
            File::append($file, "\n");

            return $plan;
        }
    });

    [$status, $output] = mathSetImport($file, $options);

    expect($status)->toBe(1, $output)
        ->and($output)->toContain('The file changed while it was read, so nothing was written.')
        ->and($output)->not->toContain('Digest:')
        ->and(officialSetsFor($this->owner))->toHaveCount(0);
})->with([
    'dry run' => [[]],
    'only new with apply' => [['--only-new' => true, '--apply' => true, '--digest' => str_repeat('0', 64)]],
]);

it('refuses the approved digest once a picture changed under an unchanged file', function (): void {
    Storage::fake('local');
    writeOfficialSet($this->setsDir, pictureSet($this->setsDir));
    $file = $this->setsDir.'/en-odd-one-out-pictures.json';
    $options = mathSetNewOptions($file);
    $json = File::get($file);
    writeOfficialPicture($this->setsDir, 'apple', 250);

    [$status, $output] = mathSetImport($file, $options);

    expect(File::get($file))->toBe($json)
        ->and($status)->toBe(1, $output)
        ->and($output)->toContain('does not match the expected digest')
        ->and(officialSetsFor($this->owner))->toHaveCount(0)
        ->and(MediaAsset::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('refuses the approved digest once only the bytes of the cover changed', function (): void {
    Storage::fake('local');
    $cover = writeOfficialCover($this->setsDir);
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1', ['cover' => $cover]));
    $file = $this->setsDir.'/en-vocab-animals-a1.json';
    $options = mathSetNewOptions($file);
    $json = File::get($file);
    File::copy(base_path('database/official-sets/covers/math-board-operations-1.webp'), $this->setsDir.'/'.$cover);

    [$status, $output] = mathSetImport($file, $options);

    expect(File::get($file))->toBe($json)
        ->and($status)->toBe(1, $output)
        ->and($output)->toContain('does not match the expected digest')
        ->and(officialSetsFor($this->owner))->toHaveCount(0)
        ->and(MediaAsset::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('refuses a wrong digest in a dry run with the only-new option', function (): void {
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));

    [$status, $output] = mathSetImport($this->setsDir.'/en-vocab-animals-a1.json', ['--only-new' => true, '--digest' => str_repeat('0', 64)]);

    expect($status)->toBe(1, $output)
        ->and($output)->toContain('does not match the expected digest')
        ->and($output)->not->toContain('Digest:')
        ->and(officialSetsFor($this->owner))->toHaveCount(0);
});

it('refuses the approved digest once a published flag changed', function (array $change): void {
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));
    $file = $this->setsDir.'/en-vocab-animals-a1.json';
    $options = mathSetNewOptions($file);
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1', $change));

    [$status, $output] = mathSetImport($file, $options);

    expect($status)->toBe(1, $output)
        ->and($output)->toContain('does not match the expected digest')
        ->and(officialSetsFor($this->owner))->toHaveCount(0);
})->with([
    'level' => [['level' => 'medium']],
    'indexed' => [['indexed' => false]],
]);

it('refuses a digest that is wrong, missing or malformed with the only-new option', function (?string $digest, string $message): void {
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));
    $options = ['--only-new' => true, '--apply' => true, ...($digest === null ? [] : ['--digest' => $digest])];

    [$status, $output] = mathSetImport($this->setsDir.'/en-vocab-animals-a1.json', $options);

    expect($status)->toBe(1)
        ->and($output)->toContain($message)
        ->and(officialSetsFor($this->owner))->toHaveCount(0);
})->with([
    'wrong' => [str_repeat('0', 64), 'does not match the expected digest'],
    'missing' => [null, 'must hold 64 hex characters'],
    'malformed' => ['abc', 'must hold 64 hex characters'],
]);

it('refuses a directory with the only-new option', function (): void {
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));

    [$status, $output] = mathSetImport($this->setsDir, mathSetNewOptions($this->setsDir.'/en-vocab-animals-a1.json'));

    expect($status)->toBe(1)
        ->and($output)->toContain('must be one set file')
        ->and(officialSetsFor($this->owner))->toHaveCount(0);
});

it('refuses a digest given without the only-new option', function (): void {
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));
    $file = $this->setsDir.'/en-vocab-animals-a1.json';

    [$status, $output] = mathSetImport($file, ['--digest' => officialSetDigest($file), '--apply' => true]);

    expect($status)->toBe(1)
        ->and($output)->toContain('only together with --only-new')
        ->and(officialSetsFor($this->owner))->toHaveCount(0);
});

it('still updates an existing set without the only-new option', function (): void {
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1'));
    $file = $this->setsDir.'/en-vocab-animals-a1.json';
    mathSetImport($file, mathSetNewOptions($file));
    writeOfficialSet($this->setsDir, officialSet('en-vocab-animals-a1', ['title' => 'English Vocabulary: Farm Animals — Easy (A1)']));

    [$status, $output] = mathSetImport($file, ['--apply' => true]);

    expect($status)->toBe(0, $output)
        ->and(officialSetsFor($this->owner)->sole()->title)->toBe('English Vocabulary: Farm Animals — Easy (A1)');
});

function groupingSet(string $dir, string $source = 'uz-grouping-pictures', array $overrides = []): array
{
    $cards = [
        'home' => ['cat', 'dog', 'cow'],
        'wild' => ['lion', 'bear', 'fox'],
    ];
    $shade = 10;
    $questions = [];

    foreach ($cards as $group => $names) {
        foreach ($names as $name) {
            $questions[] = [
                'group' => $group,
                'image' => is_file($dir.'/pictures/'.$name.'.webp')
                    ? 'pictures/'.$name.'.webp'
                    : writeOfficialPicture($dir, $name, $shade += 20),
                'alt' => $name,
            ];
        }
    }

    return array_replace([
        'source' => $source,
        'game_key' => 'grouping',
        'title' => 'Uy hayvonlari va yovvoyi hayvonlar',
        'description' => 'Oltita rasmni ikki guruhga ajrating: uy hayvonlari va yovvoyi hayvonlar.',
        'language' => 'uz',
        'subject_code' => 'ENGLISH',
        'grades' => [1, 2],
        'level' => 'easy',
        'cefr' => 'A1',
        'groups' => [
            ['key' => 'home', 'name' => 'Uy hayvonlari', 'color' => 'emerald'],
            ['key' => 'wild', 'name' => 'Yovvoyi hayvonlar', 'color' => 'amber'],
        ],
        'questions' => $questions,
    ], $overrides);
}

function groupingCards(ContentSet $set): array
{
    return $set->items()
        ->where('type', GameContentService::ITEM_GROUPING_ELEMENT)
        ->orderBy('sort_order')
        ->get()
        ->map(fn ($item): array => [
            'group_key' => data_get($item->answer_payload, 'group_key'),
            'content_type' => data_get($item->answer_payload, 'content_type'),
            'caption' => data_get($item->answer_payload, 'caption'),
            'prompt' => $item->prompt,
            'media_id' => $item->media_id,
        ])
        ->all();
}

it('imports a grouping set whose cards are pictures', function (): void {
    Storage::fake('local');
    writeOfficialSet($this->setsDir, groupingSet($this->setsDir));

    importOfficialDir($this);

    $set = officialSetsFor($this->owner)->sole();
    $groups = $set->items()->where('type', GameContentService::ITEM_GROUPING_GROUP)->orderBy('sort_order')->get();
    $cards = groupingCards($set);

    expect($set->items_count)->toBe(6)
        ->and($groups->pluck('prompt')->all())->toBe(['Uy hayvonlari', 'Yovvoyi hayvonlar'])
        ->and(array_column($cards, 'group_key'))->toBe(['home', 'home', 'home', 'wild', 'wild', 'wild'])
        ->and(array_unique(array_column($cards, 'content_type')))->toBe(['image'])
        ->and(array_unique(array_column($cards, 'caption')))->toBe([''])
        ->and(array_unique(array_column($cards, 'prompt')))->toBe([''])
        ->and(array_filter(array_column($cards, 'media_id')))->toHaveCount(6)
        ->and(MediaAsset::query()->count())->toBe(6)
        ->and(app(OfficialSetImporter::class)->plan($this->setsDir.'/uz-grouping-pictures.json', $this->owner)['status'])
        ->toBe(OfficialSetImporter::STATUS_UNCHANGED);
});

it('keeps the items of a grouping set when it is imported again', function (): void {
    Storage::fake('local');
    writeOfficialSet($this->setsDir, groupingSet($this->setsDir));
    importOfficialDir($this);

    $set = officialSetsFor($this->owner)->sole();
    $before = $set->items()->orderBy('sort_order')->pluck('id')->all();
    $pictures = array_column(groupingCards($set), 'media_id');

    writeOfficialSet($this->setsDir, groupingSet($this->setsDir, overrides: ['title' => 'Uy va yovvoyi hayvonlar']));
    importOfficialDir($this);

    expect($set->fresh()->items()->orderBy('sort_order')->pluck('id')->all())->toBe($before)
        ->and(array_column(groupingCards($set->fresh()), 'media_id'))->toBe($pictures)
        ->and(MediaAsset::query()->count())->toBe(6);
});

it('replaces one card picture of a grouping set and drops the old one', function (): void {
    Storage::fake('local');
    writeOfficialSet($this->setsDir, groupingSet($this->setsDir));
    importOfficialDir($this);
    $set = officialSetsFor($this->owner)->sole();
    $before = array_column(groupingCards($set), 'media_id');
    $old = MediaAsset::query()->findOrFail($before[1]);

    writeOfficialPicture($this->setsDir, 'dog', 251);

    $plan = app(OfficialSetImporter::class)->plan($this->setsDir.'/uz-grouping-pictures.json', $this->owner);
    expect($plan['status'])->toBe(OfficialSetImporter::STATUS_UPDATE);

    importOfficialDir($this);
    $after = array_column(groupingCards($set->fresh()), 'media_id');

    expect($after[1])->not->toBe($before[1])
        ->and([$after[0], $after[2], $after[3], $after[4], $after[5]])
        ->toBe([$before[0], $before[2], $before[3], $before[4], $before[5]])
        ->and(MediaAsset::withTrashed()->whereKey($old->getKey())->exists())->toBeFalse();
});

it('takes a grouping set whose cards are text', function (): void {
    $set = groupingSet($this->setsDir);
    $set['questions'] = array_map(
        fn (array $card, int $index): array => ['group' => $card['group'], 'text' => 'Karta '.($index + 1)],
        $set['questions'],
        array_keys($set['questions']),
    );
    writeOfficialSet($this->setsDir, $set);

    importOfficialDir($this);

    $cards = groupingCards(officialSetsFor($this->owner)->sole());

    expect(array_unique(array_column($cards, 'content_type')))->toBe(['text'])
        ->and(array_column($cards, 'prompt'))->toBe(['Karta 1', 'Karta 2', 'Karta 3', 'Karta 4', 'Karta 5', 'Karta 6'])
        ->and(array_filter(array_column($cards, 'media_id')))->toBe([]);
});

it('refuses a wrongly shaped grouping set', function (Closure $break, string $error): void {
    writeOfficialSet($this->setsDir, $break(groupingSet($this->setsDir)));

    $plan = app(OfficialSetImporter::class)->plan($this->setsDir.'/uz-grouping-pictures.json', $this->owner);

    expect($plan['status'])->toBe(OfficialSetImporter::STATUS_INVALID)
        ->and(implode("\n", $plan['errors']))->toContain($error);
})->with([
    'no groups' => [function (array $set): array {
        unset($set['groups']);

        return $set;
    }, 'groups must be a list of 2 to 8 groups.'],
    'one group' => [fn (array $set): array => [...$set, 'groups' => [$set['groups'][0]]], 'groups must be a list of 2 to 8 groups.'],
    'a repeated group key' => [fn (array $set): array => [...$set, 'groups' => [$set['groups'][0], [...$set['groups'][1], 'key' => 'home']]], 'groups.1.key duplicates an earlier group.'],
    'a group key that is not kebab-case' => [fn (array $set): array => [...$set, 'groups' => [[...$set['groups'][0], 'key' => 'Home Pets'], $set['groups'][1]]], 'groups.0.key must be kebab-case.'],
    'a group name of its own colour' => [fn (array $set): array => [...$set, 'groups' => [[...$set['groups'][0], 'color' => 'turquoise'], $set['groups'][1]]], 'groups.0.color'],
    'a card of no group' => [function (array $set): array {
        $set['questions'][0]['group'] = 'sky';

        return $set;
    }, 'questions.0.group is not one of the group keys.'],
    'a card with both a picture and a text' => [function (array $set): array {
        $set['questions'][0]['text'] = 'Mushuk';

        return $set;
    }, 'questions.0 must carry either an image or a text.'],
    'a card with neither' => [function (array $set): array {
        unset($set['questions'][0]['image']);
        $set['questions'] = array_values($set['questions']);

        return $set;
    }, 'questions.0 must carry either an image or a text.'],
    'the same picture twice' => [function (array $set): array {
        $set['questions'][1]['image'] = $set['questions'][0]['image'];

        return $set;
    }, 'questions.1 duplicates questions.0.'],
    'a group of two cards' => [function (array $set): array {
        $set['questions'][0]['group'] = 'wild';

        return $set;
    }, 'Group home needs at least 3 cards.'],
    'a missing picture' => [function (array $set): array {
        $set['questions'][0]['image'] = 'pictures/none.webp';

        return $set;
    }, 'questions.0.image file does not exist.'],
    'a group that is not a map' => [fn (array $set): array => [...$set, 'groups' => ['home', $set['groups'][1]]], 'groups.0 must hold a key and a name.'],
    'a group name of 61 characters' => [fn (array $set): array => [...$set, 'groups' => [[...$set['groups'][0], 'name' => str_repeat('a', 61)], $set['groups'][1]]], 'groups.0.name must be 1-60 characters.'],
    'an empty picture path' => [function (array $set): array {
        $set['questions'][0]['image'] = '  ';

        return $set;
    }, 'questions.0.image must be a non-empty relative path.'],
    'a text card of 61 characters' => [function (array $set): array {
        unset($set['questions'][0]['image']);
        $set['questions'][0]['text'] = str_repeat('a', 61);

        return $set;
    }, 'questions.0.text must be 1-60 characters.'],
    'the same text twice' => [function (array $set): array {
        foreach ([0, 1] as $index) {
            unset($set['questions'][$index]['image']);
            $set['questions'][$index]['text'] = $index === 0 ? 'Mushuk' : 'mushuk';
        }

        return $set;
    }, 'questions.1 duplicates questions.0.'],
]);

it('imports every committed Uzbek grouping set and lets a guest play it', function (): void {
    Storage::fake('local');
    linkOfficialSubjects();
    $files = glob(base_path('database/official-sets/uz/uz-grouping-*.json'));
    $importer = app(OfficialSetImporter::class);

    expect($files)->toHaveCount(22);

    foreach ($files as $file) {
        $document = json_decode((string) file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
        $set = $importer->apply($this->owner, $importer->plan($file, $this->owner));
        $cards = groupingCards($set);
        $name = basename($file);

        $board = $this->get('/uz/games/grouping/'.$set->uuid)->assertOk()->viewData('grouping');

        expect($set->visibility)->toBe('public', $name)
            ->and($set->language)->toBe('uz', $name)
            ->and(count($document['groups']))->toBeGreaterThanOrEqual(2, $name)
            ->and(count($document['groups']))->toBeLessThanOrEqual(4, $name)
            ->and($cards)->toHaveCount(count($document['questions']), $name)
            ->and(array_column($cards, 'group_key'))->toBe(array_column($document['questions'], 'group'), $name)
            ->and(array_unique(array_column($cards, 'content_type')))->toBe(['image'], $name)
            ->and(array_unique(array_column($cards, 'caption')))->toBe([''], $name)
            ->and(count(array_unique(array_column($cards, 'media_id'))))->toBe(count($cards), $name)
            ->and(collect($board['groups'])->pluck('name')->all())->toBe(array_column($document['groups'], 'name'), $name)
            ->and(collect($board['elements'])->every(fn (array $element): bool => ($element['type'] ?? '') === 'image' && ($element['image_url'] ?? '') !== ''))
            ->toBeTrue($name)
            ->and($importer->plan($file, $this->owner)['status'])->toBe(OfficialSetImporter::STATUS_UNCHANGED, $name);

        $this->get(collect($board['elements'])->first()['image_url'])->assertOk();
    }
});

it('leaves the background a grouping set was given alone when the set is imported again', function (): void {
    Storage::fake('local');
    writeOfficialSet($this->setsDir, groupingSet($this->setsDir));
    importOfficialDir($this);

    $set = officialSetsFor($this->owner)->sole();
    $set->forceFill(['config' => [...(array) $set->config, 'ground' => 'forest']])->save();

    writeOfficialSet($this->setsDir, groupingSet($this->setsDir, overrides: ['title' => 'Uy va yovvoyi hayvonlar']));
    importOfficialDir($this);

    expect(data_get($set->fresh()->config, 'ground'))->toBe('forest')
        ->and($set->fresh()->title)->toBe('Uy va yovvoyi hayvonlar');
});

it('keeps the background the builder chose after the import of a grouping set was planned', function (?string $planned, string $chosen): void {
    Storage::fake('local');
    writeOfficialSet($this->setsDir, groupingSet($this->setsDir));
    importOfficialDir($this);
    $set = officialSetsFor($this->owner)->sole();

    if ($planned !== null) {
        $set->forceFill(['config' => [...(array) $set->config, 'ground' => $planned]])->save();
    }

    writeOfficialSet($this->setsDir, groupingSet($this->setsDir, overrides: ['title' => 'Uy va yovvoyi hayvonlar']));
    $importer = app(OfficialSetImporter::class);
    $plan = $importer->plan($this->setsDir.'/uz-grouping-pictures.json', $this->owner);
    expect($plan['status'])->toBe(OfficialSetImporter::STATUS_UPDATE);

    $editor = app(GameContentService::class)->groupingEditorData($set->fresh(), 'uz');

    $this->actingAs($this->owner)->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, [
        'game_key' => 'grouping',
        'title' => $set->title,
        'description' => $set->description,
        'language' => $set->language,
        'grade_ids' => $set->selectedGradeIds(),
        'subject_id' => (string) $set->subject_id,
        'visibility' => 'public',
        'ground' => $chosen,
        'groups' => array_map(fn (array $group): array => ['id' => $group['id'], 'key' => $group['key'], 'name' => $group['name'], 'color' => $group['color']], $editor['groups']),
        'questions' => array_map(fn (array $element): array => [
            'id' => $element['id'],
            'group_key' => $element['group_key'],
            'type' => $element['type'],
            'text' => $element['text'],
            'existing_media_uuid' => $element['existing_media_uuid'],
        ], $editor['elements']),
    ]))->assertRedirect()->assertSessionHasNoErrors();

    $expected = $chosen === '' ? null : $chosen;
    expect(data_get($set->fresh()->config, 'ground'))->toBe($expected);

    $importer->apply($this->owner, $plan);

    expect(data_get($set->fresh()->config, 'ground'))->toBe($expected)
        ->and($set->fresh()->title)->toBe('Uy va yovvoyi hayvonlar')
        ->and(data_get($set->fresh()->config, OfficialSetImporter::HASH_KEY))->toBe($plan['hash']);
})->with([
    'chosen' => [null, 'ocean'],
    'changed' => ['forest', 'ocean'],
    'removed' => ['forest', ''],
]);

it('gives back every value the file owns when the builder changed it after the import was planned', function (Closure $file, Closure $change): void {
    Storage::fake('local');
    $document = $file($this->setsDir);
    writeOfficialSet($this->setsDir, $document);
    importOfficialDir($this);
    $set = officialSetsFor($this->owner)->sole();
    $owned = ['title', 'description', 'language', 'subject_id', 'grade_id', 'visibility'];
    $before = $set->only($owned);

    writeOfficialSet($this->setsDir, $change($document));
    $importer = app(OfficialSetImporter::class);
    $path = $this->setsDir.'/'.$document['source'].'.json';
    $plan = $importer->plan($path, $this->owner);
    expect($plan['status'])->toBe(OfficialSetImporter::STATUS_UPDATE);

    $set->forceFill([
        'title' => 'Another title',
        'description' => 'Another description, long enough for the builder.',
        'language' => 'ru',
        'subject_id' => null,
        'grade_id' => null,
        'visibility' => 'private',
    ])->save();

    $importer->apply($this->owner, $plan);

    expect($set->fresh()->only($owned))->toBe($before)
        ->and($importer->plan($path, $this->owner)['status'])->toBe(OfficialSetImporter::STATUS_UNCHANGED);
})->with([
    'tug of war' => [
        fn (string $dir): array => officialSet('en-vocab-animals-a1'),
        fn (array $set): array => array_replace_recursive($set, ['questions' => [['prompt' => 'Which animal is first?']]]),
    ],
    'grouping' => [
        fn (string $dir): array => groupingSet($dir),
        fn (array $set): array => array_replace_recursive($set, ['groups' => [['name' => 'Uydagi hayvonlar']]]),
    ],
]);

it('refuses a grouping set that carries one drawing under two names', function (): void {
    $set = groupingSet($this->setsDir);
    copy($this->setsDir.'/pictures/cat.webp', $this->setsDir.'/pictures/mushuk.webp');
    $set['questions'][3]['image'] = 'pictures/mushuk.webp';
    writeOfficialSet($this->setsDir, $set);

    $plan = app(OfficialSetImporter::class)->plan($this->setsDir.'/uz-grouping-pictures.json', $this->owner);

    expect($plan['status'])->toBe(OfficialSetImporter::STATUS_INVALID)
        ->and(implode("\n", $plan['errors']))
        ->toContain('questions.3.image is the drawing of questions.0.image under another name.');
});

it('takes a grouping set whose cards are pictures and texts together', function (): void {
    Storage::fake('local');
    $set = groupingSet($this->setsDir);
    unset($set['questions'][1]['image'], $set['questions'][4]['image'], $set['questions'][1]['alt'], $set['questions'][4]['alt']);
    $set['questions'][1]['text'] = 'Quyon';
    $set['questions'][4]['text'] = 'Bo\'ri';
    writeOfficialSet($this->setsDir, $set);

    importOfficialDir($this);

    $cards = groupingCards(officialSetsFor($this->owner)->sole());

    expect(array_column($cards, 'content_type'))->toBe(['image', 'text', 'image', 'image', 'text', 'image'])
        ->and(array_column($cards, 'prompt'))->toBe(['', 'Quyon', '', '', 'Bo\'ri', ''])
        ->and(array_filter(array_column($cards, 'media_id')))->toHaveCount(4)
        ->and(MediaAsset::query()->count())->toBe(4);
});

it('keeps the cards of a grouping set on their items when a group is added', function (): void {
    Storage::fake('local');
    writeOfficialSet($this->setsDir, groupingSet($this->setsDir));
    importOfficialDir($this);

    $set = officialSetsFor($this->owner)->sole();
    $cardsBefore = $set->items()->where('type', GameContentService::ITEM_GROUPING_ELEMENT)
        ->orderBy('sort_order')->pluck('id')->all();
    $pictures = array_column(groupingCards($set), 'media_id');

    $grown = groupingSet($this->setsDir);
    $grown['groups'][] = ['key' => 'water', 'name' => 'Suvda yashovchilar', 'color' => 'cyan'];

    foreach (['fish', 'crab', 'frog'] as $index => $name) {
        $grown['questions'][] = ['group' => 'water', 'image' => writeOfficialPicture($this->setsDir, $name, 120 + $index * 20), 'alt' => $name];
    }

    writeOfficialSet($this->setsDir, $grown);
    importOfficialDir($this);

    $set = $set->fresh();
    $cards = groupingCards($set);

    expect($set->items()->where('type', GameContentService::ITEM_GROUPING_GROUP)->count())->toBe(3)
        ->and($set->items()->where('type', GameContentService::ITEM_GROUPING_ELEMENT)
            ->orderBy('sort_order')->pluck('id')->take(6)->all())->toBe($cardsBefore)
        ->and(array_column($cards, 'group_key'))
        ->toBe(['home', 'home', 'home', 'wild', 'wild', 'wild', 'water', 'water', 'water'])
        ->and(array_slice(array_column($cards, 'media_id'), 0, 6))->toBe($pictures)
        ->and(MediaAsset::query()->count())->toBe(9);
});

function groupingBackground(ContentSet $set, string $key, User $owner): MediaAsset
{
    Storage::disk('local')->put('questions/'.$key.'-ground.png', 'ground');
    $media = MediaAsset::query()->create([
        'user_id' => $owner->getKey(),
        'disk' => 'local',
        'path' => 'questions/'.$key.'-ground.png',
        'original_name' => $key.'-ground.png',
        'mime_type' => 'image/png',
        'size_bytes' => 6,
        'kind' => GameContentService::QUESTION_IMAGE_KIND,
    ]);

    $set->items()
        ->where('type', GameContentService::ITEM_GROUPING_GROUP)
        ->get()
        ->firstOrFail(fn ($item): bool => data_get($item->answer_payload, 'key') === $key)
        ->update(['media_id' => $media->getKey()]);

    return $media;
}

function groupingGroupRows(ContentSet $set): array
{
    return $set->items()
        ->where('type', GameContentService::ITEM_GROUPING_GROUP)
        ->get()
        ->mapWithKeys(fn ($item): array => [data_get($item->answer_payload, 'key') => [(int) $item->getKey(), $item->media_id]])
        ->all();
}

it('keeps each group and its background on its key when the groups are reordered or one is inserted', function (): void {
    Storage::fake('local');
    $set = groupingSet($this->setsDir);
    writeOfficialSet($this->setsDir, $set);
    importOfficialDir($this);
    $stored = officialSetsFor($this->owner)->sole();
    groupingBackground($stored, 'home', $this->owner);
    groupingBackground($stored, 'wild', $this->owner);
    $before = groupingGroupRows($stored);

    writeOfficialSet($this->setsDir, [...$set, 'groups' => array_reverse($set['groups'])]);
    importOfficialDir($this);

    expect(groupingGroupRows($stored->fresh()))->toEqualCanonicalizing($before)
        ->and(groupingGroupRows($stored->fresh())['home'])->toBe($before['home']);

    $farm = array_map(fn (string $name): array => [
        'group' => 'farm',
        'image' => writeOfficialPicture($this->setsDir, $name, 200 + strlen($name) * 5),
        'alt' => $name,
    ], ['hen', 'goat', 'horse']);
    writeOfficialSet($this->setsDir, [
        ...$set,
        'groups' => [['key' => 'farm', 'name' => 'Ferma', 'color' => 'violet'], ...$set['groups']],
        'questions' => [...$set['questions'], ...$farm],
    ]);
    importOfficialDir($this);
    $after = groupingGroupRows($stored->fresh());

    expect($after['home'])->toBe($before['home'])
        ->and($after['wild'])->toBe($before['wild'])
        ->and($after['farm'][1])->toBeNull();
});

it('flags for review a group with a background whose key left the file', function (): void {
    Storage::fake('local');
    $set = groupingSet($this->setsDir);
    writeOfficialSet($this->setsDir, $set);
    importOfficialDir($this);
    $stored = officialSetsFor($this->owner)->sole();
    $media = groupingBackground($stored, 'wild', $this->owner);
    $before = groupingGroupRows($stored);

    $set['groups'][1]['key'] = 'forest';
    $set['questions'] = array_map(fn (array $card): array => [...$card, 'group' => $card['group'] === 'wild' ? 'forest' : $card['group']], $set['questions']);
    writeOfficialSet($this->setsDir, $set);

    $plan = app(OfficialSetImporter::class)->plan($this->setsDir.'/uz-grouping-pictures.json', $this->owner);

    expect($plan['status'])->toBe(OfficialSetImporter::STATUS_INVALID)
        ->and($plan['errors'])->toHaveCount(1)
        ->and($plan['errors'][0])->toContain('Review needed', 'Yovvoyi hayvonlar');

    $this->artisan('content:import-official-sets', ['path' => $this->setsDir, '--apply' => true])->assertFailed();

    expect(groupingGroupRows($stored->fresh()))->toBe($before)
        ->and(MediaAsset::query()->whereKey($media->getKey())->exists())->toBeTrue();
});

function describedGroupingSet(string $dir, array $alts): array
{
    $set = groupingSet($dir);

    foreach ($alts as $index => $alt) {
        $set['questions'][$index]['alt'] = $alt;
    }

    return $set;
}

it('carries a picture card description to the stored card, the preview and the board', function (): void {
    Storage::fake('local');
    writeOfficialSet($this->setsDir, groupingSet($this->setsDir));
    importOfficialDir($this);
    $undescribed = withoutDescriptions(groupingSet($this->setsDir));
    $undescribed['questions'][0]['alt'] = 'mushuk';
    $undescribed['questions'][3]['alt'] = 'sher';
    writeOfficialSet($this->setsDir, $undescribed);
    importOfficialDir($this);

    $set = officialSetsFor($this->owner)->sole();
    $alts = fn (array $elements): array => array_map(fn (array $element): ?string => $element['alt'] ?? null, $elements);
    $html = (string) $this->actingAs($this->owner)->get('/uz/games/'.$set->uuid)->assertOk()->getContent();
    $board = $this->get('/uz/games/grouping/'.$set->uuid)->viewData('grouping');

    expect($alts(app(GameContentService::class)->groupingData($set, 'uz')['elements']))->toBe(['mushuk', null, null, 'sher', null, null])
        ->and(collect($board['elements'])->pluck('alt')->filter()->sort()->values()->all())->toBe(['mushuk', 'sher'])
        ->and($html)->toContain('alt="mushuk"', 'alt="sher"', 'alt="Karta 2"', ': mushuk"', ': Karta 2"')
        ->and($html)->not->toContain('alt="'.e($set->title).'" class="h-full w-full object-cover"')
        ->and(app(OfficialSetImporter::class)->plan($this->setsDir.'/uz-grouping-pictures.json', $this->owner)['status'])
        ->toBe(OfficialSetImporter::STATUS_UNCHANGED);

    unset($undescribed['questions'][0]['alt']);
    writeOfficialSet($this->setsDir, $undescribed);
    importOfficialDir($this);

    expect($alts(app(GameContentService::class)->groupingData($set->fresh(), 'uz')['elements']))->toBe([null, null, null, 'sher', null, null]);
});

it('keeps a card description through a builder save until the picture changes', function (): void {
    Storage::fake('local');
    writeOfficialSet($this->setsDir, describedGroupingSet($this->setsDir, [0 => 'mushuk', 3 => 'sher']));
    importOfficialDir($this);

    $set = officialSetsFor($this->owner)->sole();
    $editor = app(GameContentService::class)->groupingEditorData($set, 'uz');
    $elements = array_map(fn (array $element): array => [
        'id' => $element['id'],
        'group_key' => $element['group_key'],
        'type' => $element['type'],
        'text' => $element['text'],
        'existing_media_uuid' => $element['existing_media_uuid'],
    ], $editor['elements']);
    $elements[3]['existing_media_uuid'] = $elements[4]['existing_media_uuid'];

    $this->actingAs($this->owner)->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, [
        'game_key' => 'grouping',
        'title' => $set->title,
        'description' => $set->description,
        'language' => $set->language,
        'grade_ids' => $set->selectedGradeIds(),
        'subject_id' => (string) $set->subject_id,
        'visibility' => 'public',
        'groups' => array_map(fn (array $group): array => ['id' => $group['id'], 'key' => $group['key'], 'name' => $group['name'], 'color' => $group['color']], $editor['groups']),
        'questions' => $elements,
    ]))->assertRedirect()->assertSessionHasNoErrors();

    $saved = app(GameContentService::class)->groupingData($set->fresh(), 'uz')['elements'];

    expect($saved[0]['alt'] ?? null)->toBe('mushuk')
        ->and($saved[3]['alt'] ?? null)->toBeNull();
});

it('refuses a card description that is empty, repeated, misplaced or gives the group away', function (Closure $break, string $error): void {
    writeOfficialSet($this->setsDir, $break(describedGroupingSet($this->setsDir, [0 => 'mushuk'])));

    $plan = app(OfficialSetImporter::class)->plan($this->setsDir.'/uz-grouping-pictures.json', $this->owner);

    expect($plan['status'])->toBe(OfficialSetImporter::STATUS_INVALID)
        ->and(implode("\n", $plan['errors']))->toContain($error);
})->with([
    'empty' => [function (array $set): array {
        $set['questions'][1]['alt'] = '  ';

        return $set;
    }, 'questions.1.alt must be 1-160 characters.'],
    'too long' => [function (array $set): array {
        $set['questions'][1]['alt'] = str_repeat('a', 161);

        return $set;
    }, 'questions.1.alt must be 1-160 characters.'],
    'repeated' => [function (array $set): array {
        $set['questions'][1]['alt'] = 'Mushuk';

        return $set;
    }, 'questions.1.alt duplicates questions.0.alt.'],
    'on a text card' => [function (array $set): array {
        unset($set['questions'][1]['image']);
        $set['questions'][1] += ['text' => 'It', 'alt' => 'it'];

        return $set;
    }, 'questions.1.alt belongs to a picture card only.'],
    'naming its group' => [function (array $set): array {
        $set['questions'][1]['alt'] = 'Uy hayvonlari: it';

        return $set;
    }, 'questions.1.alt names the group Uy hayvonlari'],
    'naming the other group' => [function (array $set): array {
        $set['questions'][1]['alt'] = 'yovvoyi HAYVONLAR emas';

        return $set;
    }, 'questions.1.alt names the group Yovvoyi hayvonlar'],
]);

it('takes a card description that only shares letters with a group name', function (): void {
    $set = describedGroupingSet($this->setsDir, [0 => "suvo'ti"]);
    $set['groups'][0]['name'] = 'Suv';
    writeOfficialSet($this->setsDir, $set);

    expect(app(OfficialSetImporter::class)->plan($this->setsDir.'/uz-grouping-pictures.json', $this->owner)['errors'])->toBe([]);
});

function withoutDescriptions(array $set): array
{
    $set['questions'] = array_map(fn (array $card): array => array_diff_key($card, ['alt' => true]), $set['questions']);

    return $set;
}

it('refuses a stale plan before it deletes a group that was given artwork after planning', function (): void {
    Storage::fake('local');
    $set = groupingSet($this->setsDir);
    writeOfficialSet($this->setsDir, $set);
    importOfficialDir($this);
    $stored = officialSetsFor($this->owner)->sole();

    $set['groups'][1]['key'] = 'forest';
    $set['questions'] = array_map(fn (array $card): array => [...$card, 'group' => $card['group'] === 'wild' ? 'forest' : $card['group']], $set['questions']);
    writeOfficialSet($this->setsDir, $set);

    $importer = app(OfficialSetImporter::class);
    $plan = $importer->plan($this->setsDir.'/uz-grouping-pictures.json', $this->owner);
    expect($plan['status'])->toBe(OfficialSetImporter::STATUS_UPDATE);

    $media = groupingBackground($stored, 'wild', $this->owner);
    $before = groupingGroupRows($stored);
    $refusal = null;

    try {
        $importer->apply($this->owner, $plan);
    } catch (RuntimeException $exception) {
        $refusal = $exception->getMessage();
    }

    expect(groupingGroupRows($stored->fresh()))->toBe($before)
        ->and(MediaAsset::query()->whereKey($media->getKey())->exists())->toBeTrue()
        ->and($refusal)->toContain('changed after the plan was made');
});

it('refuses a stale plan when one stored identity value of an item changed after planning', function (Closure $change): void {
    Storage::fake('local');
    writeOfficialSet($this->setsDir, groupingSet($this->setsDir));
    importOfficialDir($this);
    $stored = officialSetsFor($this->owner)->sole();
    writeOfficialSet($this->setsDir, groupingSet($this->setsDir, overrides: ['title' => 'Uy va yovvoyi hayvonlar']));

    $importer = app(OfficialSetImporter::class);
    $plan = $importer->plan($this->setsDir.'/uz-grouping-pictures.json', $this->owner);
    expect($plan['status'])->toBe(OfficialSetImporter::STATUS_UPDATE);

    $change($stored);

    expect(fn () => $importer->apply($this->owner, $plan))->toThrow(RuntimeException::class, 'changed after the plan was made')
        ->and($stored->fresh()->title)->toBe($stored->title);
})->with([
    'id' => [function (ContentSet $set): void {
        $last = $set->items()->reorder('id', 'desc')->firstOrFail();
        $set->items()->whereKey($last->getKey())->update(['id' => $last->getKey() + 1000]);
    }],
    'type' => [function (ContentSet $set): void {
        $set->items()->where('type', GameContentService::ITEM_GROUPING_ELEMENT)->firstOrFail()
            ->update(['type' => GameContentService::ITEM_OPEN]);
    }],
    'group key' => [function (ContentSet $set): void {
        $group = $set->items()->where('type', GameContentService::ITEM_GROUPING_GROUP)->firstOrFail();
        $group->update(['answer_payload' => [...$group->answer_payload, 'key' => 'sea']]);
    }],
    'group picture' => [function (ContentSet $set): void {
        $group = $set->items()->where('type', GameContentService::ITEM_GROUPING_GROUP)->firstOrFail();
        $group->update(['answer_payload' => [...$group->answer_payload, 'picture' => 'paw']]);
    }],
]);

it('asks a description only of a picture the stored grouping set does not already hold', function (string $source, array $firstImportErrors): void {
    Storage::fake('local');
    $plan = fn (): array => app(OfficialSetImporter::class)->plan($this->setsDir.'/'.$source.'.json', $this->owner);
    $described = groupingSet($this->setsDir, $source);
    writeOfficialSet($this->setsDir, withoutDescriptions($described));

    expect($plan()['errors'])->toBe($firstImportErrors);

    writeOfficialSet($this->setsDir, $firstImportErrors === [] ? withoutDescriptions($described) : $described);
    importOfficialDir($this);
    writeOfficialSet($this->setsDir, withoutDescriptions($described));

    expect($plan()['errors'])->toBe([]);

    writeOfficialPicture($this->setsDir, 'dog', 251);

    expect($plan()['status'])->toBe(OfficialSetImporter::STATUS_INVALID)
        ->and($plan()['errors'])->toBe(['questions.1.alt is required for a new or replaced picture.']);
})->with([
    'a new set' => ['uz-grouping-pictures', array_map(fn (int $index): string => "questions.{$index}.alt is required for a new or replaced picture.", range(0, 5))],
    'a shipped unnamed set' => ['uz-grouping-colors', []],
]);
