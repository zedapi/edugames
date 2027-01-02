<?php

use App\Http\Requests\Games\OnlineQuizStoreSubjectRequest;
use App\Http\Requests\Games\StoreGameContentSetRequest;
use App\Models\ContentItem;
use App\Models\ContentItemOption;
use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\FeatureUsage;
use App\Models\MediaAsset;
use App\Models\OnlineQuizQuestion;
use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Games\GameContentService;
use App\Services\Games\OnlineQuizService;
use App\Services\Media\MediaUploadService;
use App\Support\MediaAssetReferences;
use Database\Seeders\EducationSeeder;
use Database\Seeders\PlansSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\GameSetFactory;
use Tests\Support\OnlineQuizEdit;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.edugames.uz');
    config()->set('edugames.media.cdn.base_url', 'https://cdn.edugames.uz');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    config()->set('edugames.media.cdn.ca_bundle', null);
    Http::fake(['*' => Http::response(['data' => ['status' => 'deleted']], 200)]);
});

dataset('shared image storage', ['local disk' => 'local', 'cdn' => 'cdn']);

function sharedImageAsset(User $owner, string $storage, string $kind = GameContentService::TEMP_QUESTION_IMAGE_KIND): MediaAsset
{
    $uuid = (string) Str::uuid();

    if ($storage === 'cdn') {
        return MediaAsset::query()->create([
            'uuid' => $uuid,
            'user_id' => $owner->getKey(),
            'disk' => 'cdn',
            'path' => 'cdn/'.$uuid,
            'original_name' => 'shared.webp',
            'mime_type' => 'image/webp',
            'size_bytes' => 1024,
            'kind' => $kind,
            'metadata' => ['cdn' => [
                'uuid' => $uuid,
                'status' => 'ready',
                'scan_status' => 'clean',
                'preview_url' => 'https://cdn.edugames.uz/f/'.$uuid.'.webp',
            ]],
        ]);
    }

    $path = 'content/questions/'.$uuid.'.webp';
    Storage::disk('local')->put($path, 'shared-image-bytes');

    return MediaAsset::query()->create([
        'uuid' => $uuid,
        'user_id' => $owner->getKey(),
        'disk' => 'local',
        'path' => $path,
        'original_name' => 'shared.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 18,
        'kind' => $kind,
    ]);
}

function sharedImageCdnDeletes(MediaAsset $asset): int
{
    return collect(Http::recorded())
        ->filter(fn (array $pair): bool => $pair[0] instanceof Request
            && $pair[0]->method() === 'DELETE'
            && str_contains($pair[0]->url(), '/media/'.$asset->uuid))
        ->count();
}

function expectSharedImageKept(MediaAsset $asset, array $holders): void
{
    foreach ($holders as [$table, $column, $id]) {
        expect((int) DB::table($table)->where('id', $id)->value($column))
            ->toBe((int) $asset->getKey(), "{$table}.{$column} of row {$id} still holds the asset");
    }

    expect(MediaAsset::query()->whereKey($asset->getKey())->exists())->toBeTrue('asset row exists');

    if ($asset->disk === 'local') {
        Storage::disk('local')->assertExists($asset->path);
    }

    expect(sharedImageCdnDeletes($asset))->toBe(0);
}

function expectSharedImagePurged(MediaAsset $asset): void
{
    expect(MediaAsset::withTrashed()->whereKey($asset->getKey())->exists())->toBeFalse('asset row is purged');

    if ($asset->disk === 'local') {
        Storage::disk('local')->assertMissing($asset->path);
    } else {
        expect(sharedImageCdnDeletes($asset))->toBe(1);
    }
}

/**
 * @param  array<int, array<string, mixed>>  $rows
 */
function sharedImageSet(User $owner, string $game, array $rows, array $extra = []): array
{
    $payload = GameSetFactory::payload($game, $extra);

    foreach ($rows as $index => $row) {
        $payload['questions'][$index] = array_replace($payload['questions'][$index], $row);
    }

    $set = app(GameContentService::class)->create($owner, $payload);
    $items = $set->items()->orderBy('sort_order')->get();

    foreach ($payload['questions'] as $index => $question) {
        $payload['questions'][$index]['id'] = $items[$index]->getKey();
    }

    return [$set->fresh(), $payload, $items];
}

function sharedImageUpdate(User $owner, ContentSet $set, array $payload): void
{
    app(GameContentService::class)->update($owner, $set->fresh(), $payload, revision: null);
}

it('keeps a shared picture when one question clears it', function (string $storage): void {
    Log::spy();
    $owner = User::factory()->create();
    $asset = sharedImageAsset($owner, $storage);
    [$set, $payload, $items] = sharedImageSet($owner, GameContentService::GAME_TUG_OF_WAR, [
        ['temp_image_uuid' => $asset->uuid],
        ['temp_image_uuid' => $asset->uuid],
    ]);

    unset($payload['questions'][0]['temp_image_uuid'], $payload['questions'][1]['temp_image_uuid']);
    $payload['questions'][0]['remove_image'] = true;
    sharedImageUpdate($owner, $set, $payload);

    expect($items[0]->fresh()->media_id)->toBeNull();
    expectSharedImageKept($asset, [['content_items', 'media_id', $items[1]->getKey()]]);
    Log::shouldHaveReceived('info')->with('media.purge.skipped_referenced', ['media_asset_id' => (int) $asset->getKey()]);
})->with('shared image storage');

it('keeps a shared picture when one question replaces it', function (string $storage): void {
    $owner = User::factory()->create();
    $asset = sharedImageAsset($owner, $storage);
    $replacement = sharedImageAsset($owner, $storage);
    [$set, $payload, $items] = sharedImageSet($owner, GameContentService::GAME_TUG_OF_WAR, [
        ['temp_image_uuid' => $asset->uuid],
        ['temp_image_uuid' => $asset->uuid],
    ]);

    $payload['questions'][0]['temp_image_uuid'] = $replacement->uuid;
    sharedImageUpdate($owner, $set, $payload);

    expect((int) $items[0]->fresh()->media_id)->toBe((int) $replacement->getKey());
    expectSharedImageKept($asset, [['content_items', 'media_id', $items[1]->getKey()]]);
})->with('shared image storage');

it('keeps a shared picture when a question holding it is removed from the set', function (string $storage): void {
    $owner = User::factory()->create();
    $asset = sharedImageAsset($owner, $storage);
    [$set, $payload, $items] = sharedImageSet($owner, GameContentService::GAME_TRUE_FALSE, [
        ['temp_image_uuid' => $asset->uuid],
        ['temp_image_uuid' => $asset->uuid],
    ]);

    array_shift($payload['questions']);
    sharedImageUpdate($owner, $set, $payload);

    expect(ContentItem::query()->whereKey($items[0]->getKey())->exists())->toBeFalse();
    expectSharedImageKept($asset, [['content_items', 'media_id', $items[1]->getKey()]]);
})->with('shared image storage');

