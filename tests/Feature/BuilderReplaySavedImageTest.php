<?php

use App\Models\MediaAsset;
use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Support\MediaAssetUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

/**
 * A rejected save replays the builder from `old()`, and a slot holding a temporary upload carries
 * that upload's url in its current fields. The replay therefore has to name the saved picture
 * separately: a refusal that fell back to the slot's own url would restore a temporary upload the
 * server has already purged, which `exists:media_assets,uuid` then refuses on the whole save.
 */
function brsiAsset(User $owner, string $kind, string $name): MediaAsset
{
    $uuid = (string) Str::uuid();

    return MediaAsset::query()->create([
        'uuid' => $uuid,
        'user_id' => $owner->getKey(),
        'disk' => 'public',
        'path' => 'content/'.$uuid.'.webp',
        'original_name' => $name,
        'mime_type' => 'image/webp',
        'size_bytes' => 2048,
        'kind' => $kind,
    ]);
}

/**
 * @return array{0: User, 1: MediaAsset, 2: MediaAsset}
 */
function brsiOwnerWithBothPictures(): array
{
    $owner = User::factory()->create();

    return [
        $owner,
        brsiAsset($owner, GameContentService::QUESTION_IMAGE_KIND, 'saved.webp'),
        brsiAsset($owner, GameContentService::TEMP_QUESTION_IMAGE_KIND, 'temporary.webp'),
    ];
}

function brsiReplay(User $owner, string $gameKey, array $old, array $attached = []): string
{
    $set = GameSetFactory::create($owner, $gameKey);
    $set->items()->firstOrFail()->update($attached);

    return test()->actingAs($owner)
        ->withSession(['errors' => new Illuminate\Support\ViewErrorBag, '_old_input' => $old])
        ->get('/uz/games/'.$set->uuid.'/edit')
        ->assertOk()
        ->getContent();
}

function brsiFragment(array $pair): string
{
    return Str::between(Js::from($pair)->toHtml(), "JSON.parse('{", "}')");
}

it('names the saved picture apart from the temporary one when a tickets save is replayed', function (): void {
    [$owner, $saved, $temporary] = brsiOwnerWithBothPictures();
    $old = GameSetFactory::payload(GameContentService::GAME_TICKETS);
    $old['questions'][0]['existing_media_uuid'] = $saved->uuid;
    $old['questions'][0]['temp_image_uuid'] = $temporary->uuid;

    $html = brsiReplay($owner, GameContentService::GAME_TICKETS, $old);

    expect($html)->toContain(brsiFragment(['existingImagePreviewUrl' => MediaAssetUrl::image($saved, 'uz')]))
        ->and($html)->toContain(brsiFragment(['imagePreviewUrl' => MediaAssetUrl::image($temporary, 'uz')]))
        ->and($html)->toContain(brsiFragment(['existingImageName' => 'saved.webp']));
});

it('names the saved picture apart from the temporary one when an online quiz save is replayed', function (): void {
    [$owner, $saved, $temporary] = brsiOwnerWithBothPictures();
    $subject = OnlineQuizSubject::query()->create([
        'user_id' => $owner->getKey(),
        'name' => 'Viktorina',
        'slug' => 'viktorina-'.Str::random(4),
        'language' => 'uz',
        'visibility' => 'private',
    ]);

    $html = test()->actingAs($owner)
        ->withSession(['errors' => new Illuminate\Support\ViewErrorBag, '_old_input' => [
            'name' => 'Viktorina',
            'questions' => [[
                'question_text' => 'Savol',
                'option_a' => 'A',
                'option_b' => 'B',
                'option_c' => 'C',
                'option_d' => 'D',
                'correct_option' => 0,
                'existing_media_uuid' => $saved->uuid,
                'temp_image_uuid' => $temporary->uuid,
                'image_preview_url' => MediaAssetUrl::image($temporary, 'uz'),
            ]],
        ]])
        ->get('/uz/games/online-quiz/subjects/'.$subject->getKey().'/edit')
        ->assertOk()
        ->getContent();

    expect($html)->toContain(brsiFragment(['existing_image_preview_url' => MediaAssetUrl::image($saved, 'uz')]))
        ->and($html)->toContain(brsiFragment(['existing_image_name' => 'saved.webp']));
});

it('names no saved picture for a quiz question whose existing asset belongs to someone else', function (): void {
    [$owner, , $temporary] = brsiOwnerWithBothPictures();
    $stranger = User::factory()->create();
    $strangersPicture = brsiAsset($stranger, GameContentService::QUESTION_IMAGE_KIND, 'strangers.webp');
    $subject = OnlineQuizSubject::query()->create([
        'user_id' => $owner->getKey(),
        'name' => 'Viktorina',
        'slug' => 'viktorina-'.Str::random(4),
        'language' => 'uz',
        'visibility' => 'private',
    ]);

    $html = test()->actingAs($owner)
        ->withSession(['errors' => new Illuminate\Support\ViewErrorBag, '_old_input' => [
            'name' => 'Viktorina',
            'questions' => [[
                'question_text' => 'Savol',
                'option_a' => 'A',
                'option_b' => 'B',
                'option_c' => 'C',
                'option_d' => 'D',
                'correct_option' => 0,
                'existing_media_uuid' => $strangersPicture->uuid,
                'temp_image_uuid' => $temporary->uuid,
            ]],
        ]])
        ->get('/uz/games/online-quiz/subjects/'.$subject->getKey().'/edit')
        ->assertOk()
        ->getContent();

    expect($html)->toContain(brsiFragment(['existing_image_preview_url' => '']))
        ->and($html)->not->toContain((string) MediaAssetUrl::image($strangersPicture, 'uz'));
});

