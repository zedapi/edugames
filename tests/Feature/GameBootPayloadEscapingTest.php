<?php

use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

it('cannot be closed out of the inline boot script by a hostile set title', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TRUE_FALSE, [
        'title' => 'Sinov</script><img src=x onerror=alert(1)>',
    ]);

    $html = $this->actingAs($owner)
        ->get('/uz/games/true-false/'.$set->uuid)
        ->assertOk()
        ->getContent();

    // The title must reach the page hex-escaped, never as live markup.
    expect($html)->not->toContain('</script><img src=x')
        ->and($html)->toContain('\u003C/script');
});

it('escapes a hostile title in the baraban boot payload as well', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_BARABAN, [
        'title' => 'Baraban</script><img src=x onerror=alert(1)>',
    ]);

    $html = $this->actingAs($owner)
        ->get('/uz/games/baraban/'.$set->uuid)
        ->assertOk()
        ->getContent();

    expect($html)->not->toContain('</script><img src=x')
        ->and($html)->toContain('\u003C/script');
});
