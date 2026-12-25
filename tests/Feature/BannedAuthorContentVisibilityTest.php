<?php

use App\Jobs\RefreshAuthorSearchDocumentsJob;
use App\Jobs\RefreshSearchDocumentJob;
use App\Models\ContentItem;
use App\Models\ContentSet;
use App\Models\MediaAsset;
use App\Models\OnlineQuizQuestion;
use App\Models\OnlineQuizSubject;
use App\Models\ReadingPassage;
use App\Models\ReadingProbe;
use App\Models\SavedItem;
use App\Models\SearchDocument;
use App\Models\User;
use App\Services\Auth\AdminUserManagementService;
use App\Services\Games\GameContentService;
use App\Services\Games\OnlineQuizService;
use App\Services\Home\HomeCardPools;
use App\Services\Materials\SavedMaterialService;
use App\Support\BannedAccounts;
use Database\Seeders\EducationSeeder;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    $this->seed(PlansSeeder::class);
    $this->withHeaders(trustedBrowserContextHeaders());
    Storage::fake('local');
    Cache::flush();
});

function authorBan(User $author, bool $banned): void
{
    User::withTrashed()->findOrFail($author->getKey())->forceFill(['is_ban' => $banned])->save();
}

function authorBrowser(?User $viewer = null): void
{
    app('auth')->forgetGuards();
    test()->flushSession();

    if ($viewer !== null) {
        test()->actingAs($viewer);
    }
}

function authorTrueFalseSet(User $author, string $title, string $visibility = 'public'): ContentSet
{
    $set = GameSetFactory::create($author, GameContentService::GAME_TRUE_FALSE, [
        'title' => $title,
        'visibility' => $visibility,
    ]);
    authorBrowser();

    return $set;
}

function authorImage(User $author, string $kind): MediaAsset
{
    Storage::disk('local')->put('author/picture.webp', 'img');

    return MediaAsset::query()->create([
        'user_id' => $author->getKey(),
        'uuid' => (string) Str::uuid(),
        'disk' => 'local',
        'path' => 'author/picture.webp',
        'original_name' => 'picture.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => $kind,
    ]);
}

function authorSetWithImages(User $author, string $title): ContentSet
{
    $set = authorTrueFalseSet($author, $title);
    $set->forceFill(['cover_media_id' => authorImage($author, GameContentService::COVER_IMAGE_KIND)->getKey()])->save();
    ContentItem::query()->where('set_id', $set->getKey())->orderBy('id')->firstOrFail()
        ->forceFill(['media_id' => authorImage($author, GameContentService::QUESTION_IMAGE_KIND)->getKey()])->save();

    return $set;
}

function authorMaterial(User $author, string $title, string $visibility = 'public'): SavedItem
{
    return SavedItem::query()->create([
        'user_id' => $author->getKey(),
        'item_type' => 'crossword',
        'visibility' => $visibility,
        'status' => 'published',
        'title' => $title,
        'payload' => ['version' => 3, 'data' => ['grid' => ['width' => 1, 'height' => 1, 'cells' => [['A']], 'words' => []], 'metadata' => ['topic' => 'Cars']]],
        'metadata' => ['topic' => 'Cars'],
    ]);
}

function authorPassage(?User $author, string $title): ReadingPassage
{
    return ReadingPassage::query()->create([
        'public_id' => (string) Str::uuid(),
        'user_id' => $author?->getKey(),
        'title' => $title,
        'language' => 'uz',
        'body' => 'Bir kuni kichkina quyon ormonga chiqdi',
        'word_count' => 6,
        'visibility' => 'public',
        'source' => 'manual',
        'cover_media_id' => $author === null ? null : authorImage($author, 'reading-passage-cover')->getKey(),
    ]);
}

