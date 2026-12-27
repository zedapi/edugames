<?php

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\Support\StoredLesson;

uses(RefreshDatabase::class);

it('keeps the browser fixture equal to the shipped window', function (): void {
    $this->seed(PlansSeeder::class);
    config()->set('edugames.lessons.enabled', true);
    config()->set('edugames.lessons.rating_enabled', true);
    app()->setLocale('uz');
    $lesson = StoredLesson::create('sinov-darsi', ['uuid' => '00000000-0000-4000-8000-000000000001', 'status' => 'published', 'published_at' => now()]);
    $reader = User::factory()->create();
    Subscription::query()->create([
        'user_id' => $reader->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->sole()->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addMonth(),
    ]);
    $this->actingAs($reader)->startSession();
    app('request')->setLaravelSession(session()->driver());

    $markup = trim(Blade::render('<x-lessons.rating :lesson="$lesson" />', ['lesson' => $lesson]))."\n";
    $path = base_path('tests/browser/support/lesson-rating.fixture.html');

    if (getenv('LESSON_RATING_FIXTURE_WRITE') === '1') {
        file_put_contents($path, $markup);
    }

    expect($markup)->toContain('data-lesson-rating="00000000-0000-4000-8000-000000000001"')
        ->and((string) file_get_contents($path))->toBe($markup);
});
