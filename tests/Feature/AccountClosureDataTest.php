<?php

use App\Models\AdminAuditLog;
use App\Models\User;
use App\Services\Auth\AdminUserManagementService;
use App\Services\Profile\AccountDeletionService;
use App\Services\Profile\AccountErasureService;
use Database\Seeders\EducationSeeder;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->seed(PlansSeeder::class);

    config([
        'edugames.account_deletion.enabled' => false,
        'edugames.account_deletion.fingerprint_secret' => 'account-fingerprint-test-secret',
        'edugames.account_deletion.fingerprint_key_version' => 1,
    ]);
});

function closureTopic(?User $owner, string $slug): int
{
    return (int) DB::table('education_topics')->insertGetId([
        'user_id' => $owner?->getKey(),
        'subject_id' => DB::table('education_subjects')->value('id'),
        'name' => $slug,
        'slug' => $slug,
        'is_active' => true,
        'sort_order' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('purges the custom topics of a closed account and keeps the rest of the catalogue', function (): void {
    $this->seed(EducationSeeder::class);
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $own = closureTopic($owner, 'own-topic');
    $others = closureTopic($other, 'other-topic');
    $catalogue = closureTopic(null, 'catalogue-topic');

    app(AccountDeletionService::class)->delete($owner);

    expect(DB::table('education_topics')->whereIn('id', [$own, $others, $catalogue])->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all())
        ->toBe([$others, $catalogue]);
});

it('keeps the cover of a public passage and removes the cover of a private one', function (): void {
    $owner = User::factory()->create();

    $media = fn (string $name): int => (int) DB::table('media_assets')->insertGetId([
        'user_id' => $owner->getKey(),
        'disk' => 'local',
        'path' => 'content/'.$name.'.webp',
        'mime_type' => 'image/webp',
        'kind' => 'image',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $publicCover = $media('public-passage');
    $privateCover = $media('private-passage');

    foreach (['public' => $publicCover, 'private' => $privateCover] as $visibility => $cover) {
        DB::table('reading_passages')->insert([
            'public_id' => (string) Str::uuid(),
            'user_id' => $owner->getKey(),
            'title' => $visibility,
            'language' => 'uz',
            'body' => 'matn',
            'visibility' => $visibility,
            'cover_media_id' => $cover,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    app(AccountDeletionService::class)->delete($owner);

    expect(DB::table('media_assets')->pluck('id')->map(fn ($id): int => (int) $id)->all())->toBe([$publicCover]);
});

function closureReport(User $reporter, User $reported): int
{
    return (int) DB::table('online_game_room_reports')->insertGetId([
        'reporter_user_id' => $reporter->getKey(),
        'reported_user_id' => $reported->getKey(),
        'room_code' => 'ABC123',
        'reason_code' => 'abuse',
    ]);
}

function closureReportIds(): array
{
    return DB::table('online_game_room_reports')->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
}

it('removes the room reports naming a closed account on either side', function (): void {
    [$closing, $other, $third] = User::factory()->count(3)->create()->all();

    closureReport($closing, $other);
    closureReport($other, $closing);
    $unrelated = closureReport($other, $third);

    app(AccountDeletionService::class)->delete($closing);

    expect(closureReportIds())->toBe([$unrelated]);
});

it('keeps the room reports against a restorable account until it is erased', function (): void {
    config(['edugames.account_deletion.enabled' => true]);
    [$closing, $other, $third] = User::factory()->count(3)->create()->all();

    closureReport($closing, $other);
    $against = closureReport($other, $closing);
    $unrelated = closureReport($other, $third);

    app(AccountDeletionService::class)->delete($closing);

    expect(closureReportIds())->toBe([$against, $unrelated]);

    app(AccountErasureService::class)->erase(User::withTrashed()->findOrFail($closing->getKey()));

    expect(closureReportIds())->toBe([$unrelated]);
});

it('refuses to close an account that owns a school and writes nothing', function (): void {
    $owner = User::factory()->create(['password' => Hash::make('oldpass123'), 'registered_via' => 'email']);
    OrganizationTestSupport::organization($owner);

    expect(fn () => app(AccountDeletionService::class)->delete($owner))->toThrow(ValidationException::class);

    $this->actingAs($owner)
        ->withHeaders(trustedBrowserApiHeaders(['X-Locale' => 'en']))
        ->deleteJson('/api/v1/me/account', ['current_password' => 'oldpass123'])
        ->assertStatus(409)
        ->assertJsonPath('code', 'account_delete_organization_owner')
        ->assertJsonPath('message_key', 'profile.account_delete_organization_owner');

    $this->assertAuthenticatedAs($owner);

    expect(User::query()->find($owner->getKey()))->not->toBeNull()
        ->and(DB::table('user_audit_logs')->where('action', 'profile.account.deleted')->count())->toBe(0);
});

it('refuses the admin deletion of a school owner', function (): void {
    $actor = User::factory()->create();
    Role::findOrCreate((string) config('admin.roles.superadmin'), 'web');
    $actor->assignRole((string) config('admin.roles.superadmin'));
    $owner = User::factory()->create();
    OrganizationTestSupport::organization($owner);

    expect(fn () => app(AdminUserManagementService::class)->softDeleteByAdmin($actor->fresh(), $owner))
        ->toThrow(ValidationException::class, __('admin.users.delete_organization_owner_refused'));

    expect(User::query()->find($owner->getKey()))->not->toBeNull();
});

it('redacts identity values in the admin audit log at erasure and keeps the row', function (): void {
    config(['edugames.account_deletion.enabled' => true, 'edugames.account_deletion.window_days' => 30, 'edugames.account_deletion.effective_from' => null]);
    $actor = User::factory()->create();
    $user = User::factory()->create();
    $other = User::factory()->create();

    $row = fn (User $target): AdminAuditLog => AdminAuditLog::query()->create([
        'actor_user_id' => $actor->getKey(),
        'target_user_id' => $target->getKey(),
        'action' => 'user.identity_changed',
        'before' => ['name' => 'Old Name', 'username' => 'oldhandle', 'email' => 'old@example.test', 'email_verified_at' => '2026-01-01T00:00:00+00:00'],
        'after' => ['name' => 'New Name', 'username' => 'newhandle', 'email' => 'new@example.test', 'email_verified_at' => null],
    ]);

    $mine = $row($user);
    $theirs = $row($other);
    $createdAt = $mine->fresh()->created_at;

    app(AccountDeletionService::class)->delete($user);
    $this->travel(31)->days();
    app(AccountErasureService::class)->erase(User::onlyTrashed()->whereKey($user->getKey())->firstOrFail());

    $mine = $mine->fresh();

    expect($mine->before)->toBe(['name' => null, 'username' => null, 'email' => null, 'email_verified_at' => '2026-01-01T00:00:00+00:00'])
        ->and($mine->after)->toBe(['name' => null, 'username' => null, 'email' => null, 'email_verified_at' => null])
        ->and((int) $mine->actor_user_id)->toBe((int) $actor->getKey())
        ->and($mine->action)->toBe('user.identity_changed')
        ->and($mine->created_at->equalTo($createdAt))->toBeTrue()
        ->and($mine->updated_at->equalTo($createdAt))->toBeTrue()
        ->and($theirs->fresh()->before['email'])->toBe('old@example.test');
});