it('keeps a match-pairs picture shared between a left and a right side', function (string $cleared): void {
    $owner = User::factory()->create();
    $asset = sharedImageAsset($owner, 'local');
    [$set, $payload, $items] = sharedImageSet($owner, GameContentService::GAME_MATCH_PAIRS, [
        ['left_type' => 'image', 'left_text' => '', 'left_temp_image_uuid' => $asset->uuid],
        ['right_type' => 'image', 'right_text' => '', 'right_temp_image_uuid' => $asset->uuid],
    ]);
    $rightOption = ContentItemOption::query()->where('item_id', $items[1]->getKey())->firstOrFail();

    if ($cleared === 'left') {
        $payload['questions'][0] = array_replace($payload['questions'][0], ['left_type' => 'text', 'left_text' => 'QA-LEFT-TEXT']);
        $holders = [['content_item_options', 'media_id', $rightOption->getKey()]];
        $clearedSide = fn () => $items[0]->fresh()->media_id;
    } else {
        $payload['questions'][1] = array_replace($payload['questions'][1], ['right_type' => 'text', 'right_text' => 'QA-RIGHT-TEXT']);
        $holders = [['content_items', 'media_id', $items[0]->getKey()]];
        $clearedSide = fn () => $rightOption->fresh()->media_id;
    }

    sharedImageUpdate($owner, $set, $payload);

    expect($clearedSide())->toBeNull();
    expectSharedImageKept($asset, $holders);
})->with(['left side cleared' => 'left', 'right side cleared' => 'right']);

it('keeps a grouping picture shared by two elements when one element drops it', function (): void {
    $owner = User::factory()->create();
    $asset = sharedImageAsset($owner, 'local');
    $payload = GameSetFactory::payload(GameContentService::GAME_GROUPING);
    $payload['questions'][0] = array_replace($payload['questions'][0], ['type' => 'image', 'temp_image_uuid' => $asset->uuid]);
    $payload['questions'][1] = array_replace($payload['questions'][1], ['type' => 'image', 'temp_image_uuid' => $asset->uuid]);
    $set = app(GameContentService::class)->create($owner, $payload);
    $groups = $set->items()->where('type', GameContentService::ITEM_GROUPING_GROUP)->orderBy('sort_order')->get();
    $elements = $set->items()->where('type', GameContentService::ITEM_GROUPING_ELEMENT)->orderBy('sort_order')->get();

    foreach ($groups as $index => $group) {
        $payload['groups'][$index]['id'] = $group->getKey();
    }

    foreach ($elements as $index => $element) {
        $payload['questions'][$index]['id'] = $element->getKey();
    }

    $payload['questions'][0] = array_replace($payload['questions'][0], ['type' => 'text', 'text' => 'QA-ELEMENT-TEXT']);
    unset($payload['questions'][0]['temp_image_uuid']);
    sharedImageUpdate($owner, $set, $payload);

    expect($elements[0]->fresh()->media_id)->toBeNull();
    expectSharedImageKept($asset, [['content_items', 'media_id', $elements[1]->getKey()]]);
});

it('keeps a jeopardy picture shared by two clues when one clue clears it', function (): void {
    $owner = User::factory()->create();
    $asset = sharedImageAsset($owner, 'local');
    [$set, $payload, $items] = sharedImageSet($owner, GameContentService::GAME_JEOPARDY, [
        ['content_type' => 'image', 'prompt' => '', 'temp_image_uuid' => $asset->uuid],
        ['content_type' => 'image', 'prompt' => '', 'temp_image_uuid' => $asset->uuid],
    ]);

    unset($payload['questions'][0]['temp_image_uuid']);
    $payload['questions'][0] = array_replace($payload['questions'][0], ['content_type' => 'text', 'prompt' => 'QA-TEXT', 'remove_image' => true]);
    sharedImageUpdate($owner, $set, $payload);

    expect($items[0]->fresh()->media_id)->toBeNull();
    expectSharedImageKept($asset, [['content_items', 'media_id', $items[1]->getKey()]]);
});

it('keeps a tickets picture shared by two questions when one question clears it', function (): void {
    $owner = User::factory()->create();
    $asset = sharedImageAsset($owner, 'local');
    [$set, $payload, $items] = sharedImageSet($owner, GameContentService::GAME_TICKETS, [
        ['temp_image_uuid' => $asset->uuid],
        ['temp_image_uuid' => $asset->uuid],
    ]);

    unset($payload['questions'][0]['temp_image_uuid']);
    $payload['questions'][0]['remove_image'] = true;
    sharedImageUpdate($owner, $set, $payload);

    expect($items[0]->fresh()->media_id)->toBeNull();
    expectSharedImageKept($asset, [['content_items', 'media_id', $items[1]->getKey()]]);
});

it('keeps an asset that is both the cover and a question picture when the cover is removed', function (): void {
    $owner = User::factory()->create();
    $asset = sharedImageAsset($owner, 'local');
    [$set, $payload, $items] = sharedImageSet($owner, GameContentService::GAME_TUG_OF_WAR, [
        ['temp_image_uuid' => $asset->uuid],
    ]);
    DB::table('content_sets')->where('id', $set->getKey())->update(['cover_media_id' => $asset->getKey()]);

    $payload['remove_cover_image'] = true;
    sharedImageUpdate($owner, $set, $payload);

    expect($set->fresh()->cover_media_id)->toBeNull();
    expectSharedImageKept($asset, [['content_items', 'media_id', $items[0]->getKey()]]);
});

it('keeps a picture that a question of a soft-deleted set still holds', function (string $storage): void {
    $owner = User::factory()->create();
    $asset = sharedImageAsset($owner, $storage);
    [$set, $payload, $items] = sharedImageSet($owner, GameContentService::GAME_TUG_OF_WAR, [
        ['temp_image_uuid' => $asset->uuid],
    ]);
    [$trashed, , $trashedItems] = sharedImageSet($owner, GameContentService::GAME_TUG_OF_WAR, [
        ['temp_image_uuid' => $asset->uuid],
    ]);
    app(GameContentService::class)->delete($trashed);
    expect($trashed->fresh()->trashed())->toBeTrue();

    unset($payload['questions'][0]['temp_image_uuid']);
    $payload['questions'][0]['remove_image'] = true;
    sharedImageUpdate($owner, $set, $payload);

    expect($items[0]->fresh()->media_id)->toBeNull();
    expectSharedImageKept($asset, [['content_items', 'media_id', $trashedItems[0]->getKey()]]);
})->with('shared image storage');

