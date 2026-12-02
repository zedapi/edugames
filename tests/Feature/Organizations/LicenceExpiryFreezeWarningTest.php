<?php

use App\Enums\SeatStatus;
use App\Models\ContentSet;
use App\Models\Notification;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    Mail::fake();
    config()->set('organizations.enabled', true);
    config()->set('organizations.licence_reminder_days', [7]);
});

function seatedTeacherWithSets(mixed $organization, int $sets): User
{
    $teacher = User::factory()->create();
    OrganizationTestSupport::member($organization, $teacher, ['seat_status' => SeatStatus::Active->value]);

    for ($i = 0; $i < $sets; $i++) {
        ContentSet::query()->create([
            'public_id' => (string) Str::ulid(),
            'uuid' => (string) Str::uuid(),
            'owner_id' => $teacher->getKey(),
            'title' => 'To\'plam '.($i + 1),
            'type' => GameContentService::SET_TYPE,
            'visibility' => 'private',
            'status' => 'published',
            'language' => 'uz',
            'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
        ]);
    }

    return $teacher;
}

/**
 * A licence expiry releases every seat at once, so the administrator is warned
 * with the whole cost: the sets across every seated teacher, counted against the
 * free allowance each of them falls back to (O-98). Both teachers put their sets
 * on one surface, so the expected figure is per teacher and not a pooled one.
 */
it('tells the administrator how many sets across how many teachers freeze', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 5, [
        'current_period_ends_at' => now()->addDays(7)->setTime(12, 0),
        'ends_at' => now()->addDays(7)->setTime(12, 0),
    ]);

    seatedTeacherWithSets($organization, 4);
    seatedTeacherWithSets($organization, 2);

    $this->artisan('organizations:maintain')->assertSuccessful();

    $notification = Notification::query()
        ->where('message_key', 'organization.notifications.licence_expiring_freeze')
        ->latest('id')
        ->first();

    expect($notification)->not->toBeNull()
        // 4 - 1 allowed, plus 2 - 1 allowed.
        ->and($notification->params['sets'])->toBe(4)
        ->and($notification->params['teachers'])->toBe(2)
        ->and($notification->message)->toContain('4');
});

it('keeps the published licence copy when no seated teacher is over the allowance', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 5, [
        'current_period_ends_at' => now()->addDays(7)->setTime(12, 0),
        'ends_at' => now()->addDays(7)->setTime(12, 0),
    ]);

    seatedTeacherWithSets($organization, 1);

    $this->artisan('organizations:maintain')->assertSuccessful();

    $notification = Notification::query()
        ->where('message_key', 'organization.notifications.licence_expiring')
        ->latest('id')
        ->first();

    expect($notification)->not->toBeNull()
        ->and($notification->params)->not->toHaveKey('sets');
});
