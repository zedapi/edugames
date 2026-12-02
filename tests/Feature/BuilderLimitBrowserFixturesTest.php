<?php

use App\Enums\SubscriptionStatus;
use App\Models\FeatureUsage;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\GameSetQuota;
use Database\Seeders\EducationSeeder;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    if (! is_string(env('BUILDER_LIMIT_FIXTURE_DIR')) || env('BUILDER_LIMIT_FIXTURE_DIR') === '') {
        $this->markTestSkipped('Renders the builder-limit browser fixtures only for tests/browser/builder-limit.');
    }

    $this->seed(EducationSeeder::class);
    $this->seed(PlansSeeder::class);
    Storage::fake('local');
    Cache::flush();
    config()->set('plans.game_set_enforced', true);
});

function blfSubscribe(User $user, string $planCode): void
{
    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', $planCode)->firstOrFail()->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now()->subDays(10),
        'ends_at' => now()->addDays(80),
        'current_period_starts_at' => now()->subDays(10),
        'current_period_ends_at' => now()->addDays(80),
    ]);
    $user->unsetRelation('activeSubscription');
}

function blfSpend(User $user, int $used): void
{
    $quota = app(GameSetQuota::class);
    $quota->enforced($user);
    $quota->snapshot($user, GameContentService::GAME_TUG_OF_WAR);

    FeatureUsage::query()
        ->where('user_id', $user->getKey())
        ->where('scope', $quota->scoped($user) ? GameContentService::GAME_TUG_OF_WAR : '')
        ->latest('id')
        ->firstOrFail()
        ->forceFill(['used_count' => $used])
        ->save();
    $user->unsetRelation('activeSubscription');
}

function blfSeedSet(User $user): void
{
    DB::table('content_sets')->insert([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $user->getKey(),
        'type' => GameContentService::SET_TYPE,
        'title' => 'Arqon tortish to\'plami',
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'status' => 'published',
        'config' => json_encode(['game_key' => GameContentService::GAME_TUG_OF_WAR]),
        'created_at' => now()->subDay(),
        'updated_at' => now()->subDay(),
    ]);
}

function blfWrite(string $name, string $html): void
{
    $dir = (string) env('BUILDER_LIMIT_FIXTURE_DIR');
    File::ensureDirectoryExists($dir);
    File::put($dir.'/'.$name.'.html', $html);
}

it('renders the limit panel, the store-refusal alert, the near-limit warning and the hub badge', function (string $locale): void {
    $free = User::factory()->create(['name' => 'Free teacher']);
    blfSeedSet($free);
    blfSpend($free, 1);

    blfWrite('free-panel-'.$locale, (string) $this->actingAs($free)->get('/'.$locale.'/games/create?game=tug-of-war')->assertOk()->getContent());
    blfWrite('hub-badge-'.$locale, (string) $this->actingAs($free)->get('/'.$locale.'/games/tug-of-war')->assertOk()->getContent());

    $this->actingAs($free)
        ->from('/'.$locale.'/games/create?game=tug-of-war')
        ->post('/'.$locale.'/games', GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR))
        ->assertRedirect();
    blfWrite('alert-'.$locale, (string) $this->actingAs($free)->get('/'.$locale.'/games/create?game=tug-of-war')->assertOk()->getContent());

    $monthly = User::factory()->create(['name' => 'Plus teacher']);
    blfSubscribe($monthly, 'plus');
    blfSeedSet($monthly);
    blfSpend($monthly, 25);
    blfWrite('monthly-panel-'.$locale, (string) $this->actingAs($monthly)->get('/'.$locale.'/games/create?game=tug-of-war')->assertOk()->getContent());

    $near = User::factory()->create(['name' => 'Near teacher']);
    blfSubscribe($near, 'plus');
    blfSpend($near, 23);
    blfWrite('near-limit-'.$locale, (string) $this->actingAs($near)->get('/'.$locale.'/games/create?game=tug-of-war')->assertOk()->getContent());

    expect(File::exists(env('BUILDER_LIMIT_FIXTURE_DIR').'/near-limit-'.$locale.'.html'))->toBeTrue();
})->with(['en', 'uz', 'ru', 'de', 'es']);
