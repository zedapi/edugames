<?php

use App\Models\ContentSet;
use App\Models\SavedItem;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Profile\AccountDeletionService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

function publishedSetOf(User $owner, string $title): ContentSet
{
    return ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => $title,
        'type' => GameContentService::SET_TYPE,
        'visibility' => 'public',
        'status' => 'published',
        'language' => 'uz',
        'items_count' => 10,
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]);
}

/**
 * Terms section 4 publishes that deleting an account removes the data
 * identifying its holder from the content, while the content itself may stay.
 * The account is only soft-deleted, so the name is still a row in the database —
 * the clause holds because no public surface can reach it.
 */
it('drops the author name from a public set once the account is deleted', function (): void {
    $owner = User::factory()->create(['name' => 'Anvar Karimov']);
    $set = publishedSetOf($owner, 'Ko\'paytirish jadvali');

    $before = $this->get('/uz/games/tug-of-war')->assertOk()->getContent();

    expect($before)
        ->toContain(e('Anvar Karimov'))
        ->not->toContain(e(__('games.deleted_author', [], 'uz')));

    app(AccountDeletionService::class)->delete($owner);

    $after = $this->get('/uz/games/tug-of-war')->assertOk()->getContent();

    expect($after)
        // The set itself is still published, which is what makes the author line observable.
        ->toContain(e($set->title))
        ->not->toContain(e('Anvar Karimov'))
        ->toContain('>Hamjamiyat materiali</span>')
        ->not->toContain('Muallif: Hamjamiyat materiali');
});

it('replaces the author line on the page of a set once the account is deleted', function (): void {
    $owner = User::factory()->create(['name' => 'Anvar Karimov']);
    $set = publishedSetOf($owner, 'Qoshish jadvali');

    $this->get('/uz/games/'.$set->uuid)->assertOk()->assertSee('>Muallif: Anvar Karimov</span>', false);

    app(AccountDeletionService::class)->delete($owner);

    $this->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertSee('>Hamjamiyat materiali</span>', false)
        ->assertDontSee('Muallif: Hamjamiyat materiali')
        ->assertDontSee('Anvar Karimov');
});

it('labels the public material of a closed account in every locale', function (string $locale, string $label): void {
    $owner = User::factory()->create(['name' => 'Anvar Karimov', 'is_verified' => true]);
    SavedItem::query()->create([
        'user_id' => $owner->getKey(),
        'item_type' => 'worksheet',
        'visibility' => 'public',
        'status' => 'published',
        'title' => 'Mashq varaqasi',
        'payload' => [],
    ]);

    $this->get('/'.$locale.'/materials/public')->assertOk()->assertSee('>Anvar Karimov</span>', false)->assertDontSee($label);

    $owner->delete();

    $this->get('/'.$locale.'/materials/public')
        ->assertOk()
        ->assertSee('Mashq varaqasi')
        ->assertSee('>'.$label.'</span>', false)
        ->assertDontSee('Anvar Karimov');
})->with('community labels');

/**
 * A deleted account and an account with no name left are different facts, and
 * the deleted label must not swallow the second. `content_sets.owner_id` is NOT
 * NULL, so an absent owner relation can only mean the account itself is gone.
 */
it('keeps the unknown-author label for a living account with no name', function (): void {
    $owner = User::factory()->create(['name' => 'Anvar Karimov']);
    $set = publishedSetOf($owner, 'Nomsiz muallif');

    $owner->forceFill(['name' => ' '])->save();

    expect($set->fresh()->authorLabel())->toBe(__('games.unknown_author'));
});

it('names the content of a closed account as community material in every locale', function (string $locale, string $label): void {
    app()->setLocale($locale);
    $owner = User::factory()->create(['name' => 'Anvar Karimov']);
    $set = publishedSetOf($owner, 'Community set');

    app(AccountDeletionService::class)->delete($owner);

    $closed = ContentSet::query()->findOrFail($set->getKey());
    $living = publishedSetOf(User::factory()->create(['name' => 'Dilnoza']), 'Named set');

    expect($closed->authorLabel())->toBe($label)
        ->and($closed->authorLine())->toBe($label)
        ->and($living->authorLine())->toEndWith(': Dilnoza');
})->with('community labels');

dataset('community labels', [
    'en' => ['en', 'Community material'],
    'uz' => ['uz', 'Hamjamiyat materiali'],
    'ru' => ['ru', 'Материал сообщества'],
    'de' => ['de', 'Community-Material'],
    'es' => ['es', 'Material de la comunidad'],
]);
