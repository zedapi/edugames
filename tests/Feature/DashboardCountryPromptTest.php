<?php

use App\Models\Country;
use App\Models\Profile;
use App\Models\User;
use App\Services\Auth\IpLocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

function dashboardCountryRequestHeaders(): array
{
    return [
        'User-Agent' => 'Pest Test Browser',
        'Accept' => 'application/json',
        'Content-Type' => 'application/json',
        'X-Requested-With' => 'XMLHttpRequest',
        'Origin' => config('app.url'),
        'Referer' => config('app.url').'/uz/dashboard',
    ];
}

beforeEach(function () {
    Cache::flush();
    config()->set('profile.country_prompt.enabled', true);
});

it('shows an optional dashboard country prompt with a dismiss action', function () {
    config()->set('profile.country_prompt.required', false);

    $user = User::factory()->create(['locale' => 'uz']);
    $country = Country::query()->firstOrCreate([
        'code' => 'UZ',
    ], [
        'name' => 'Uzbekistan',
    ]);

    Profile::query()->create([
        'user_id' => $user->getKey(),
        'display_name' => $user->name,
        'locale' => 'uz',
    ]);

    $this->actingAs($user)
        ->get('/uz/dashboard')
        ->assertOk()
        ->assertSee('data-dashboard-country-prompt="1"', false)
        ->assertSee('data-country-prompt-close', false)
        ->assertSee('Davlatingizni tanlang')
        ->assertSee($country->name)
        ->assertSee($country->code);
});

it('shows a required dashboard country prompt without a dismiss action', function () {
    config()->set('profile.country_prompt.required', true);

    $user = User::factory()->create(['locale' => 'uz']);

    Country::query()->firstOrCreate([
        'code' => 'DE',
    ], [
        'name' => 'Germany',
    ]);

    Profile::query()->create([
        'user_id' => $user->getKey(),
        'display_name' => $user->name,
        'locale' => 'uz',
    ]);

    $this->actingAs($user)
        ->get('/uz/dashboard')
        ->assertOk()
        ->assertSee('data-dashboard-country-prompt="1"', false)
        ->assertDontSee('data-country-prompt-close', false)
        ->assertSee('Davlatingizni tanlang');
});

it('preselects a public ip country as a suggestion without saving it', function () {
    $user = User::factory()->create(['locale' => 'uz']);
    $country = Country::query()->firstOrCreate([
        'code' => 'DE',
    ], [
        'name' => 'Germany',
    ]);

    Profile::query()->create([
        'user_id' => $user->getKey(),
        'display_name' => $user->name,
        'locale' => 'uz',
    ]);

    $this->mock(IpLocationService::class, function ($mock): void {
        $mock->shouldReceive('details')
            ->once()
            ->with('8.8.8.8')
            ->andReturn([
                'is_valid' => true,
                'is_public' => true,
                'country_code' => 'DE',
            ]);
    });

    $response = $this->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
        ->get('/uz/dashboard')
        ->assertOk()
        ->assertSee('Taxminiy tarmoq joylashuvingizdan tavsiya qilindi');

    expect($response->getContent())
        ->toContain('\u0022selectedCountryId\u0022:'.$country->getKey())
        ->toContain('\u0022suggestedCountryId\u0022:'.$country->getKey());

    expect($user->fresh('profile.country')->profile?->country_id)->toBeNull();
});

it('does not show the dashboard country prompt after a country is already selected', function () {
    config()->set('profile.country_prompt.required', true);

    $user = User::factory()->create(['locale' => 'uz']);
    $country = Country::query()->firstOrCreate([
        'code' => 'US',
    ], [
        'name' => 'United States',
    ]);

    Profile::query()->create([
        'user_id' => $user->getKey(),
        'display_name' => $user->name,
        'locale' => 'uz',
        'country_id' => $country->getKey(),
    ]);

    $this->mock(IpLocationService::class, function ($mock): void {
        $mock->shouldNotReceive('details');
    });

    $this->actingAs($user)
        ->get('/uz/dashboard')
        ->assertOk()
        ->assertDontSee('data-dashboard-country-prompt="1"', false)
        ->assertDontSee('Davlatingizni tanlang');
});

it('updates the user country through the dedicated profile endpoint', function () {
    $user = User::factory()->create(['locale' => 'uz']);
    $country = Country::query()->firstOrCreate([
        'code' => 'ES',
    ], [
        'name' => 'Spain',
    ]);

    Profile::query()->create([
        'user_id' => $user->getKey(),
        'display_name' => $user->name,
        'locale' => 'uz',
    ]);

    $response = $this->actingAs($user)
        ->withHeaders(dashboardCountryRequestHeaders())
        ->patchJson('/api/v1/me/profile/country', [
            'country_id' => $country->getKey(),
        ])
        ->assertOk()
        ->assertJsonPath('message', 'Davlat muvaffaqiyatli yangilandi.')
        ->assertJsonPath('data.country.id', $country->getKey())
        ->assertJsonPath('data.country.code', $country->code);

    expect($response->json('data'))->toHaveKey('country');
    expect($response->json('data'))->not->toHaveKey('profile');
    expect((string) $response->headers->get('Cache-Control'))
        ->toContain('private')
        ->toContain('no-store')
        ->toContain('max-age=0');

    expect($user->fresh('profile.country')->profile?->country_id)->toBe($country->getKey());
});

it('rejects direct country update requests without trusted browser headers', function () {
    $user = User::factory()->create(['locale' => 'uz']);
    $country = Country::query()->firstOrCreate([
        'code' => 'UZ',
    ], [
        'name' => 'Uzbekistan',
    ]);

    Profile::query()->create([
        'user_id' => $user->getKey(),
        'display_name' => $user->name,
        'locale' => 'uz',
    ]);

    $response = $this->actingAs($user)
        ->patchJson('/api/v1/me/profile/country', [
            'country_id' => $country->getKey(),
        ])
        ->assertStatus(403)
        ->assertJsonPath('code', 'browser_context_required');

    expect((string) $response->headers->get('Cache-Control'))
        ->toContain('private')
        ->toContain('no-store')
        ->toContain('max-age=0');
});

it('keeps billing queries out of the dashboard blade template', function () {
    $view = file_get_contents(resource_path('views/pages/dashboard/ecommerce.blade.php'));

    expect($view)
        ->not->toContain('Payment::query()')
        ->not->toContain('FeatureUsage::query()')
        ->not->toContain('auth()->user()?->loadMissing');
});
