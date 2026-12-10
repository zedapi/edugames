<?php

use App\Models\Country;
use App\Models\Profile;
use App\Models\User;
use App\Services\Admin\AdminDashboardAnalyticsService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->actor = User::factory()->create();
    $this->uz = Country::query()->firstOrCreate(['code' => 'UZ'], ['name' => 'Uzbekistan']);
    $this->kz = Country::query()->firstOrCreate(['code' => 'KZ'], ['name' => 'Kazakhstan']);
});

function registeredCountryUser(Country $country, string $createdAt, ?string $email = null): User
{
    $user = User::factory()->create([
        'created_at' => $createdAt,
        'email' => $email ?? fake()->unique()->safeEmail(),
    ]);
    Profile::query()->create(['user_id' => $user->getKey(), 'country_id' => $country->getKey()]);

    return $user;
}

it('returns the top ten registered users by profile country and keeps unknown users visible', function (): void {
    registeredCountryUser($this->uz, '2026-12-01 10:00:00');
    registeredCountryUser($this->uz, '2026-12-02 10:00:00');
    registeredCountryUser($this->kz, '2026-12-03 10:00:00');
    User::factory()->create(['created_at' => '2026-12-04 10:00:00']);

    $result = app(AdminDashboardAnalyticsService::class)->registeredUsersByCountry($this->actor, 'all');

    expect($result['total'])->toBe(5)
        ->and($result['rows'])->toBe([
            ['code' => 'UZ', 'count' => 2],
            ['code' => 'KZ', 'count' => 1],
        ])
        ->and($result['unknown'])->toBe(2)
        ->and($result['countries'])->toBe(2);
});

it('applies the selected registration window and rejects arbitrary ranges', function (): void {
    registeredCountryUser($this->uz, '2026-11-01 10:00:00');
    registeredCountryUser($this->kz, '2026-12-05 10:00:00');

    $service = app(AdminDashboardAnalyticsService::class);
    $this->travelTo('2026-12-10 12:00:00');

    expect($service->canonicalRegistrationCountryRange('7d'))->toBe('all')
        ->and($service->registeredUsersByCountry($this->actor, '30d')['rows'])->toBe([
            ['code' => 'KZ', 'count' => 1],
        ]);
});

it('excludes admin users from the registration-country report', function (): void {
    $admin = registeredCountryUser($this->uz, '2026-12-01 10:00:00');
    $admin->givePermissionTo(config('admin.permissions.admin_access'));
    registeredCountryUser($this->kz, '2026-12-01 10:00:00');

    $result = app(AdminDashboardAnalyticsService::class)->registeredUsersByCountry($this->actor, 'all');

    expect($result['total'])->toBe(2)
        ->and($result['rows'])->toBe([
            ['code' => 'KZ', 'count' => 1],
        ]);
});

it('reads a trashed profile as a user without a country', function (): void {
    $user = registeredCountryUser($this->uz, '2026-12-01 10:00:00');
    Profile::query()->where('user_id', $user->getKey())->delete();
    registeredCountryUser($this->kz, '2026-12-01 10:00:00');

    $result = app(AdminDashboardAnalyticsService::class)->registeredUsersByCountry($this->actor, 'all');

    expect($result['rows'])->toBe([['code' => 'KZ', 'count' => 1]])
        ->and($result['unknown'])->toBe(2)
        ->and($result['countries'])->toBe(1);
});