function authorQuiz(User $author, string $title): OnlineQuizSubject
{
    $quiz = OnlineQuizSubject::query()->create([
        'user_id' => $author->getKey(),
        'name' => $title,
        'slug' => Str::slug($title),
        'language' => 'uz',
        'visibility' => 'public',
        'config' => ['grade_ids' => [], 'subject_selection' => 'other'],
        'cover_media_id' => authorImage($author, GameContentService::COVER_IMAGE_KIND)->getKey(),
        'is_active' => true,
    ]);

    OnlineQuizQuestion::query()->create([
        'subject_id' => $quiz->getKey(),
        'question_text' => 'Savol',
        'option_a' => 'A',
        'option_b' => 'B',
        'option_c' => 'C',
        'option_d' => 'D',
        'correct_option' => 'a',
        'image_media_id' => authorImage($author, 'online-quiz-question-image')->getKey(),
        'sort_order' => 1,
    ]);

    return $quiz;
}

function authorOfficialSet(User $author, string $title): ContentSet
{
    $source = (string) config('home.cards.pools.true_false_math.sources.uz.0');

    return ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $author->getKey(),
        'type' => GameContentService::SET_TYPE,
        'title' => $title,
        'language' => 'uz',
        'visibility' => 'public',
        'status' => 'published',
        'config' => ['game_key' => 'true_false', 'supported_games' => ['true_false'], 'official_source' => $source],
        'items_count' => 20,
    ]);
}

function authorImageStatus(int $assetId): bool
{
    return test()->get('/uz/images/'.MediaAsset::query()->findOrFail($assetId)->uuid)->getStatusCode() === 200;
}

function authorTokenImage(ContentSet $set): TestResponse
{
    return test()->get(URL::signedRoute('games.question-image', ['locale' => 'uz', 'token' => Crypt::encryptString(json_encode([
        'media' => (int) ContentItem::query()->where('set_id', $set->getKey())->whereNotNull('media_id')->value('media_id'),
        'kind' => GameContentService::QUESTION_IMAGE_KIND,
        'set' => $set->uuid,
    ]))], absolute: false));
}

