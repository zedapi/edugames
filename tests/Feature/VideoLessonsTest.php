<?php

use App\Filament\Resources\VideoLessonResource;
use App\Filament\Resources\VideoLessonResource\Pages\ListVideoLessons;
use App\Models\User;
use App\Models\VideoLesson;
use App\Services\VideoLesson\YouTubeOEmbedService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('plays videos inline on the lessons list instead of linking the card to the slug page', function () {
    $author = User::factory()->create([
        'name' => 'Norinjon Boltaboev',
    ]);

    VideoLesson::query()->create([
        'public_id' => (string) Str::ulid(),
        'creator_id' => $author->getKey(),
        'locale' => 'uz',
        'title' => 'Arqon tortish',
        'slug' => 'arqon-tortish',
        'description' => "Arqon tortish o'yini",
        'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'youtube_id' => 'dQw4w9WgXcQ',
        'sort_order' => 1,
        'is_published' => true,
        'published_at' => now()->subMinute(),
    ]);

    $this->get('/uz/videos')
        ->assertOk()
        ->assertSee('x-data="{ playing: false }', false)
        ->assertSee('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', false)
        ->assertSee('autoplay=1', false)
        ->assertSee('origin=http%3A%2F%2Flocalhost', false)
        ->assertSee('https://www.youtube.com/watch?v=dQw4w9WgXcQ', false)
        ->assertSee('YouTube: Norinjon Boltaboev')
        ->assertSee("YouTube orqali ko'rish")
        ->assertDontSee('href="/uz/videos/arqon-tortish"', false);
});

it('names no other language from the second page of the lessons list on', function () {
    $author = User::factory()->create();

    foreach (range(1, 13) as $number) {
        VideoLesson::query()->create([
            'public_id' => (string) Str::ulid(),
            'creator_id' => $author->getKey(),
            'locale' => 'uz',
            'title' => 'Dars '.$number,
            'slug' => 'dars-'.$number,
            'description' => null,
            'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'youtube_id' => 'dQw4w9WgXcQ',
            'sort_order' => $number,
            'is_published' => true,
            'published_at' => now()->subMinute(),
        ]);
    }

    $this->get('/uz/videos')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="http://localhost/uz/videos">', false)
        ->assertSee('hreflang="ru" href="http://localhost/ru/videos"', false)
        ->assertSee('hreflang="x-default" href="http://localhost/uz/videos"', false);

    $this->get('/uz/videos?page=2')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="http://localhost/uz/videos?page=2">', false)
        ->assertDontSee('hreflang=', false);
});

it('fetches safe YouTube oEmbed metadata without storing provider html', function () {
    Http::fake([
        'https://www.youtube.com/oembed*' => Http::response([
            'title' => 'Arqon tortish',
            'author_name' => 'EduGames',
            'thumbnail_url' => 'https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg',
            'html' => '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>',
        ]),
    ]);

    $metadata = app(YouTubeOEmbedService::class)->fetch('dQw4w9WgXcQ');

    expect($metadata)
        ->toHaveKey('oembed_title', 'Arqon tortish')
        ->toHaveKey('oembed_author_name', 'EduGames')
        ->toHaveKey('oembed_thumbnail_url', 'https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg')
        ->not->toHaveKey('html');
});

it('soft deletes video lessons from management routes so the trash view can restore them', function () {
    $admin = User::factory()->admin()->create();

    $lesson = VideoLesson::query()->create([
        'public_id' => (string) Str::ulid(),
        'creator_id' => $admin->getKey(),
        'locale' => 'uz',
        'title' => 'Delete me lesson',
        'slug' => 'delete-me-lesson',
        'description' => null,
        'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'youtube_id' => 'dQw4w9WgXcQ',
        'sort_order' => 1,
        'is_published' => false,
        'published_at' => null,
    ]);

    $this->actingAs($admin)
        ->delete('/uz/dashboard/videos/'.$lesson->getKey())
        ->assertRedirect('/uz/dashboard/videos');

    // The dashboard delete is the same soft delete the admin trash view restores from;
    // a permanent purge stays behind the Filament force-delete action.
    expect(VideoLesson::query()->whereKey($lesson->getKey())->exists())->toBeFalse()
        ->and(VideoLesson::withTrashed()->whereKey($lesson->getKey())->exists())->toBeTrue();
});

it('soft deletes a video lesson from the admin table and restores it', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->create();
    $admin->assignRole(config('admin.roles.superadmin'));

    $lesson = VideoLesson::query()->create([
        'public_id' => (string) Str::ulid(),
        'creator_id' => $admin->getKey(),
        'locale' => 'uz',
        'title' => 'Qayta tiklanadigan dars',
        'slug' => 'qayta-tiklanadigan-dars',
        'description' => null,
        'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'youtube_id' => 'dQw4w9WgXcQ',
        'sort_order' => 1,
        'is_published' => false,
        'published_at' => null,
    ]);

    $this->actingAs($admin, 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(ListVideoLessons::class)
        ->callAction(TestAction::make('delete')->table($lesson));

    expect(VideoLesson::query()->whereKey($lesson->getKey())->exists())->toBeFalse()
        ->and(VideoLesson::withTrashed()->whereKey($lesson->getKey())->first()?->trashed())->toBeTrue();

    Livewire::test(ListVideoLessons::class)
        ->filterTable('trashed', true)
        ->callAction(TestAction::make('restore')->table($lesson));

    expect(VideoLesson::query()->whereKey($lesson->getKey())->exists())->toBeTrue();
});

it('keeps generated video slugs unique against soft deleted records', function () {
    $admin = User::factory()->create();

    $lesson = VideoLesson::query()->create([
        'public_id' => (string) Str::ulid(),
        'creator_id' => $admin->getKey(),
        'locale' => 'uz',
        'title' => 'Arqon tortish',
        'slug' => 'arqon-tortish',
        'description' => null,
        'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'youtube_id' => 'dQw4w9WgXcQ',
        'sort_order' => 1,
        'is_published' => false,
        'published_at' => null,
    ]);
    $lesson->delete();

    expect(VideoLessonResource::uniqueSlug('arqon-tortish', 'uz'))->toBe('arqon-tortish-2');
});
