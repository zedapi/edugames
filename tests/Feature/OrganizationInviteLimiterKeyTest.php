<?php

use App\Enums\OrganizationRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

if (! function_exists('inviteLimiterRequest')) {
    function inviteLimiterRequest(?User $user = null, string $ip = '203.0.113.9'): Request
    {
        $request = Request::create(
            '/uz/dashboard/organization/invites',
            'POST',
            [],
            [],
            [],
            ['REMOTE_ADDR' => $ip],
        );

        $route = Route::getRoutes()->match($request);
        $request->setRouteResolver(fn () => $route);
        $request->setUserResolver(fn () => $user);

        return $request;
    }
}

if (! function_exists('inviteBucketKey')) {
    function inviteBucketKey(Request $request): string
    {
        $limit = (RateLimiter::limiter('org.invites'))($request);

        return (string) $limit->key;
    }
}

it('gives two admins of the same organization one shared invite bucket', function (): void {
    $owner = User::factory()->create();
    $organization = OrganizationTestSupport::organization($owner);
    $admin = User::factory()->create();
    OrganizationTestSupport::member($organization, $admin, [
        'role' => OrganizationRole::Admin->value,
    ]);

    $ownerKey = inviteBucketKey(inviteLimiterRequest($owner));
    $adminKey = inviteBucketKey(inviteLimiterRequest($admin));

    expect($ownerKey)->toBe('org.invites|o'.$organization->getKey())
        ->and($adminKey)->toBe($ownerKey)
        ->and($ownerKey)->not->toContain('u'.$owner->getKey());
});

it('keeps two organizations in separate invite buckets', function (): void {
    $first = OrganizationTestSupport::organization();
    $second = OrganizationTestSupport::organization();

    $firstKey = inviteBucketKey(inviteLimiterRequest($first->owner));
    $secondKey = inviteBucketKey(inviteLimiterRequest($second->owner));

    expect($first->getKey())->not->toBe($second->getKey())
        ->and($firstKey)->toBe('org.invites|o'.$first->getKey())
        ->and($secondKey)->toBe('org.invites|o'.$second->getKey())
        ->and($firstKey)->not->toBe($secondKey);
});

it('falls back to the caller identity when a membership row opens no console', function (): void {
    $organization = OrganizationTestSupport::organization();
    $teacher = User::factory()->create();
    OrganizationTestSupport::member($organization, $teacher);

    $key = inviteBucketKey(inviteLimiterRequest($teacher));

    expect($key)->toBe('org.invites|u'.$teacher->getKey())
        ->and($key)->not->toContain('o'.$organization->getKey());
});

it('keys a guest invite attempt on its address', function (): void {
    $key = inviteBucketKey(inviteLimiterRequest(null, '198.51.100.24'));

    expect($key)->toBe('org.invites|ip|198.51.100.24');
});

it('resolves the invite scope once per request', function (): void {
    $organization = OrganizationTestSupport::organization();
    $request = inviteLimiterRequest($organization->owner);

    $first = inviteBucketKey($request);

    DB::enableQueryLog();
    DB::flushQueryLog();

    $second = inviteBucketKey($request);

    $reads = collect(DB::getQueryLog())
        ->filter(fn (array $query): bool => str_contains($query['query'], 'organization_members'))
        ->count();

    DB::disableQueryLog();

    expect($request->attributes->get('org.invites.scope'))->toBe('o'.$organization->getKey())
        ->and($second)->toBe($first)
        ->and($reads)->toBe(0);
});