dataset('public paths', [
    'game hub list' => ['authorTrueFalseSet', false, fn (ContentSet $set): bool => str_contains(
        (string) $this->get('/uz/games/true-false')->assertOk()->getContent(), $set->uuid)],
    'set page' => ['authorTrueFalseSet', false, fn (ContentSet $set): bool => $this->get('/uz/games/'.$set->uuid)->getStatusCode() === 200],
    'play page' => ['authorTrueFalseSet', false, fn (ContentSet $set): bool => $this->get('/uz/games/true-false/'.$set->uuid)->getStatusCode() === 200],
    'play token api' => ['authorTrueFalseSet', false, fn (ContentSet $set): bool => $this->getJson('/api/v1/games/'.$set->uuid.'/play-token?game=true_false')->getStatusCode() === 200],
    'set cover image' => ['authorSetWithImages', false, fn (ContentSet $set): bool => $this->get('/uz/games/'.$set->uuid.'/cover-image')->getStatusCode() === 200],
    'set cover by media address' => ['authorSetWithImages', false, fn (ContentSet $set): bool => authorImageStatus((int) $set->cover_media_id)],
    'set question image' => ['authorSetWithImages', false, fn (ContentSet $set): bool => authorImageStatus(
        (int) ContentItem::query()->where('set_id', $set->getKey())->whereNotNull('media_id')->value('media_id'))],
    'set question image by token' => ['authorSetWithImages', false, fn (ContentSet $set): bool => authorTokenImage($set)->getStatusCode() === 200],
    'sitemap' => ['authorTrueFalseSet', false, fn (ContentSet $set): bool => str_contains((string) $this->get('/sitemap.xml')->assertOk()->getContent(), $set->uuid)],
    'search api' => ['authorTrueFalseSet', false, function (ContentSet $set): bool {
        $this->travel(31)->seconds();

        return str_contains((string) $this->getJson('/api/search?locale=uz&q='.urlencode($set->title))->assertOk()->getContent(), $set->uuid);
    }],
    'home page cards' => ['authorOfficialSet', false, function (ContentSet $set): bool {
        config()->set('edugames.official_sets.owner_id', $set->owner_id);

        return in_array($set->uuid, app(HomeCardPools::class)->offered('true_false_math', 'uz'), true);
    }],
    'materials feed' => ['authorMaterial', false, fn (SavedItem $item): bool => str_contains((string) $this->get('/uz/materials/public')->assertOk()->getContent(), $item->title)],
    'material page' => ['authorMaterial', false, fn (SavedItem $item): bool => $this->get('/uz/materials/public/'.$item->uuid)->getStatusCode() === 200],
    'material share link' => ['authorMaterial', false, function (SavedItem $item): bool {
        $url = $this->shareUrl ??= app(SavedMaterialService::class)->shareLink($item->user()->withTrashed()->firstOrFail(), $item, 'uz')['url'];

        return $this->get($url)->getStatusCode() === 200;
    }],
    'material search' => ['authorMaterial', false, function (SavedItem $item): bool {
        $this->travel(31)->seconds();

        return str_contains((string) $this->getJson('/api/search?locale=uz&q='.urlencode($item->title))->assertOk()->getContent(), $item->uuid);
    }],
    'reading hub list' => ['authorPassage', false, fn (ReadingPassage $passage): bool => str_contains((string) $this->get('/uz/games/speed-reading')->assertOk()->getContent(), $passage->public_id)],
    'reading page' => ['authorPassage', false, fn (ReadingPassage $passage): bool => $this->get('/uz/games/speed-reading/'.$passage->public_id)->getStatusCode() === 200],
    'reading cover' => ['authorPassage', false, fn (ReadingPassage $passage): bool => $this->get('/uz/games/speed-reading/'.$passage->public_id.'/cover-image')->getStatusCode() === 200],
    'reading start' => ['authorPassage', false, fn (ReadingPassage $passage): bool => $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start')->getStatusCode() === 200],
    'quiz hub list' => ['authorQuiz', true, fn (OnlineQuizSubject $quiz): bool => str_contains((string) $this->get('/uz/games/online-quiz')->assertOk()->getContent(), $quiz->name)],
    'quiz picker' => ['authorQuiz', true, fn (OnlineQuizSubject $quiz): bool => in_array(
        (int) $quiz->getKey(), array_column($this->getJson('/api/online-quiz/subjects')->assertOk()->json('data'), 'id'), true)],
    'quiz picker search' => ['authorQuiz', true, fn (OnlineQuizSubject $quiz): bool => in_array(
        (int) $quiz->getKey(), array_column($this->getJson('/api/online-quiz/subjects?q='.urlencode($quiz->name))->assertOk()->json('data'), 'id'), true)],
    'quiz question image' => ['authorQuiz', false, fn (OnlineQuizSubject $quiz): bool => authorImageStatus(
        (int) OnlineQuizQuestion::query()->where('subject_id', $quiz->getKey())->value('image_media_id'))],
    'quiz cover image' => ['authorQuiz', false, fn (OnlineQuizSubject $quiz): bool => authorImageStatus((int) $quiz->cover_media_id)],
]);

it('hides public content while its author is banned and shows it again afterwards', function (string $build, bool $signedIn, Closure $reachable): void {
    $author = User::factory()->create();
    $content = $build($author, 'Ochiq darslik');
    $savedAt = $content->fresh()->updated_at;
    $viewer = $signedIn ? User::factory()->create() : null;

    authorBrowser($viewer);
    expect($reachable->call($this, $content))->toBeTrue('before the ban');

    authorBan($author, true);
    authorBrowser($viewer);
    expect($reachable->call($this, $content))->toBeFalse('during the ban');

    authorBan($author, false);
    authorBrowser($viewer);
    expect($reachable->call($this, $content))->toBeTrue('after the ban');

    $stored = $content->fresh();
    expect($stored->visibility)->toBe('public')
        ->and($stored->updated_at->equalTo($savedAt))->toBeTrue();
})->with('public paths');

it('keeps the content of ordinary and self-closed accounts public while another account is banned', function (string $build, bool $signedIn, Closure $reachable): void {
    authorBan(User::factory()->create(), true);
    $viewer = $signedIn ? User::factory()->create() : null;

    $author = User::factory()->create();
    $content = $build($author, 'Ochiq darslik');

    authorBrowser($viewer);
    expect($reachable->call($this, $content))->toBeTrue('ordinary author');

    $author->forceFill(['self_erased_at' => now()])->save();
    $author->delete();
    authorBrowser($viewer);
    expect($reachable->call($this, $content))->toBeTrue('self-closed author');
})->with('public paths');

it('keeps an ownerless passage public while an account is banned', function (): void {
    authorBan(User::factory()->create(), true);
    $passage = authorPassage(null, 'Egasiz matn');

    $this->get('/uz/games/speed-reading')->assertOk()->assertSee($passage->public_id, false);
    $this->get('/uz/games/speed-reading/'.$passage->public_id)->assertOk();
});

it('does not bring the content back when a banned account is deleted', function (): void {
    $author = User::factory()->create();
    $set = authorTrueFalseSet($author, 'Ochiq toplam');
    authorBan($author, true);
    $author->delete();
    app()->forgetScopedInstances();
    Cache::flush();

    $this->get('/uz/games/'.$set->uuid)->assertForbidden();
});

it('answers for a banned author exactly as for an unpublished set', function (): void {
    $author = User::factory()->create();
    $public = authorTrueFalseSet($author, 'Ochiq toplam');
    $private = authorTrueFalseSet(User::factory()->create(), 'Yopiq toplam', 'private');
    authorBan($author, true);

    foreach ([$public, $private] as $set) {
        authorBrowser();
        $this->get('/uz/games/'.$set->uuid)->assertForbidden()->assertViewIs('pages.games.unpublished-set');
        $this->getJson('/uz/games/'.$set->uuid)->assertForbidden();
    }
});

it('never publishes a private set by lifting a ban', function (): void {
    $author = User::factory()->create();
    $private = authorTrueFalseSet($author, 'Yopiq toplam', 'private');

    authorBan($author, true);
    authorBan($author, false);
    authorBrowser();

    $this->get('/uz/games/true-false')->assertOk()->assertDontSee($private->uuid, false);
    $this->get('/uz/games/'.$private->uuid)->assertForbidden();
    expect(SearchDocument::query()->where('searchable_type', 'content_set')->where('searchable_id', $private->getKey())->value('visibility'))->toBe('owner');
});

it('lets staff open the set of a banned author without a shared cache keeping its picture', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $author = User::factory()->create();
    $set = authorSetWithImages($author, 'Ochiq toplam');
    $imageId = (int) ContentItem::query()->where('set_id', $set->getKey())->whereNotNull('media_id')->value('media_id');
    authorBan($author, true);
    authorBrowser(User::factory()->admin()->create());

    $this->get('/uz/games/'.$set->uuid)->assertOk();

    foreach ([$imageId, (int) $set->cover_media_id] as $assetId) {
        $this->get('/uz/images/'.MediaAsset::query()->findOrFail($assetId)->uuid)
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=3600, private');
    }

    $this->get('/uz/games/'.$set->uuid.'/cover-image')->assertOk()->assertHeader('Cache-Control', 'max-age=3600, private');
    authorTokenImage($set)->assertOk()->assertHeader('Cache-Control', 'max-age=3600, private');
});