it('keeps a picture that another live set of the owner still uses', function (string $storage): void {
    $owner = User::factory()->create();
    $asset = sharedImageAsset($owner, $storage);
    [$set, $payload, $items] = sharedImageSet($owner, GameContentService::GAME_TUG_OF_WAR, [
        ['temp_image_uuid' => $asset->uuid],
    ]);
    [, , $otherItems] = sharedImageSet($owner, GameContentService::GAME_BARABAN, [
        ['temp_image_uuid' => $asset->uuid],
    ]);

    array_shift($payload['questions']);
    sharedImageUpdate($owner, $set, $payload);

    expect(ContentItem::query()->whereKey($items[0]->getKey())->exists())->toBeFalse();
    expectSharedImageKept($asset, [['content_items', 'media_id', $otherItems[0]->getKey()]]);
})->with('shared image storage');

it('purges a shared picture exactly once when its last holders drop it', function (string $storage): void {
    $owner = User::factory()->create();
    $asset = sharedImageAsset($owner, $storage);
    [$set, $payload, $items] = sharedImageSet($owner, GameContentService::GAME_TUG_OF_WAR, [
        ['temp_image_uuid' => $asset->uuid],
        ['temp_image_uuid' => $asset->uuid],
    ]);

    foreach ([0, 1] as $index) {
        unset($payload['questions'][$index]['temp_image_uuid']);
        $payload['questions'][$index]['remove_image'] = true;
    }

    sharedImageUpdate($owner, $set, $payload);

    expect($items[0]->fresh()->media_id)->toBeNull()
        ->and($items[1]->fresh()->media_id)->toBeNull();
    expectSharedImagePurged($asset);
})->with('shared image storage');

function sharedImageQuizSubject(User $owner, ?int $coverId = null): OnlineQuizSubject
{
    return OnlineQuizSubject::query()->create([
        'user_id' => $owner->getKey(),
        'name' => 'QA quiz',
        'slug' => 'qa-quiz-'.Str::lower(Str::random(6)),
        'cover_media_id' => $coverId,
        'language' => 'uz',
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
    ]);
}

function sharedImageQuizQuestion(OnlineQuizSubject $subject, MediaAsset $asset, int $sort): OnlineQuizQuestion
{
    return OnlineQuizQuestion::query()->create([
        'subject_id' => $subject->getKey(),
        'image_media_id' => $asset->getKey(),
        'question_text' => 'QA question '.$sort,
        'option_a' => 'A',
        'option_b' => 'B',
        'option_c' => 'C',
        'option_d' => 'D',
        'correct_option' => 0,
        'time_limit_sec' => 20,
        'points' => 1000,
        'sort_order' => $sort,
    ]);
}

it('keeps an online-quiz picture while another question holds it and purges it with the last one', function (string $storage): void {
    $owner = User::factory()->create();
    $asset = sharedImageAsset($owner, $storage, 'online-quiz-question-image');
    $subject = sharedImageQuizSubject($owner);
    $first = sharedImageQuizQuestion($subject, $asset, 1);
    $second = sharedImageQuizQuestion($subject, $asset, 2);
    $quiz = app(OnlineQuizService::class);

    $quiz->deleteQuestion($subject, (int) $first->getKey());

    expectSharedImageKept($asset, [['online_quiz_questions', 'image_media_id', $second->getKey()]]);

    $quiz->deleteQuestion($subject->fresh(), (int) $second->getKey());

    expectSharedImagePurged($asset);
})->with('shared image storage');

it('keeps an online-quiz picture that a game question also holds', function (): void {
    $owner = User::factory()->create();
    $asset = sharedImageAsset($owner, 'local', 'online-quiz-question-image');
    [, , $items] = sharedImageSet($owner, GameContentService::GAME_TUG_OF_WAR, []);
    DB::table('content_items')->where('id', $items[0]->getKey())->update(['media_id' => $asset->getKey()]);
    $subject = sharedImageQuizSubject($owner);
    $question = sharedImageQuizQuestion($subject, $asset, 1);

    app(OnlineQuizService::class)->deleteQuestion($subject, (int) $question->getKey());

    expectSharedImageKept($asset, [['content_items', 'media_id', $items[0]->getKey()]]);
});

it('keeps a cover that a content set still shows when the online-quiz subject using it is deleted', function (): void {
    $owner = User::factory()->create();
    $asset = sharedImageAsset($owner, 'local', GameContentService::COVER_IMAGE_KIND);
    [$set] = sharedImageSet($owner, GameContentService::GAME_TUG_OF_WAR, []);
    DB::table('content_sets')->where('id', $set->getKey())->update(['cover_media_id' => $asset->getKey()]);
    $subject = sharedImageQuizSubject($owner, (int) $asset->getKey());

    app(OnlineQuizService::class)->deleteSubject($subject);

    expect(OnlineQuizSubject::query()->whereKey($subject->getKey())->exists())->toBeFalse();
    expectSharedImageKept($asset, [['content_sets', 'cover_media_id', $set->getKey()]]);
});

it('keeps a trashed set\'s picture in an orphan-prune apply run while an online quiz still holds it', function (): void {
    $owner = User::factory()->create();
    $shared = sharedImageAsset($owner, 'local', GameContentService::QUESTION_IMAGE_KIND);
    $trashedOnly = sharedImageAsset($owner, 'local', GameContentService::QUESTION_IMAGE_KIND);
    [$trashed, , $items] = sharedImageSet($owner, GameContentService::GAME_TUG_OF_WAR, [
        ['existing_media_uuid' => $shared->uuid],
        ['existing_media_uuid' => $trashedOnly->uuid],
    ]);
    $trashed->delete();
    DB::table('content_sets')->where('id', $trashed->getKey())->update(['deleted_at' => now()->subDays(40)]);
    $question = sharedImageQuizQuestion(sharedImageQuizSubject($owner), $shared, 1);

    $this->artisan('media:prune-orphans', ['--apply' => true])->assertSuccessful();

    expectSharedImageKept($shared, [
        ['content_items', 'media_id', $items[0]->getKey()],
        ['online_quiz_questions', 'image_media_id', $question->getKey()],
    ]);
    expect(MediaAsset::withTrashed()->whereKey($trashedOnly->getKey())->exists())->toBeFalse();
});

