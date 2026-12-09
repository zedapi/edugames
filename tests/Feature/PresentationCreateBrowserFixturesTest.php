<?php

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Materials\MaterialUsageService;
use Database\Seeders\EducationSeeder;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    if (! is_string(env('PRESENTATION_CREATE_FIXTURE_DIR')) || env('PRESENTATION_CREATE_FIXTURE_DIR') === '') {
        $this->markTestSkipped('Renders the presentation-create browser fixtures only for tests/browser/presentation-create.');
    }

    $this->seed(EducationSeeder::class);
    $this->seed(PlansSeeder::class);
    Cache::flush();
});

function pcfWrite(string $name, string $html): void
{
    $dir = (string) env('PRESENTATION_CREATE_FIXTURE_DIR');
    File::ensureDirectoryExists($dir);
    File::put($dir.'/'.$name.'.html', $html);
}

function pcfSubscribe(User $user, string $planCode): void
{
    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', $planCode)->firstOrFail()->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => now()->subDays(10),
        'ends_at' => now()->addDays(80),
        'current_period_starts_at' => now()->subDays(10),
        'current_period_ends_at' => now()->addDays(80),
    ]);
    $user->unsetRelation('activeSubscription');
}

it('renders the presentation create page with the form and with the refusal panel', function (string $locale): void {
    $teacher = User::factory()->create(['name' => 'Presentation teacher']);
    pcfSubscribe($teacher, 'premium');

    pcfWrite('create-'.$locale, (string) $this->actingAs($teacher)->get('/'.$locale.'/materials/presentation/create')->assertOk()->getContent());

    $spent = User::factory()->create(['name' => 'Free teacher']);
    app(MaterialUsageService::class)->consume($spent, 'presentation');
    $spent->unsetRelation('activeSubscription');

    pcfWrite('gated-'.$locale, (string) $this->actingAs($spent)->get('/'.$locale.'/materials/presentation/create')->assertOk()->getContent());

    expect(File::exists(env('PRESENTATION_CREATE_FIXTURE_DIR').'/gated-'.$locale.'.html'))->toBeTrue();
})->with(['en', 'uz', 'ru', 'de', 'es']);