it('lets only content staff open the material of a banned author', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $author = User::factory()->create();
    $public = authorMaterial($author, 'Ochiq material');
    $private = authorMaterial($author, 'Yopiq material', 'private');
    $ordinary = authorMaterial(User::factory()->create(), 'Boshqa material', 'private');
    authorBan($author, true);

    authorBrowser(User::factory()->admin()->create());
    $this->get('/uz/materials/public/'.$public->uuid)->assertOk();
    $this->get('/uz/materials/public/'.$private->uuid)->assertNotFound();
    $this->get('/uz/materials/public/'.$ordinary->uuid)->assertNotFound();

    authorBrowser(User::factory()->create());
    $this->get('/uz/materials/public/'.$public->uuid)->assertNotFound();
});

it('lets a game already open in the browser finish after its author is banned', function (): void {
    $author = User::factory()->create();
    $set = authorSetWithImages($author, 'Ochiq toplam');
    $items = ContentItem::query()->where('set_id', $set->getKey())->orderBy('id')->pluck('id')->all();
    $image = MediaAsset::query()->findOrFail(ContentItem::query()->where('set_id', $set->getKey())->whereNotNull('media_id')->value('media_id'));
    $check = fn (int $item) => $this->postJson('/uz/games/true-false/'.$set->uuid.'/check', ['question_id' => $items[$item], 'answer' => true]);

    $this->get('/uz/games/true-false/'.$set->uuid)->assertOk();
    authorBan($author, true);

    $check(0)->assertOk();
    $this->get('/uz/images/'.$image->uuid)->assertOk()->assertHeader('Cache-Control', 'max-age=3600, private');
    authorTokenImage($set)->assertOk();
    $this->get('/uz/games/true-false/'.$set->uuid)->assertForbidden();

    $this->travel(90)->minutes();
    $check(1)->assertOk();
    $this->travel(31)->minutes();
    $check(1)->assertForbidden();

    $this->travelBack();
    authorBrowser();
    $check(2)->assertForbidden();
    $this->get('/uz/images/'.$image->uuid)->assertNotFound();
});

