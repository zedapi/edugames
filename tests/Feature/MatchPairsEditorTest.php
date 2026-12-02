<?php

use App\Models\ContentSet;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
});

it('opens image sides of a match pair with an empty text so switching them to text does not prefill the image url', function () {
    $owner = User::factory()->create();
    app(FreeSubscriptionService::class)->ensure($owner);
    $owner->activeSubscription()->update(['legacy_unlimited_game_sets' => true]);
    $owner->unsetRelation('activeSubscription');

    $upload = fn (string $name): string => (string) $this->actingAs($owner)
        ->post('/uz/games/questions/image/upload', ['image' => UploadedFile::fake()->image($name, 640, 640)])
        ->assertOk()
        ->json('data.media_uuid');

    $payload = GameSetFactory::payload(GameContentService::GAME_MATCH_PAIRS);
    $payload['questions'][0] = ['left_type' => 'image', 'left_temp_image_uuid' => $upload('left.png'), 'right_type' => 'text', 'right_text' => 'QA-RIGHT-01'];
    $payload['questions'][1] = ['left_type' => 'text', 'left_text' => 'QA-LEFT-02', 'right_type' => 'image', 'right_temp_image_uuid' => $upload('right.png')];

    $this->actingAs($owner)->post('/uz/games', $payload)->assertRedirect()->assertSessionHasNoErrors();
    $set = ContentSet::query()->latest('id')->firstOrFail();

    $pairs = $this->actingAs($owner)
        ->get('/uz/games/'.$set->uuid.'/edit')
        ->assertOk()
        ->viewData('existingPairs');

    expect($pairs[0]['left_type'])->toBe('image')
        ->and($pairs[0]['left_imagePreviewUrl'])->not->toBe('')
        ->and($pairs[0]['left_text'])->toBe('')
        ->and($pairs[0]['right_text'])->toBe('QA-RIGHT-01')
        ->and($pairs[1]['right_type'])->toBe('image')
        ->and($pairs[1]['right_imagePreviewUrl'])->not->toBe('')
        ->and($pairs[1]['right_text'])->toBe('')
        ->and($pairs[1]['left_text'])->toBe('QA-LEFT-02');
});
