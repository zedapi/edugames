<?php

use App\Models\ContentSet;
use App\Models\MediaAsset;
use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\OnlineQuizService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\GameSetFactory;
use Tests\Support\OnlineQuizEdit;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    $this->owner = User::factory()->create();
});

/**
 * SQLite compiles a row lock to the empty string, so every select is compiled a second time
 * with the MySQL grammar.
 */
final class SetSaveRecorder extends SQLiteGrammar
{
    /** @var list<string> */
    public array $statements = [];

    public int $outermost = 0;

    public function compileSelect(QueryBuilder $query): string
    {
        $this->note((new MySqlGrammar($this->connection))->compileSelect($query));

        return parent::compileSelect($query);
    }

    public function compileUpdate(QueryBuilder $query, array $values): string
    {
        $this->note('update '.$query->from);

        return parent::compileUpdate($query, $values);
    }

    public function compileInsert(QueryBuilder $query, array $values): string
    {
        $this->note('insert '.$query->from);

        return parent::compileInsert($query, $values);
    }

    private function note(string $statement): void
    {
        if ($this->connection->transactionLevel() > $this->outermost) {
            $this->statements[] = $statement;
        }
    }
}

/**
 * @return list<string>
 */
function setSaveStatements(Closure $act): array
{
    $connection = DB::connection();
    $grammar = $connection->getQueryGrammar();
    $recorder = new SetSaveRecorder($connection);
    $recorder->outermost = $connection->transactionLevel();
    $connection->setQueryGrammar($recorder);

    try {
        $act();
    } finally {
        $connection->setQueryGrammar($grammar);
    }

    return $recorder->statements;
}

/**
 * @return object{levels: list<int>, requests: list<string>}
 */
function setSaveCdn(string $uploaded = 'ready', string $read = 'processing'): object
{
    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.fail_open', false);
    config()->set('edugames.media.cdn.base_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    config()->set('edugames.media.cdn.ca_bundle', null);
    config()->set('edugames.media.cdn.poll_ready_attempts', 0);
    $seen = (object) ['levels' => [], 'requests' => []];
    $outermost = DB::transactionLevel();

    Http::fake(function (Request $request) use ($seen, $outermost, $uploaded, $read) {
        $upload = str_ends_with($request->url(), '/upload');
        $status = $upload ? $uploaded : $read;
        $seen->levels[] = DB::transactionLevel() - $outermost;
        $seen->requests[] = $upload ? 'upload' : $request->method();
        $uuid = $upload ? (string) Str::uuid() : basename((string) parse_url($request->url(), PHP_URL_PATH));

        return Http::response(['data' => [
            'uuid' => $uuid,
            'status' => $status,
            'scan_status' => $status === 'ready' ? 'clean' : 'pending',
            'preview_url' => $status === 'ready' ? 'https://cdn.test/f/'.$uuid.'.webp' : null,
        ]]);
    });

    return $seen;
}

function setSavePicture(User $owner, string $kind): MediaAsset
{
    $uuid = (string) Str::uuid();

    return MediaAsset::query()->create([
        'uuid' => $uuid,
        'user_id' => $owner->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.$uuid,
        'original_name' => 'a.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => $kind,
        'metadata' => ['cdn' => ['uuid' => $uuid, 'status' => 'processing', 'scan_status' => 'pending']],
    ]);
}

it('locks the whole row of the set before anything else in the save', function (string $gameKey): void {
    $set = GameSetFactory::create($this->owner, $gameKey);

    $statements = setSaveStatements(fn () => app(GameContentService::class)->update($this->owner, $set, GameSetFactory::payload($gameKey), revision: null));

    expect($statements[0])->toBe('select * from `content_sets` where `content_sets`.`id` = ? limit 1 for update')
        ->and($statements)->toContain('update content_sets');
})->with([
    GameContentService::GAME_TUG_OF_WAR,
    GameContentService::GAME_MATCH_PAIRS,
    GameContentService::GAME_GROUPING,
    GameContentService::GAME_JEOPARDY,
    GameContentService::GAME_TICKETS,
]);

it('locks the row before a quick switch or a full quiz save writes it', function (string $table, Closure $act): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_TUG_OF_WAR);
    $quiz = OnlineQuizSubject::query()->create([
        'user_id' => $this->owner->getKey(),
        'name' => 'Viktorina',
        'slug' => 'viktorina',
        'language' => 'uz',
        'visibility' => 'public',
    ]);

    $opened = OnlineQuizEdit::opened($quiz, []);

    $statements = setSaveStatements(fn () => $act($set, $quiz, $opened));

    expect($statements[0])->toBe("select * from `{$table}` where `{$table}`.`id` = ? limit 1 for update")
        ->and($statements)->toContain("update {$table}");
})->with([
    'visibility of a set' => ['content_sets', fn (ContentSet $set) => app(GameContentService::class)->changeVisibility($set, $set->visibility === 'public' ? 'private' : 'public')],
    'title of a set' => ['content_sets', fn (ContentSet $set) => app(GameContentService::class)->changeMeta($set, 'Yangi nom', 'Yangi tavsif')],
    'visibility of a quiz' => ['online_quiz_subjects', fn (ContentSet $set, OnlineQuizSubject $quiz) => app(OnlineQuizService::class)->updateVisibility($quiz, 'private')],
    'title of a quiz' => ['online_quiz_subjects', fn (ContentSet $set, OnlineQuizSubject $quiz) => app(OnlineQuizService::class)->changeMeta($quiz, 'Yangi nom', null)],
    'full save of a quiz' => ['online_quiz_subjects', fn (ContentSet $set, OnlineQuizSubject $quiz, array $opened) => app(OnlineQuizService::class)->updateSubject($quiz, [...$opened, 'name' => 'Yangi nom'])],
]);