it('does not reopen an unpublished or deleted set for a browser that had it open', function (): void {
    $author = User::factory()->create();
    $set = authorSetWithImages($author, 'Ochiq toplam');
    $item = (int) ContentItem::query()->where('set_id', $set->getKey())->value('id');
    $image = MediaAsset::query()->findOrFail(ContentItem::query()->where('set_id', $set->getKey())->whereNotNull('media_id')->value('media_id'));

    $this->get('/uz/games/true-false/'.$set->uuid)->assertOk();
    authorBan($author, true);
    $this->get('/uz/images/'.$image->uuid)->assertOk();

    $set->delete();
    $this->get('/uz/images/'.$image->uuid)->assertNotFound();

    $set->restore();
    $set->forceFill(['status' => 'draft'])->save();
    $this->postJson('/uz/games/true-false/'.$set->uuid.'/check', ['question_id' => $item, 'answer' => true])->assertForbidden();
});

it('does not reopen a set its author made private for a browser that had it open', function (): void {
    $author = User::factory()->create();
    $set = authorTrueFalseSet($author, 'Ochiq toplam');
    $item = (int) ContentItem::query()->where('set_id', $set->getKey())->value('id');
    $check = fn () => $this->postJson('/uz/games/true-false/'.$set->uuid.'/check', ['question_id' => $item, 'answer' => true]);

    $this->get('/uz/games/true-false/'.$set->uuid)->assertOk();
    $set->forceFill(['visibility' => 'private'])->save();
    $check()->assertForbidden();

    authorBan($author, true);
    $check()->assertForbidden();
});

it('dates the public lists in the sitemap by the content visitors can open', function (): void {
    $author = User::factory()->create();
    authorTrueFalseSet($author, 'Ochiq toplam')->forceFill(['updated_at' => '2031-05-06 10:00:00'])->save();
    authorMaterial($author, 'Ochiq material')->forceFill(['updated_at' => '2032-07-08 10:00:00'])->save();
    $lists = fn (): array => array_map(
        fn (string $path): ?string => preg_match(
            '#<loc>[^<]*/uz'.preg_quote($path).'</loc>\s*<lastmod>([^<]{10})#',
            (string) $this->get('/sitemap.xml')->assertOk()->getContent(),
            $match,
        ) === 1 ? $match[1] : null,
        ['/games/true-false', '/materials/public'],
    );

    expect($lists())->toBe(['2031-05-06', '2032-07-08']);

    authorBan($author, true);
    expect($lists())->toBe([null, null]);
});

it('lets a class already reading a passage go on after its author is banned', function (): void {
    $author = User::factory()->create();
    $passage = authorPassage($author, 'Quyon');
    $base = '/uz/games/speed-reading/'.$passage->public_id;
    $marks = [['index' => 0, 'state' => 'correct'], ['index' => 1, 'state' => 'correct']];
    authorBrowser(User::factory()->create());

    $this->get($base)->assertOk();
    authorBan($author, true);

    $token = (string) $this->postJson($base.'/start')->assertOk()->json('data.play_token');
    $this->postJson($base.'/clock', ['play_token' => $token, 'event' => 'begin'])->assertNoContent();
    $this->travel(20)->seconds();
    $this->postJson($base.'/probes', ['play_token' => $token, 'marks' => $marks])->assertOk();
    $probe = ReadingProbe::query()->sole();
    $this->patchJson($base.'/probes/'.$probe->public_id, ['marks' => $marks])->assertOk();
    $this->get($base)->assertNotFound();

    authorBrowser();
    $this->postJson($base.'/start')->assertNotFound();
});

