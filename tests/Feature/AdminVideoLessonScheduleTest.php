<?php

use App\Filament\Resources\VideoLessonResource\Pages\EditVideoLesson;
use App\Models\User;
use App\Models\VideoLesson;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->admin = User::factory()->create();
    $this->admin->assignRole(config('admin.roles.superadmin'));

    $this->actingAs($this->admin, 'admin');
    Filament::setCurrentPanel('admin');

    $this->makeLesson = fn (?DateTimeInterface $publishedAt): VideoLesson => VideoLesson::query()->create([
        'public_id' => (string) Str::ulid(),
        'translation_key' => (string) Str::ulid(),
        'creator_id' => $this->admin->getKey(),
        'locale' => 'uz',
        'title' => 'Rejalashtirilgan dars',
        'slug' => 'rejalashtirilgan-dars-'.Str::lower((string) Str::ulid()),
        'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'youtube_id' => 'dQw4w9WgXcQ',
        'sort_order' => 10,
        'is_published' => true,
        'published_at' => $publishedAt,
    ]);
});

it('publishes immediately when the schedule is turned off while the lesson stays published', function (): void {
    $lesson = ($this->makeLesson)(now()->addWeek());

    Livewire::test(EditVideoLesson::class, ['record' => $lesson->getKey()])
        ->assertFormSet(['schedule_enabled' => true])
        ->fillForm(['schedule_enabled' => false])
        ->call('save')
        ->assertHasNoFormErrors();

    $fresh = $lesson->fresh();

    expect($fresh->is_published)->toBeTrue()
        ->and($fresh->published_at?->isFuture())->toBeFalse();

    Livewire::test(EditVideoLesson::class, ['record' => $lesson->getKey()])
        ->assertFormSet(['schedule_enabled' => false]);
});

it('keeps an already published date when an unrelated field is edited', function (): void {
    $publishedAt = now()->subWeek();
    $lesson = ($this->makeLesson)($publishedAt);

    Livewire::test(EditVideoLesson::class, ['record' => $lesson->getKey()])
        ->fillForm(['sort_order' => 40])
        ->call('save')
        ->assertHasNoFormErrors();

    $fresh = $lesson->fresh();

    expect($fresh->sort_order)->toBe(40)
        ->and($fresh->published_at?->toDateTimeString())->toBe($publishedAt->toDateTimeString());
});

it('keeps a future schedule that the operator did not turn off', function (): void {
    $scheduledAt = now()->addWeek()->startOfMinute();
    $lesson = ($this->makeLesson)($scheduledAt);

    Livewire::test(EditVideoLesson::class, ['record' => $lesson->getKey()])
        ->fillForm(['sort_order' => 50])
        ->call('save')
        ->assertHasNoFormErrors();

    $fresh = $lesson->fresh();

    expect($fresh->sort_order)->toBe(50)
        ->and($fresh->published_at?->toDateTimeString())->toBe($scheduledAt->toDateTimeString());
});