it('uploads a new cover before it locks the set', function (string $gameKey): void {
    $set = GameSetFactory::create($this->owner, $gameKey);
    $cdn = setSaveCdn();

    $statements = setSaveStatements(fn () => app(GameContentService::class)->update($this->owner, $set, GameSetFactory::payload($gameKey, [
        'cover_image' => UploadedFile::fake()->image('cover.png', 640, 480),
    ]), revision: null));

    $cover = $set->fresh()->coverMedia;

    expect($cdn->requests)->toBe(['upload'])
        ->and($cdn->levels)->toBe([0])
        ->and($statements)->not->toContain('insert media_assets')
        ->and($cover?->kind)->toBe('content-set-cover')
        ->and(MediaAsset::query()->count())->toBe(1);
})->with([GameContentService::GAME_TUG_OF_WAR, GameContentService::GAME_GROUPING, GameContentService::GAME_JEOPARDY, GameContentService::GAME_TICKETS]);

it('uploads no file when the save names a cover that is already stored', function (): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_TUG_OF_WAR);
    $stored = setSavePicture($this->owner, GameContentService::TEMP_COVER_IMAGE_KIND);
    $stored->forceFill(['metadata' => ['cdn' => ['uuid' => $stored->uuid, 'status' => 'ready', 'scan_status' => 'clean']]])->save();
    $cdn = setSaveCdn();

    app(GameContentService::class)->update($this->owner, $set, GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR, [
        'cover_media_uuid' => $stored->uuid,
        'cover_image' => UploadedFile::fake()->image('cover.png', 640, 480),
    ]), revision: null);

    expect($cdn->requests)->toBe([])
        ->and((int) $set->fresh()->cover_media_id)->toBe((int) $stored->getKey());
});

it('leaves no cover behind when the save fails after the upload', function (): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_TUG_OF_WAR);
    $paths = [];
    DB::listen(function (QueryExecuted $query) use (&$paths): void {
        if (str_starts_with($query->sql, 'insert into "media_assets"')) {
            $paths = Storage::disk('local')->allFiles('content/covers');
        }
    });

    expect(fn () => app(GameContentService::class)->update(
        $this->owner,
        $set,
        GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR, ['cover_image' => UploadedFile::fake()->image('cover.png', 640, 480)]),
        beforeCommit: fn () => throw new RuntimeException('refused'),
        revision: null,
    ))->toThrow(RuntimeException::class, 'refused');

    expect($paths)->toHaveCount(1)
        ->and(Storage::disk('local')->allFiles('content/covers'))->toBe([])
        ->and(MediaAsset::withTrashed()->count())->toBe(0)
        ->and($set->fresh()->cover_media_id)->toBeNull();
});