it('refuses the online game its sets when the host account is banned', function (): void {
    config()->set('edugames.game_online.internal_secret', 'test-online-internal-secret');
    $author = User::factory()->create();
    $set = GameSetFactory::create($author, GameContentService::GAME_TUG_OF_WAR, ['visibility' => 'public']);
    authorBrowser();
    $headers = ['X-Game-Online-Secret' => 'test-online-internal-secret'];
    $paths = [
        '/api/game-online/content-sets/'.$set->getKey().'?public_room=1&user_id='.$author->getKey(),
        '/api/game-online/catalog?public_room=1&user_id='.$author->getKey(),
    ];

    foreach ($paths as $path) {
        $this->getJson($path, $headers)->assertOk();
    }

    authorBan($author, true);

    foreach ($paths as $path) {
        $this->getJson($path, $headers)->assertNotFound();
    }

    authorBan($author, false);

    foreach ($paths as $path) {
        $this->getJson($path, $headers)->assertOk();
    }
});

it('refreshes the search rows of the author from the queue when staff ban and unban', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $staff = User::factory()->admin()->create();
    $author = User::factory()->create();
    $set = authorTrueFalseSet($author, 'Ochiq toplam');
    $material = authorMaterial($author, 'Ochiq material');
    $other = authorMaterial(User::factory()->create(), 'Boshqa material');
    $row = fn (string $type, int $id): ?string => SearchDocument::query()->where('searchable_type', $type)->where('searchable_id', $id)->value('visibility');

    app(AdminUserManagementService::class)->setBanState($staff, $author, true);

    expect($row('content_set', (int) $set->getKey()))->toBe('owner')
        ->and($row('saved_item', (int) $material->getKey()))->toBe('owner')
        ->and($row('saved_item', (int) $other->getKey()))->toBe('public');

    app(AdminUserManagementService::class)->setBanState($staff, $author->fresh(), false);

    expect($row('content_set', (int) $set->getKey()))->toBe('public')
        ->and($row('saved_item', (int) $material->getKey()))->toBe('public');

    Queue::fake();
    app(AdminUserManagementService::class)->setBanState($staff, $author->fresh(), true);

    $searchJobs = collect(Queue::pushedJobs())->filter(fn (array $jobs, string $class): bool => str_contains($class, 'SearchDocument'))->flatten(1);
    expect($searchJobs)->toHaveCount(1)
        ->and($row('content_set', (int) $set->getKey()))->toBe('public');
});