it('names the saved picture apart from the temporary one when a match pairs save is replayed', function (): void {
    [$owner, $saved, $temporary] = brsiOwnerWithBothPictures();
    $old = GameSetFactory::payload(GameContentService::GAME_MATCH_PAIRS);
    $old['questions'][0]['left_existing_media_uuid'] = $saved->uuid;
    $old['questions'][0]['left_temp_image_uuid'] = $temporary->uuid;

    $html = brsiReplay($owner, GameContentService::GAME_MATCH_PAIRS, $old);

    expect($html)->toContain(brsiFragment(['left_existing_image_preview_url' => MediaAssetUrl::image($saved, 'uz')]))
        ->and($html)->toContain(brsiFragment(['left_existing_image_name' => 'saved.webp']));
});

it('names the saved picture apart from the temporary one when a grouping save is replayed', function (): void {
    [$owner, $saved, $temporary] = brsiOwnerWithBothPictures();
    $old = GameSetFactory::payload(GameContentService::GAME_GROUPING);
    $old['questions'][0]['existing_media_uuid'] = $saved->uuid;
    $old['questions'][0]['temp_image_uuid'] = $temporary->uuid;

    $html = brsiReplay($owner, GameContentService::GAME_GROUPING, $old, ['media_id' => $saved->getKey()]);

    expect($html)->toContain(brsiFragment(['existing_image_url' => MediaAssetUrl::image($saved, 'uz')]))
        ->and($html)->toContain(brsiFragment(['existing_image_name' => 'saved.webp']));
});

it('names the saved picture apart from the temporary one when a jeopardy save is replayed', function (): void {
    [$owner, $saved, $temporary] = brsiOwnerWithBothPictures();
    $old = GameSetFactory::payload(GameContentService::GAME_JEOPARDY);
    $old['questions'][0]['existing_media_uuid'] = $saved->uuid;
    $old['questions'][0]['temp_image_uuid'] = $temporary->uuid;

    $html = brsiReplay($owner, GameContentService::GAME_JEOPARDY, $old);

    expect($html)->toContain(brsiFragment(['existing_preview_url' => MediaAssetUrl::image($saved, 'uz')]))
        ->and($html)->toContain(brsiFragment(['existing_image_name' => 'saved.webp']));
});

it('names the saved picture apart from the temporary one when a content set save is replayed', function (): void {
    [$owner, $saved, $temporary] = brsiOwnerWithBothPictures();
    $old = GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR);
    $old['questions'][0]['existing_media_uuid'] = $saved->uuid;
    $old['questions'][0]['temp_image_uuid'] = $temporary->uuid;

    $html = brsiReplay($owner, GameContentService::GAME_TUG_OF_WAR, $old);

    expect($html)->toContain(brsiFragment(['existing_image_preview_url' => MediaAssetUrl::image($saved, 'uz')]))
        ->and($html)->toContain(brsiFragment(['existing_image_name' => 'saved.webp']));
});

it('names the saved picture on the right side of a replayed match pair too', function (): void {
    [$owner, $saved, $temporary] = brsiOwnerWithBothPictures();
    $old = GameSetFactory::payload(GameContentService::GAME_MATCH_PAIRS);
    $old['questions'][0]['right_existing_media_uuid'] = $saved->uuid;
    $old['questions'][0]['right_temp_image_uuid'] = $temporary->uuid;

    $html = brsiReplay($owner, GameContentService::GAME_MATCH_PAIRS, $old);

    expect($html)->toContain(brsiFragment(['right_existing_image_preview_url' => MediaAssetUrl::image($saved, 'uz')]))
        ->and($html)->toContain(brsiFragment(['right_existing_image_name' => 'saved.webp']));
});

it('names the saved background of a replayed grouping group', function (): void {
    [$owner, $saved, $temporary] = brsiOwnerWithBothPictures();
    $old = GameSetFactory::payload(GameContentService::GAME_GROUPING);
    $old['groups'][0]['existing_background_uuid'] = $saved->uuid;
    $old['groups'][0]['temp_background_uuid'] = $temporary->uuid;

    $html = brsiReplay($owner, GameContentService::GAME_GROUPING, $old, ['media_id' => $saved->getKey()]);

    expect($html)->toContain(brsiFragment(['existing_background_url' => MediaAssetUrl::image($saved, 'uz')]))
        ->and($html)->toContain(brsiFragment(['existing_background_name' => 'saved.webp']));
});