it('names every column that can hold a media asset as guarded or owned elsewhere', function (): void {
    $ownedElsewhere = [
        'blog_categories.image_media_id',
        'blog_posts.cover_image_media_id',
        'library_books.cover_media_id',
        'library_books.pdf_media_id',
        'profiles.avatar_media_id',
        'support_attachments.media_id',
    ];
    $guarded = collect(MediaAssetReferences::COLUMNS)
        ->map(fn (string $column, string $table): string => $table.'.'.$column)
        ->values()
        ->all();

    $found = [];
    $tables = collect(DB::select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%'"))
        ->pluck('name');

    foreach ($tables as $table) {
        foreach (DB::select('select * from pragma_foreign_key_list(?)', [$table]) as $foreignKey) {
            if ($foreignKey->table === 'media_assets') {
                $found[] = $table.'.'.$foreignKey->from;
            }
        }

        foreach (DB::select('select name from pragma_table_info(?)', [$table]) as $column) {
            if (preg_match('/(^|_)(media|asset|image|file|attachment|cover|thumbnail|avatar)_(id|uuid)$|(^|_)(media|asset)$/', (string) $column->name) === 1) {
                $found[] = $table.'.'.$column->name;
            }
        }
    }

    $found = array_values(array_unique($found));
    sort($found);
    $named = array_merge($guarded, $ownedElsewhere);
    sort($named);

    expect(array_intersect($guarded, $ownedElsewhere))->toBe([])
        ->and($found)->toBe($named);
});

/**
 * @return list<string>
 */
function sharedImageLockLog(callable $callback): array
{
    $connection = DB::connection();
    $originalGrammar = $connection->getQueryGrammar();
    $log = [];
    $recording = true;

    $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
    {
        protected function compileLock(Builder $query, $value): string
        {
            return match ($value) {
                true => '/* for update */',
                false => '/* shared */',
                default => '',
            };
        }
    });

    $record = function (string $entry) use (&$log, &$recording): void {
        if ($recording) {
            $log[] = $entry;
        }
    };

    Event::listen(TransactionBeginning::class, fn () => $record('BEGIN'));
    Event::listen(TransactionCommitted::class, fn () => $record('COMMIT'));
    Event::listen(TransactionRolledBack::class, fn () => $record('ROLLBACK'));
    Event::listen(RequestSending::class, function (RequestSending $event) use ($record): void {
        if ($event->request->method() === 'DELETE') {
            $record('CDN DELETE');
        }
    });
    DB::listen(fn (QueryExecuted $query) => $record($query->sql));

    try {
        $callback();
    } finally {
        $recording = false;
        $connection->setQueryGrammar($originalGrammar);
    }

    return $log;
}

/**
 * @param  list<string>  $log
 */
function sharedImageTransactionDepthAt(array $log, int $index): int
{
    $depth = 0;

    foreach (array_slice($log, 0, $index) as $entry) {
        $depth += match ($entry) {
            'BEGIN' => 1,
            'COMMIT', 'ROLLBACK' => -1,
            default => 0,
        };
    }

    return $depth;
}

it('locks the asset row first, re-checks under the lock, and deletes the file only after the row delete commits', function (): void {
    $owner = User::factory()->create();
    $asset = sharedImageAsset($owner, 'cdn');
    [$set, $payload] = sharedImageSet($owner, GameContentService::GAME_TUG_OF_WAR, [
        ['temp_image_uuid' => $asset->uuid],
        ['temp_image_uuid' => $asset->uuid],
    ]);

    foreach ([0, 1] as $index) {
        unset($payload['questions'][$index]['temp_image_uuid']);
        $payload['questions'][$index]['remove_image'] = true;
    }

    $log = sharedImageLockLog(fn () => sharedImageUpdate($owner, $set, $payload));

    $lock = collect($log)->search(fn (string $sql): bool => str_contains($sql, 'from "media_assets"')
        && str_contains($sql, '/* for update */'));
    $rowDelete = collect($log)->search(fn (string $sql): bool => str_starts_with($sql, 'delete from "media_assets"'));
    $commit = collect($log)->slice((int) $rowDelete + 1)->search(fn (string $entry): bool => $entry === 'COMMIT');
    $fileDelete = collect($log)->search(fn (string $entry): bool => $entry === 'CDN DELETE');
    $referenceReads = collect($log)
        ->slice((int) $lock + 1, (int) $rowDelete - (int) $lock - 1)
        ->filter(fn (string $sql): bool => str_contains($sql, 'select exists'))
        ->count();

    expect($lock)->not->toBeFalse()
        ->and($log[$lock - 1])->toBe('BEGIN')
        ->and($rowDelete)->toBeGreaterThan($lock)
        ->and($referenceReads)->toBe(count(MediaAssetReferences::COLUMNS))
        ->and($commit)->not->toBeFalse()
        ->and($fileDelete)->toBeGreaterThan($commit)
        ->and(collect($log)->filter(fn (string $entry): bool => $entry === 'CDN DELETE')->count())->toBe(1);
});