it('leaves a cover refused right after its upload to the prune of temporary pictures', function (): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_TUG_OF_WAR);
    $cdn = setSaveCdn(uploaded: 'processing', read: 'failed');

    expect(fn () => app(GameContentService::class)->update($this->owner, $set, GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR, [
        'cover_image' => UploadedFile::fake()->image('cover.png', 640, 480),
    ]), revision: null))->toThrow(ValidationException::class)
        ->and($cdn->requests)->toBe(['upload', 'GET'])
        ->and(MediaAsset::query()->count())->toBe(1)
        ->and($set->fresh()->cover_media_id)->toBeNull();

    $this->artisan('media:prune-temporary', ['--hours' => 24])->assertSuccessful();
    expect(MediaAsset::query()->count())->toBe(1);

    $this->travel(25)->hours();
    $this->artisan('media:prune-temporary', ['--hours' => 24])->assertSuccessful();

    expect(MediaAsset::withTrashed()->count())->toBe(0)
        ->and($cdn->requests)->toBe(['upload', 'GET', 'DELETE']);
});

it('uploads a new cover of a quiz before it locks the quiz', function (): void {
    $quiz = OnlineQuizSubject::query()->create([
        'user_id' => $this->owner->getKey(),
        'name' => 'Viktorina',
        'slug' => 'viktorina',
        'language' => 'uz',
        'visibility' => 'private',
    ]);
    $cdn = setSaveCdn();
    $revision = OnlineQuizEdit::revision($quiz);

    $statements = setSaveStatements(fn () => app(OnlineQuizService::class)->updateSubject($quiz, [
        'revision' => $revision,
        'name' => 'Viktorina',
        'cover_image' => UploadedFile::fake()->image('cover.png', 640, 480),
    ]));

    expect($cdn->requests)->toBe(['upload'])
        ->and($cdn->levels)->toBe([0])
        ->and($statements)->not->toContain('insert media_assets')
        ->and($quiz->fresh()->coverMedia?->kind)->toBe('content-set-cover')
        ->and($quiz->coverMedia?->kind)->toBe('content-set-cover')
        ->and(MediaAsset::query()->count())->toBe(1);
});

it('leaves no new cover of a quiz behind and keeps the old one when the save fails after the upload', function (): void {
    $old = MediaAsset::query()->create([
        'user_id' => $this->owner->getKey(),
        'disk' => 'local',
        'path' => 'games/online-quiz/covers/old.webp',
        'original_name' => 'old.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => GameContentService::COVER_IMAGE_KIND,
    ]);
    Storage::disk('local')->put($old->path, 'old');
    $quiz = OnlineQuizSubject::query()->create([
        'user_id' => $this->owner->getKey(),
        'name' => 'Viktorina',
        'slug' => 'viktorina',
        'language' => 'uz',
        'visibility' => 'private',
        'cover_media_id' => $old->getKey(),
    ]);
    $uploaded = [];
    MediaAsset::created(function (MediaAsset $asset) use (&$uploaded): void {
        $uploaded[] = [$asset->kind, Storage::disk('local')->exists($asset->path)];
    });
    $written = null;
    OnlineQuizSubject::saved(function (OnlineQuizSubject $saved) use (&$written): void {
        $written = (int) $saved->cover_media_id;

        throw new RuntimeException('refused');
    });

    expect(fn () => app(OnlineQuizService::class)->updateSubject($quiz, [
        'revision' => OnlineQuizEdit::revision($quiz),
        'name' => 'Viktorina',
        'cover_image' => UploadedFile::fake()->image('cover.png', 640, 480),
    ]))->toThrow(RuntimeException::class, 'refused');

    expect($uploaded)->toBe([[GameContentService::TEMP_COVER_IMAGE_KIND, true]])
        ->and($written)->toBeGreaterThan((int) $old->getKey())
        ->and(MediaAsset::withTrashed()->pluck('id')->all())->toBe([$old->getKey()])
        ->and(Storage::disk('local')->allFiles('games/online-quiz/covers'))->toBe([$old->path])
        ->and((int) $quiz->fresh()->cover_media_id)->toBe((int) $old->getKey());
});