it('reads the hub with the same number of queries however many sets it lists', function (): void {
    config()->set('games.hub_per_page', 50);
    foreach (range(1, 3) as $ignored) {
        authorBan(User::factory()->create(), true);
    }

    $make = function (int $count): void {
        foreach (range(1, $count) as $number) {
            authorOfficialSet(User::factory()->create(), 'Toplam '.$number);
        }
    };
    $queries = function (): int {
        Cache::flush();
        app()->forgetScopedInstances();
        authorBrowser();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get('/uz/games/true-false')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $make(2);
    $queries();
    $few = $queries();
    $make(12);

    expect($queries())->toBe($few);
});

it('adds nothing to the public query while nobody is banned', function (): void {
    expect(ContentSet::query()->publiclyVisible()->toSql())
        ->toBe('select * from "content_sets" where "content_sets"."visibility" = ? and "content_sets"."deleted_at" is null');
});

it('keeps the banned accounts in the cache between requests', function (): void {
    $banned = User::factory()->create();
    authorBan($banned, true);
    $reads = function (): int {
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(BannedAccounts::class)->ids();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    expect($reads())->toBe(1)
        ->and($reads())->toBe(0)
        ->and(app(BannedAccounts::class)->ids())->toBe([$banned->getKey()]);

    $this->travel(61)->seconds();
    expect($reads())->toBe(1);
});

it('reads the banned accounts from the database when the cache is unavailable', function (): void {
    $banned = User::factory()->create();
    authorBan($banned, true);
    app()->forgetScopedInstances();
    Cache::shouldReceive('remember')->andThrow(new RuntimeException('cache is down'));

    expect(app(BannedAccounts::class)->ids())->toBe([$banned->getKey()]);
});

it('bans an account while the cache is unavailable', function (): void {
    $author = User::factory()->create();
    Queue::fake();
    Cache::shouldReceive('forget')->with('accounts:banned-ids')->once()->andThrow(new RuntimeException('cache is down'));

    authorBan($author, true);

    expect($author->fresh()->isBanned())->toBeTrue();
    Queue::assertPushed(RefreshAuthorSearchDocumentsJob::class, 1);
});

it('leaves the cache keys of public pages unchanged while nobody is banned', function (): void {
    expect(app(BannedAccounts::class)->cacheSuffix())->toBe('');
});

it('queues only the public content of the author for the search refresh', function (): void {
    $author = User::factory()->create();
    $set = authorTrueFalseSet($author, 'Ochiq toplam');
    $material = authorMaterial($author, 'Ochiq material');
    authorTrueFalseSet($author, 'Yopiq toplam', 'private');
    authorMaterial($author, 'Yopiq material', 'private');
    authorTrueFalseSet(User::factory()->create(), 'Boshqa toplam');
    Queue::fake();

    app()->call([new RefreshAuthorSearchDocumentsJob($author->getKey()), 'handle']);

    expect(Queue::pushed(RefreshSearchDocumentJob::class)->map(fn (RefreshSearchDocumentJob $job): array => [$job->modelClass, $job->modelId])->all())
        ->toBe([[ContentSet::class, $set->getKey()], [SavedItem::class, $material->getKey()]]);
});

it('reads a quiz for a live room by the same rule', function (): void {
    preg_match(
        '/loadSubjectAndQuestions\(userId.*?dbPool\.execute\((.*?),\s*\[sid, uid\]/s',
        (string) file_get_contents(base_path('realtime/online-quiz-server.cjs')),
        $statement,
    );
    preg_match_all('/"([^"]*)"/', $statement[1], $parts);
    $sql = implode('', $parts[1]);
    $author = User::factory()->create();
    $host = User::factory()->create();
    $quiz = authorQuiz($author, 'Ochiq viktorina');
    $found = fn (User $user): int => count(DB::select($sql, [$quiz->getKey(), $user->getKey()]));

    expect($found($host))->toBe(1);

    authorBan(User::factory()->create(), true);
    expect($found($host))->toBe(1);

    authorBan($author, true);
    expect($found($host))->toBe(0);

    authorBan($author, false);
    $author->delete();
    expect($found($host))->toBe(1);

    $quiz->forceFill(['visibility' => 'private'])->save();
    expect($found($host))->toBe(0);
});

it('hides the set at once, before the queue has run', function (): void {
    $author = User::factory()->create();
    $set = authorTrueFalseSet($author, 'Ochiq toplam');
    $this->get('/uz/games/'.$set->uuid)->assertOk();

    Queue::fake();
    authorBan($author, true);

    $this->get('/uz/games/'.$set->uuid)->assertForbidden();
});

it('refreshes the search rows from the current ban state, not from a remembered one', function (): void {
    $author = User::factory()->create();
    $material = authorMaterial($author, 'Ochiq material');
    $fake = Queue::fake();
    authorBan($author, true);
    Queue::swap($fake->queue);
    app()->forgetScopedInstances();
    Cache::put('accounts:banned-ids', [], 60);

    RefreshAuthorSearchDocumentsJob::dispatchSync($author->getKey());

    expect(SearchDocument::query()->where('searchable_type', 'saved_item')->where('searchable_id', $material->getKey())->value('visibility'))->toBe('owner');
});

it('offers the quiz filter only the subjects that visitors can open', function (): void {
    $author = User::factory()->create();
    $viewer = User::factory()->create();
    authorQuiz($author, 'Ochiq viktorina')->forceFill(['config' => ['grade_ids' => [1], 'subject_selection' => 'other']])->save();
    $offered = fn (): array => app(OnlineQuizService::class)->subjectAvailabilityForHub($viewer, 'public');

    expect($offered())->toBe([1 => ['other']]);

    authorBan($author, true);
    expect($offered())->toBe([]);

    authorBan($author, false);
    expect($offered())->toBe([1 => ['other']]);
});