it('locks the asset row inside the save transaction that attaches it', function (string $path): void {
    $owner = User::factory()->create();
    $games = app(GameContentService::class);
    $quiz = app(OnlineQuizService::class);
    $quizQuestion = fn (array $media): array => [
        ...$media,
        'question_text' => 'QA question',
        'option_a' => 'A',
        'option_b' => 'B',
        'option_c' => 'C',
        'option_d' => 'D',
        'correct_option' => 0,
        'time_limit_sec' => 20,
        'points' => 1000,
    ];
    $quizSubject = fn (array $media): array => [
        ...$media,
        'name' => 'QA quiz renamed',
        'language' => 'uz',
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
    ];

    [$asset, $marker, $save] = match ($path) {
        'game question claim' => (function () use ($owner, $games): array {
            $asset = sharedImageAsset($owner, 'local');
            $payload = GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR);
            $payload['questions'][0]['temp_image_uuid'] = $asset->uuid;

            return [$asset, '/* for update */', fn () => $games->create($owner, $payload)];
        })(),
        'game existing image' => (function () use ($owner, $games): array {
            $asset = sharedImageAsset($owner, 'local', GameContentService::QUESTION_IMAGE_KIND);
            $payload = GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR);
            $payload['questions'][0]['existing_media_uuid'] = $asset->uuid;

            return [$asset, '/* shared */', fn () => $games->create($owner, $payload)];
        })(),
        'game cover claim' => (function () use ($owner, $games): array {
            $asset = sharedImageAsset($owner, 'local', GameContentService::TEMP_COVER_IMAGE_KIND);
            $payload = GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR, ['cover_media_uuid' => $asset->uuid]);

            return [$asset, '/* for update */', fn () => $games->create($owner, $payload)];
        })(),
        'game existing cover' => (function () use ($owner, $games): array {
            $asset = sharedImageAsset($owner, 'local', GameContentService::COVER_IMAGE_KIND);
            $payload = GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR, ['existing_cover_media_uuid' => $asset->uuid]);

            return [$asset, '/* shared */', fn () => $games->create($owner, $payload)];
        })(),
        'quiz question claim' => (function () use ($owner, $quiz, $quizQuestion): array {
            $asset = sharedImageAsset($owner, 'local');
            $subject = sharedImageQuizSubject($owner);

            return [$asset, '/* for update */', fn () => $quiz->saveQuestion($subject, $quizQuestion(['temp_image_uuid' => $asset->uuid]))];
        })(),
        'quiz existing image' => (function () use ($owner, $quiz, $quizQuestion): array {
            $asset = sharedImageAsset($owner, 'local', 'online-quiz-question-image');
            $subject = sharedImageQuizSubject($owner);

            return [$asset, '/* shared */', fn () => $quiz->saveQuestion($subject, $quizQuestion(['existing_media_uuid' => $asset->uuid]))];
        })(),
        'quiz cover claim' => (function () use ($owner, $quiz, $quizSubject): array {
            $asset = sharedImageAsset($owner, 'local', GameContentService::TEMP_COVER_IMAGE_KIND);
            $subject = sharedImageQuizSubject($owner);

            return [$asset, '/* for update */', fn () => $quiz->updateSubject($subject, OnlineQuizEdit::opened($subject, $quizSubject(['cover_media_uuid' => $asset->uuid])))];
        })(),
        'quiz existing cover' => (function () use ($owner, $quiz, $quizSubject): array {
            $asset = sharedImageAsset($owner, 'local', GameContentService::COVER_IMAGE_KIND);
            $subject = sharedImageQuizSubject($owner);

            return [$asset, '/* shared */', fn () => $quiz->updateSubject($subject, OnlineQuizEdit::opened($subject, $quizSubject(['existing_cover_media_uuid' => $asset->uuid])))];
        })(),
    };

    $log = sharedImageLockLog($save);
    $lookups = collect($log)->filter(fn (string $sql): bool => str_contains($sql, 'from "media_assets"')
        && str_contains($sql, '"uuid" = ?'));

    expect($lookups)->not->toBeEmpty();

    foreach ($lookups as $index => $sql) {
        expect($sql)->toContain($marker)
            ->and(sharedImageTransactionDepthAt($log, $index))->toBeGreaterThan(0);
    }

    expect(MediaAssetReferences::isReferenced((int) $asset->getKey()))->toBeTrue();
})->with([
    'game question claim',
    'game existing image',
    'game cover claim',
    'game existing cover',
    'quiz question claim',
    'quiz existing image',
    'quiz cover claim',
    'quiz existing cover',
]);

it('purges an orphan-prune apply run through the locked re-check', function (): void {
    $owner = User::factory()->create();
    $asset = sharedImageAsset($owner, 'local', GameContentService::QUESTION_IMAGE_KIND);
    [$trashed] = sharedImageSet($owner, GameContentService::GAME_TUG_OF_WAR, [
        ['existing_media_uuid' => $asset->uuid],
    ]);
    $trashed->delete();
    DB::table('content_sets')->where('id', $trashed->getKey())->update(['deleted_at' => now()->subDays(40)]);

    $log = sharedImageLockLog(fn () => Artisan::call('media:prune-orphans', ['--apply' => true]));

    $rowDelete = collect($log)->search(fn (string $sql): bool => str_starts_with($sql, 'delete from "media_assets"'));
    $lock = collect($log)->search(fn (string $sql): bool => str_contains($sql, 'from "media_assets"')
        && str_contains($sql, '/* for update */'));

    expect(MediaAsset::withTrashed()->whereKey($asset->getKey())->exists())->toBeFalse()
        ->and($lock)->not->toBeFalse()
        ->and($log[$lock - 1])->toBe('BEGIN')
        ->and($rowDelete)->toBeGreaterThan($lock)
        ->and(sharedImageTransactionDepthAt($log, (int) $rowDelete))->toBeGreaterThan(0);
});

it('defers a purge called inside an open transaction until it commits, so the re-check sees a holder added there', function (): void {
    $owner = User::factory()->create();
    $asset = sharedImageAsset($owner, 'local', 'online-quiz-question-image');
    $subject = sharedImageQuizSubject($owner);
    $fileDeletes = 0;
    $question = null;

    DB::transaction(function () use ($asset, $subject, &$fileDeletes, &$question): void {
        $purged = MediaAssetReferences::purge($asset, function () use (&$fileDeletes): void {
            $fileDeletes++;
        });

        expect($purged)->toBeFalse()
            ->and(MediaAsset::query()->whereKey($asset->getKey())->exists())->toBeTrue();

        $question = sharedImageQuizQuestion($subject, $asset, 1);
    });

    expect($fileDeletes)->toBe(0);
    expectSharedImageKept($asset, [['online_quiz_questions', 'image_media_id', $question->getKey()]]);
});

it('opens a deferred purge in its own transaction after the outer one commits and deletes the file last', function (): void {
    $owner = User::factory()->create();
    $asset = sharedImageAsset($owner, 'cdn');
    $baseLevel = DB::transactionLevel();
    $levels = [];
    $outerOpen = false;

    $log = sharedImageLockLog(function () use ($asset, &$levels, &$outerOpen): void {
        DB::listen(function (QueryExecuted $query) use (&$levels, &$outerOpen): void {
            if (str_contains($query->sql, '/* for update */')) {
                $levels[] = [$query->connection->transactionLevel(), $outerOpen];
            }
        });

        DB::transaction(function () use ($asset, &$outerOpen): void {
            $outerOpen = true;
            MediaAssetReferences::purge($asset, fn (MediaAsset $row) => app(MediaUploadService::class)->deleteAssetFile($row));
            expect(MediaAsset::query()->whereKey($asset->getKey())->exists())->toBeTrue();
            $outerOpen = false;
        });
    });

    $lock = collect($log)->search(fn (string $sql): bool => str_contains($sql, 'from "media_assets"')
        && str_contains($sql, '/* for update */'));
    $rowDelete = collect($log)->search(fn (string $sql): bool => str_starts_with($sql, 'delete from "media_assets"'));
    $purgeCommit = collect($log)->slice((int) $rowDelete + 1)->search(fn (string $entry): bool => $entry === 'COMMIT');
    $fileDelete = collect($log)->search(fn (string $entry): bool => $entry === 'CDN DELETE');

    expect($levels)->toBe([[$baseLevel + 1, false]])
        ->and($log[$lock - 1])->toBe('BEGIN')
        ->and($rowDelete)->toBeGreaterThan($lock)
        ->and($fileDelete)->toBeGreaterThan($purgeCommit);
    expectSharedImagePurged($asset);
});

