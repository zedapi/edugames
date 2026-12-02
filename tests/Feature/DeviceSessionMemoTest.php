<?php

use App\Models\User;
use App\Services\Auth\DeviceSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function memoRequestFor(User $user): Request
{
    $request = Request::create('/dashboard', 'GET');
    $session = app('session.store');
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(fn (): User => $user);

    return $request;
}

it('answers repeat current-device reads in one request without re-querying', function (): void {
    $user = User::factory()->create();
    $devices = app(DeviceSessionService::class);
    $request = memoRequestFor($user);

    $devices->syncCurrentSession($request, $user, true, now());

    DB::enableQueryLog();
    DB::flushQueryLog();

    $first = $devices->currentDeviceForRequest($request, $user);
    $second = $devices->currentDeviceForRequest($request, $user);

    $reads = collect(DB::getQueryLog())
        ->filter(fn (array $query): bool => str_contains($query['query'], 'user_devices'))
        ->count();

    DB::disableQueryLog();

    expect($first)->not->toBeNull();
    expect($second?->getKey())->toBe($first?->getKey());
    expect($reads)->toBe(0);
});

it('stops reporting a current device once the current session is revoked', function (): void {
    $user = User::factory()->create();
    $devices = app(DeviceSessionService::class);
    $request = memoRequestFor($user);

    $devices->syncCurrentSession($request, $user, true, now());

    expect($devices->currentDeviceForRequest($request, $user))->not->toBeNull();

    $devices->revokeCurrentSession($request, $user);

    expect($devices->currentDeviceForRequest($request, $user))->toBeNull();
});

it('stops reporting a current device once every session for the user is revoked', function (): void {
    $user = User::factory()->create();
    $devices = app(DeviceSessionService::class);
    $request = memoRequestFor($user);

    $devices->syncCurrentSession($request, $user, true, now());

    expect($devices->currentDeviceForRequest($request, $user))->not->toBeNull();

    $devices->revokeAllSessionsForUser($user);

    expect($devices->currentDeviceForRequest($request, $user))->toBeNull();
});

it('never answers one user with another user\'s device', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $devices = app(DeviceSessionService::class);
    $request = memoRequestFor($owner);

    $devices->syncCurrentSession($request, $owner, true, now());

    expect($devices->currentDeviceForRequest($request, $owner))->not->toBeNull();
    expect($devices->currentDeviceForRequest($request, $other))->toBeNull();
});

it('reports the console seat once per user instance and refuses it to a seatless user', function (): void {
    $user = User::factory()->create();

    DB::enableQueryLog();
    DB::flushQueryLog();

    expect($user->holdsOrganizationConsoleSeat())->toBeFalse();
    expect($user->holdsOrganizationConsoleSeat())->toBeFalse();

    $reads = collect(DB::getQueryLog())
        ->filter(fn (array $query): bool => str_contains($query['query'], 'organization_members'))
        ->count();

    DB::disableQueryLog();

    expect($reads)->toBe(1);
});