it('asks the service about a picture still in work once, before the save opens its transaction', function (string $act, string $answer): void {
    Queue::fake();
    $games = app(GameContentService::class);
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_TUG_OF_WAR);
    $picture = setSavePicture($this->owner, GameContentService::QUESTION_IMAGE_KIND);
    $cover = setSavePicture($this->owner, 'content-set-cover');
    $cdn = setSaveCdn(read: $answer);
    $payload = GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR, ['existing_cover_media_uuid' => $cover->uuid]);
    $payload['questions'][0]['existing_media_uuid'] = $picture->uuid;
    $payload['questions'][1]['existing_media_uuid'] = $picture->uuid;

    $saved = $act === 'update' ? $games->update($this->owner, $set, $payload, revision: null) : $games->create($this->owner, $payload);

    expect($cdn->requests)->toBe(['GET', 'GET'])
        ->and($cdn->levels)->toBe([0, 0])
        ->and(data_get($picture->fresh()->metadata, 'cdn.status'))->toBe($answer)
        ->and($saved->items()->where('media_id', $picture->getKey())->count())->toBe(2)
        ->and((int) $saved->cover_media_id)->toBe((int) $cover->getKey());
})->with(['update', 'create'])->with(['ready', 'processing']);

it('refuses a picture the service will never serve without asking about it', function (array $metadata): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_TUG_OF_WAR);
    $picture = setSavePicture($this->owner, GameContentService::QUESTION_IMAGE_KIND);
    $picture->forceFill(['metadata' => array_replace_recursive((array) $picture->metadata, $metadata)])->save();
    $cdn = setSaveCdn(read: 'ready');
    $payload = GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR);
    $payload['questions'][0]['existing_media_uuid'] = $picture->uuid;

    expect(fn () => app(GameContentService::class)->update($this->owner, $set, $payload, revision: null))->toThrow(ValidationException::class)
        ->and($cdn->requests)->toBe([]);
})->with([
    'blocked' => [['cdn' => ['status' => 'failed', 'scan_status' => 'clean', 'unavailable_reason' => 'blocked']]],
    'refused' => [['refused' => true]],
]);

it('never asks the service about a picture of another person', function (): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_TUG_OF_WAR);
    $picture = setSavePicture(User::factory()->create(), GameContentService::QUESTION_IMAGE_KIND);
    $cdn = setSaveCdn(read: 'ready');
    $payload = GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR);
    $payload['questions'][0]['existing_media_uuid'] = $picture->uuid;

    app(GameContentService::class)->update($this->owner, $set, $payload, revision: null);

    expect($cdn->requests)->toBe([])
        ->and(ContentSet::query()->whereHas('items', fn ($items) => $items->where('media_id', $picture->getKey()))->exists())->toBeFalse();
});

it('keeps the cover of a stored save when clearing the old one fails', function (): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_TUG_OF_WAR);
    $games = app(GameContentService::class);
    $cover = fn (): array => GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR, ['cover_image' => UploadedFile::fake()->image('cover.png', 640, 480)]);
    $games->update($this->owner, $set, $cover(), revision: null);
    $old = (int) $set->fresh()->cover_media_id;
    $failed = false;
    MediaAsset::forceDeleting(function (MediaAsset $asset) use ($old, &$failed): void {
        if ((int) $asset->getKey() === $old && ! $failed) {
            $failed = true;

            throw new RuntimeException('clearing failed');
        }
    });

    try {
        $games->update($this->owner, $set, $cover(), revision: null);
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('clearing failed');
    }

    $stored = $set->fresh()->coverMedia;

    expect($failed)->toBeTrue()
        ->and($stored)->not->toBeNull()
        ->and((int) $stored->getKey())->not->toBe($old)
        ->and(Storage::disk('local')->exists($stored->path))->toBeTrue();
});

it('answers with the reason of the failed save when its cover cannot be cleared either', function (): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_TUG_OF_WAR);
    $asked = false;
    MediaAsset::forceDeleting(function () use (&$asked): void {
        $asked = true;

        throw new RuntimeException('clearing failed');
    });

    expect(fn () => app(GameContentService::class)->update(
        $this->owner,
        $set,
        GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR, ['cover_image' => UploadedFile::fake()->image('cover.png', 640, 480)]),
        beforeCommit: fn () => throw new RuntimeException('refused'),
        revision: null,
    ))->toThrow(RuntimeException::class, 'refused')
        ->and($asked)->toBeTrue();
});
