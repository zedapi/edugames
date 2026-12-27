<?php

use App\Models\User;
use App\Models\VideoLesson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function navigationLesson(array $attributes = []): VideoLesson
{
    return VideoLesson::query()->create([
        'public_id' => (string) Str::ulid(),
        'creator_id' => User::factory()->create()->getKey(),
        'locale' => 'uz',
        'title' => 'Menyu darsi',
        'slug' => 'menyu-'.Str::lower((string) Str::ulid()),
        'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'youtube_id' => 'dQw4w9WgXcQ',
        'sort_order' => 1,
        'is_published' => true,
        'published_at' => now()->subMinute(),
        ...$attributes,
    ]);
}

function videoEntries(): array
{
    $html = (string) test()->get('/uz/games')->assertOk()->getContent();

    preg_match_all('#<aside\b.*?</aside>#s', $html, $sidebar);
    preg_match('#x-data="keyboardShortcuts\(([^"]*)\)"#', $html, $shortcuts);
    preg_match('#suggestions: (JSON\.parse\(.*?\)),\s*\}\)"#s', $html, $suggestions);

    expect($sidebar[0])->not->toBeEmpty()
        ->and($shortcuts)->not->toBeEmpty()
        ->and($suggestions)->not->toBeEmpty();

    $links = fn (string $script): bool => str_contains(str_replace('\\', '', $script), '/uz/videos');
    $api = test()->getJson('/api/search?locale=uz')->assertOk()->json('suggestions');

    expect($api)->not->toBeEmpty();

    return [
        'sidebar' => preg_match('#href="[^"]*/uz/videos"#', implode('', $sidebar[0])) === 1,
        'shortcuts' => $links($shortcuts[1]),
        'suggestions' => $links($suggestions[1]),
        'api' => collect($api)->contains(fn (array $item): bool => str_ends_with($item['url'], '/uz/videos')),
    ];
}

$hidden = ['sidebar' => false, 'shortcuts' => false, 'suggestions' => false, 'api' => false];

it('hides the video lessons entry while there is no video', function () use ($hidden): void {
    expect(videoEntries())->toBe($hidden);
});

it('shows the video lessons entry once a video is published', function (): void {
    navigationLesson();

    expect(videoEntries())->toBe(['sidebar' => true, 'shortcuts' => true, 'suggestions' => true, 'api' => true]);
});

it('does not count a video that visitors of this language cannot watch', function (array $attributes) use ($hidden): void {
    navigationLesson($attributes);

    expect(videoEntries())->toBe($hidden);
})->with([
    'unpublished' => [['is_published' => false]],
    'scheduled' => fn (): array => ['published_at' => now()->addDay()],
    'another language' => [['locale' => 'ru']],
]);

it('keeps the empty video lessons page reachable', function (): void {
    $this->get('/uz/videos')->assertOk();
});