it('leaves a claimed temp quiz image on the path its row names when the question save rolls back', function (): void {
    $owner = User::factory()->create();
    $asset = sharedImageAsset($owner, 'local');
    $subject = sharedImageQuizSubject($owner);
    $tempPath = $asset->path;
    OnlineQuizQuestion::saving(fn () => throw new RuntimeException('forced rollback'));

    expect(fn () => app(OnlineQuizService::class)->saveQuestion($subject, [
        'temp_image_uuid' => $asset->uuid,
        'question_text' => 'QA question',
        'option_a' => 'A',
        'option_b' => 'B',
        'correct_option' => 0,
        'time_limit_sec' => 20,
        'points' => 1000,
    ]))->toThrow(RuntimeException::class, 'forced rollback');

    $fresh = $asset->fresh();

    expect($fresh->kind)->toBe(GameContentService::TEMP_QUESTION_IMAGE_KIND)
        ->and($fresh->path)->toBe($tempPath);
    Storage::disk('local')->assertExists($tempPath);
});

it('moves a claimed temp quiz image to the quiz directory once the question save commits', function (): void {
    $owner = User::factory()->create();
    $asset = sharedImageAsset($owner, 'local');
    $subject = sharedImageQuizSubject($owner);
    $tempPath = $asset->path;

    $question = app(OnlineQuizService::class)->saveQuestion($subject, [
        'temp_image_uuid' => $asset->uuid,
        'question_text' => 'QA question',
        'option_a' => 'A',
        'option_b' => 'B',
        'correct_option' => 0,
        'time_limit_sec' => 20,
        'points' => 1000,
    ]);

    $fresh = $asset->fresh();

    expect((int) $question->image_media_id)->toBe((int) $asset->getKey())
        ->and($fresh->kind)->toBe('online-quiz-question-image')
        ->and($fresh->path)->toStartWith('games/online-quiz/questions/');
    Storage::disk('local')->assertExists($fresh->path);
    Storage::disk('local')->assertMissing($tempPath);
});

it('discards an uploaded quiz cover when the subject update rolls back', function (): void {
    config()->set('edugames.media.cdn.enabled', false);
    $owner = User::factory()->create();
    $subject = sharedImageQuizSubject($owner);
    $assetsBefore = MediaAsset::withTrashed()->count();
    OnlineQuizSubject::saving(fn () => throw new RuntimeException('forced rollback'));

    expect(fn () => app(OnlineQuizService::class)->updateSubject($subject, [
        'revision' => OnlineQuizEdit::revision($subject),
        'name' => 'QA quiz renamed',
        'language' => 'uz',
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'cover_image' => UploadedFile::fake()->image('cover.png', 640, 640),
    ]))->toThrow(RuntimeException::class, 'forced rollback');

    expect(MediaAsset::withTrashed()->count())->toBe($assetsBefore)
        ->and(Storage::disk('local')->allFiles('games/online-quiz/covers'))->toBe([]);
});

it('discards a game cover and question picture uploaded by a save that a purged claim refuses', function (): void {
    config()->set('edugames.media.cdn.enabled', false);
    $owner = User::factory()->create();
    $payload = GameSetFactory::payload(GameContentService::GAME_TICKETS);
    $payload['cover_image'] = UploadedFile::fake()->image('cover.png', 640, 640);
    $payload['questions'][1]['existing_media_uuid'] = (string) Str::uuid();
    $assetsBefore = MediaAsset::withTrashed()->count();

    expect(fn () => app(GameContentService::class)->create($owner, $payload, [
        ['image' => UploadedFile::fake()->image('question.png', 320, 320)],
    ]))->toThrow(ValidationException::class);

    expect(ContentSet::withTrashed()->count())->toBe(0)
        ->and(MediaAsset::withTrashed()->count())->toBe($assetsBefore)
        ->and(Storage::disk('local')->allFiles('content/covers'))->toBe([])
        ->and(Storage::disk('local')->allFiles('content/questions'))->toBe([]);
});

dataset('purged claim paths', function (): array {
    $game = fn (string $gameKey, callable $edit): callable => function (User $owner, string $uuid) use ($gameKey, $edit): mixed {
        $payload = $edit(GameSetFactory::payload($gameKey), $uuid);

        return app(GameContentService::class)->create($owner, $payload);
    };
    $quizQuestion = fn (string $field): callable => fn (User $owner, string $uuid): mixed => app(OnlineQuizService::class)->saveQuestion(sharedImageQuizSubject($owner), [
        $field => $uuid,
        'question_text' => 'QA question',
        'option_a' => 'A',
        'option_b' => 'B',
        'correct_option' => 0,
        'time_limit_sec' => 20,
        'points' => 1000,
    ]);
    $quizRows = fn (string $field, string $uuid): array => [
        ['question_text' => 'QA question 1', 'option_a' => 'A', 'option_b' => 'B', 'correct_option' => 0],
        ['question_text' => 'QA question 2', 'option_a' => 'A', 'option_b' => 'B', 'correct_option' => 0, $field => $uuid],
    ];
    $gone = fn (string $item): string => "The picture for “{$item}” is no longer available. Please upload it again.";
    $coverGone = 'The cover picture is no longer available. Please upload it again.';

    return [
        'set question temp' => ['questions.2.image', $gone('2. Test question'), 0, 0, $game(GameContentService::GAME_TUG_OF_WAR, function (array $p, string $uuid): array {
            $p['questions'][1] = ['type' => 'yes_no', 'prompt' => 'QA statement', 'correct_bool' => true];
            $p['questions'][2]['temp_image_uuid'] = $uuid;

            return $p;
        })],
        'set question existing' => ['questions.1.image', $gone('2. True / False'), 0, 0, $game(GameContentService::GAME_TRUE_FALSE, function (array $p, string $uuid): array {
            $p['questions'][1]['existing_media_uuid'] = $uuid;

            return $p;
        })],
        'jeopardy clue temp' => ['questions.4.image', $gone('Geografiya — 200'), 0, 0, $game(GameContentService::GAME_JEOPARDY, function (array $p, string $uuid): array {
            $p['questions'][4] = array_replace($p['questions'][4], ['content_type' => 'image', 'prompt' => '', 'temp_image_uuid' => $uuid]);

            return $p;
        })],
        'tickets question existing' => ['questions.6.image', $gone('Ticket #2 · Question 2'), 0, 0, $game(GameContentService::GAME_TICKETS, function (array $p, string $uuid): array {
            $p['questions'][6]['existing_media_uuid'] = $uuid;

            return $p;
        })],
        'match pair left temp' => ['questions.1.left_image', $gone('Pair 2'), 0, 0, $game(GameContentService::GAME_MATCH_PAIRS, function (array $p, string $uuid): array {
            $p['questions'][1] = array_replace($p['questions'][1], ['left_type' => 'image', 'left_text' => '', 'left_temp_image_uuid' => $uuid]);

            return $p;
        })],
        'match pair right existing' => ['questions.0.right_image', $gone('Pair 1'), 0, 0, $game(GameContentService::GAME_MATCH_PAIRS, function (array $p, string $uuid): array {
            $p['questions'][0] = array_replace($p['questions'][0], ['right_type' => 'image', 'right_text' => '', 'right_existing_media_uuid' => $uuid]);

            return $p;
        })],
        'grouping element temp' => ['questions.2.image', $gone('Element content 3'), 0, 0, $game(GameContentService::GAME_GROUPING, function (array $p, string $uuid): array {
            $p['questions'][2] = array_replace($p['questions'][2], ['type' => 'image', 'temp_image_uuid' => $uuid]);

            return $p;
        })],
        'grouping element existing' => ['questions.0.image', $gone('Element content 1'), 0, 0, $game(GameContentService::GAME_GROUPING, function (array $p, string $uuid): array {
            $p['questions'][0] = array_replace($p['questions'][0], ['type' => 'image', 'existing_media_uuid' => $uuid]);

            return $p;
        })],
        'grouping background temp' => ['groups.1', $gone('QA-GROUP-WILD'), 0, 0, $game(GameContentService::GAME_GROUPING, function (array $p, string $uuid): array {
            $p['groups'][1]['temp_background_uuid'] = $uuid;

            return $p;
        })],
        'grouping background existing, unnamed group' => ['groups.0', $gone('Group 1'), 0, 0, $game(GameContentService::GAME_GROUPING, function (array $p, string $uuid): array {
            $p['groups'][0] = array_replace($p['groups'][0], ['name' => '', 'existing_background_uuid' => $uuid]);

            return $p;
        })],
        'set cover temp' => ['cover_image', $coverGone, 0, 0, $game(GameContentService::GAME_TUG_OF_WAR, function (array $p, string $uuid): array {
            $p['cover_media_uuid'] = $uuid;

            return $p;
        })],
        'set cover existing' => ['cover_image', $coverGone, 0, 0, $game(GameContentService::GAME_TUG_OF_WAR, function (array $p, string $uuid): array {
            $p['existing_cover_media_uuid'] = $uuid;

            return $p;
        })],
        'set question temp on update' => ['questions.0.image', $gone('1. Test question'), 1, 0, function (User $owner, string $uuid): mixed {
            $games = app(GameContentService::class);
            $payload = GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR);
            $set = $games->create($owner, $payload);
            $payload['questions'][0]['temp_image_uuid'] = $uuid;

            return $games->update($owner, $set->fresh(), $payload, revision: null);
        }],
        'quiz question temp' => ['image', $gone('Question 1'), 0, 1, $quizQuestion('temp_image_uuid')],
        'quiz question existing' => ['image', $gone('Question 1'), 0, 1, $quizQuestion('existing_media_uuid')],
        'quiz question temp on an existing second question' => ['image', $gone('Question 2'), 0, 1, function (User $owner, string $uuid): mixed {
            $subject = sharedImageQuizSubject($owner);
            $quiz = app(OnlineQuizService::class);
            $row = ['question_text' => 'QA question', 'option_a' => 'A', 'option_b' => 'B', 'correct_option' => 0, 'time_limit_sec' => 20, 'points' => 1000];
            $quiz->saveQuestion($subject, $row);
            $second = $quiz->saveQuestion($subject, $row);

            return $quiz->saveQuestion($subject, [...$row, 'question_id' => $second->getKey(), 'temp_image_uuid' => $uuid]);
        }, 2],
        'quiz subject question temp' => ['questions.1.image', $gone('Question 2'), 0, 0, function (User $owner, string $uuid) use ($quizRows): mixed {
            return app(OnlineQuizService::class)->createSubject($owner, ['name' => 'QA quiz', 'questions' => $quizRows('temp_image_uuid', $uuid)]);
        }],
        'quiz subject question existing' => ['questions.1.image', $gone('Question 2'), 0, 1, function (User $owner, string $uuid) use ($quizRows): mixed {
            $subject = sharedImageQuizSubject($owner);

            return app(OnlineQuizService::class)->updateSubject($subject, OnlineQuizEdit::opened($subject, ['name' => 'QA quiz', 'questions' => $quizRows('existing_media_uuid', $uuid)]));
        }],
        'quiz cover temp' => ['cover_image', $coverGone, 0, 1, function (User $owner, string $uuid): mixed {
            $subject = sharedImageQuizSubject($owner);

            return app(OnlineQuizService::class)->updateSubject($subject, OnlineQuizEdit::opened($subject, ['name' => 'QA quiz', 'cover_media_uuid' => $uuid]));
        }],
        'quiz cover existing' => ['cover_image', $coverGone, 0, 0, function (User $owner, string $uuid): mixed {
            return app(OnlineQuizService::class)->createSubject($owner, ['name' => 'QA quiz', 'existing_cover_media_uuid' => $uuid]);
        }],
    ];
});

it('refuses a save whose claimed image was purged after validation, naming the item and the remedy', function (string $errorKey, string $message, int $setsCreatedFirst, int $subjectsCreatedFirst, callable $save, int $quizQuestionsCreatedFirst = 0): void {
    app()->setLocale('en');
    $owner = User::factory()->create();
    $purgedUuid = (string) Str::uuid();
    $setsBefore = ContentSet::withTrashed()->count();
    $subjectsBefore = OnlineQuizSubject::query()->count();
    $quizQuestionsBefore = OnlineQuizQuestion::query()->count();

    try {
        $save($owner, $purgedUuid);
        $this->fail('The save attached nothing and raised no validation error.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toBe([$errorKey => [$message]]);
    }

    expect(ContentSet::withTrashed()->count())->toBe($setsBefore + $setsCreatedFirst)
        ->and(OnlineQuizSubject::query()->count())->toBe($subjectsBefore + $subjectsCreatedFirst)
        ->and(OnlineQuizQuestion::query()->count())->toBe($quizQuestionsBefore + $quizQuestionsCreatedFirst)
        ->and(ContentItem::query()->whereNotNull('media_id')->count())->toBe(0);
})->with('purged claim paths');

it('still drops a foreign asset silently, because only a purged identifier is refused', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $foreign = sharedImageAsset($stranger, 'local');
    $payload = GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR);
    $payload['questions'][0]['temp_image_uuid'] = $foreign->uuid;

    $set = app(GameContentService::class)->create($owner, $payload);

    expect($set->items()->orderBy('sort_order')->first()->media_id)->toBeNull()
        ->and($foreign->fresh()->kind)->toBe(GameContentService::TEMP_QUESTION_IMAGE_KIND);
});

it('re-reads a missing claim under a lock before refusing, so an earlier read of the save cannot hide the purge', function (): void {
    $owner = User::factory()->create();
    $payload = GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR);
    $payload['questions'][0]['temp_image_uuid'] = (string) Str::uuid();
    $refused = false;

    $log = sharedImageLockLog(function () use ($owner, $payload, &$refused): void {
        try {
            app(GameContentService::class)->create($owner, $payload);
        } catch (ValidationException) {
            $refused = true;
        }
    });

    $claim = collect($log)->search(fn (string $sql): bool => str_contains($sql, 'from "media_assets"')
        && str_contains($sql, '"user_id"')
        && str_contains($sql, '/* for update */'));
    $check = collect($log)->slice((int) $claim + 1)->first(fn (string $sql): bool => str_contains($sql, 'from "media_assets"'));

    expect($refused)->toBeTrue()
        ->and($claim)->not->toBeFalse()
        ->and($check)->not->toBeNull()
        ->and($check)->not->toContain('"user_id"')
        ->and($check)->toContain('/* shared */');
});

it('words the purged-image refusal in every locale', function (string $locale, string $expected, string $expectedCover): void {
    app()->setLocale($locale);
    $owner = User::factory()->create();
    $payload = GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR);
    $payload['questions'][2]['temp_image_uuid'] = (string) Str::uuid();

    try {
        app(GameContentService::class)->create($owner, $payload);
        $this->fail('No validation error was raised.');
    } catch (ValidationException $exception) {
        expect($exception->errors()['questions.2.image'][0])->toBe($expected);
    }

    expect(MediaAssetReferences::gone('cover_image')->errors()['cover_image'][0])->toBe($expectedCover);
})->with([
    'en' => ['en', 'The picture for “3. Test question” is no longer available. Please upload it again.', 'The cover picture is no longer available. Please upload it again.'],
    'uz' => ['uz', '«3. Test savol» rasmi endi mavjud emas. Rasmni qaytadan yuklang.', 'Muqova rasmi endi mavjud emas. Rasmni qaytadan yuklang.'],
    'ru' => ['ru', 'Изображение для «3. Тестовый вопрос» больше недоступно. Загрузите его заново.', 'Изображение обложки больше недоступно. Загрузите его заново.'],
    'de' => ['de', 'Das Bild zu „3. Testfrage“ ist nicht mehr verfügbar. Bitte laden Sie es erneut hoch.', 'Das Titelbild ist nicht mehr verfügbar. Bitte laden Sie es erneut hoch.'],
    'es' => ['es', 'La imagen de «3. Pregunta de test» ya no está disponible. Vuelve a subirla.', 'La imagen de portada ya no está disponible. Vuelve a subirla.'],
]);

function sharedImagePurgeAfterValidation(string $requestClass, MediaAsset $asset): void
{
    app()->afterResolving($requestClass, function () use ($asset): void {
        DB::table('media_assets')->where('id', $asset->getKey())->delete();
    });
}

it('answers a refused set save over HTTP with the item error and gives the quota back', function (): void {
    $this->seed(PlansSeeder::class);
    config()->set('plans.game_set_enforced', true);
    config()->set('edugames.media.cdn.enabled', false);
    app()->setLocale('en');
    $owner = User::factory()->create();
    $asset = sharedImageAsset($owner, 'local');
    $payload = GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR);
    $payload['questions'][2]['temp_image_uuid'] = $asset->uuid;
    sharedImagePurgeAfterValidation(StoreGameContentSetRequest::class, $asset);

    $this->actingAs($owner)
        ->from('/en/games/create')
        ->post('/en/games', $payload)
        ->assertRedirect('/en/games/create')
        ->assertSessionHasErrors(['questions.2.image' => 'The picture for “3. Test question” is no longer available. Please upload it again.']);

    $this->actingAs($owner)
        ->get('/en/games/create')
        ->assertOk()
        ->assertViewHas('initialQuestions', fn (array $questions): bool => $questions[2]['imageError'] === 'The picture for “3. Test question” is no longer available. Please upload it again.'
            && $questions[2]['temp_image_uuid'] === ''
            && $questions[1]['imageError'] === '');

    expect(ContentSet::withTrashed()->where('owner_id', $owner->getKey())->count())->toBe(0)
        ->and((int) FeatureUsage::query()->where('user_id', $owner->getKey())->where('feature_key', 'game_set')->sum('used_count'))->toBe(0);
});

it('answers a refused online-quiz save over HTTP with the item error and gives the quota back', function (): void {
    $this->seed(PlansSeeder::class);
    config()->set('plans.game_set_enforced', true);
    config()->set('edugames.media.cdn.enabled', false);
    app()->setLocale('en');
    $owner = User::factory()->create();
    $asset = sharedImageAsset($owner, 'local');
    sharedImagePurgeAfterValidation(OnlineQuizStoreSubjectRequest::class, $asset);
    $row = fn (int $number, array $extra = []): array => [
        'question_text' => 'QA question '.$number,
        'option_a' => 'A',
        'option_b' => 'B',
        'correct_option' => 0,
        'time_limit_sec' => 20,
        'points' => 1000,
        ...$extra,
    ];

    $this->actingAs($owner)
        ->from('/en/games/online-quiz/subjects/create')
        ->post('/en/games/online-quiz/subjects', [
            'name' => 'QA quiz',
            'language' => 'en',
            'visibility' => GameContentService::VISIBILITY_PRIVATE,
            'grade_id' => EducationGrade::query()->value('id'),
            'grade_ids' => [EducationGrade::query()->value('id')],
            'subject_id' => 'other',
            'questions' => [$row(1), $row(2, [
                'temp_image_uuid' => $asset->uuid,
                'imagePreviewUrl' => '/en/images/'.$asset->uuid,
                'imageName' => 'qa-gone-picture.webp',
            ])],
        ])
        ->assertRedirect('/en/games/online-quiz/subjects/create')
        ->assertSessionHasErrors(['questions.1.image' => 'The picture for “Question 2” is no longer available. Please upload it again.']);

    app(FreeSubscriptionService::class)->ensure($owner);
    $html = $this->actingAs($owner)->get('/en/games/online-quiz/create')->assertOk()->getContent();

    expect($html)->toContain('QA question 2')
        ->and($html)->not->toContain($asset->uuid)
        ->and($html)->not->toContain('qa-gone-picture.webp');

    expect(OnlineQuizSubject::query()->where('user_id', $owner->getKey())->count())->toBe(0)
        ->and((int) FeatureUsage::query()->where('user_id', $owner->getKey())->where('feature_key', 'game_set')->sum('used_count'))->toBe(0);
});
