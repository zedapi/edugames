<?php

use App\Models\AdminAuditLog;
use App\Models\User;
use App\Models\UserAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;

uses(RefreshDatabase::class);

function selfDeletionRow(User $user, ?User $actor = null): void
{
    UserAuditLog::query()->create([
        'user_id' => $user->getKey(),
        'actor_user_id' => ($actor ?? $user)->getKey(),
        'action' => 'profile.account.deleted',
        'created_at' => now(),
    ]);
}

function adminUserRow(User $admin, User $target, string $action): void
{
    AdminAuditLog::query()->create([
        'actor_user_id' => $admin->getKey(),
        'target_user_id' => $target->getKey(),
        'action' => $action,
    ]);
}

function runSelfErasureBackfill(bool $apply): string
{
    Artisan::call('users:backfill-self-erasure', $apply ? ['--apply' => true] : []);

    return Artisan::output();
}

function idsOnLine(string $output, string $label): array
{
    preg_match('/^'.preg_quote($label, '/').':(.*)$/m', $output, $match);

    return array_values(array_filter(array_map('intval', explode(',', trim($match[1] ?? '')))));
}

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-10-01 10:00:00'));

    $this->admin = User::factory()->create();

    $this->proven = User::factory()->create();
    selfDeletionRow($this->proven);
    $this->proven->delete();

    $this->google = User::factory()->create(['registered_via' => 'google']);
    $this->google->delete();

    $this->legacy = User::factory()->create(['registered_via' => 'email']);
    $this->legacy->delete();

    $this->adminDeleted = User::factory()->create();
    adminUserRow($this->admin, $this->adminDeleted, 'user.deleted');
    $this->adminDeleted->delete();

    $this->impersonated = User::factory()->create();
    selfDeletionRow($this->impersonated, $this->admin);
    $this->impersonated->delete();

    $this->restoredThenAdminDeleted = User::factory()->create();
    selfDeletionRow($this->restoredThenAdminDeleted);
    $this->restoredThenAdminDeleted->delete();

    $this->alreadyMarked = User::factory()->create();
    selfDeletionRow($this->alreadyMarked);
    $this->alreadyMarked->forceFill(['self_erased_at' => now()->subSecond()])->save();
    $this->alreadyMarked->delete();

    $this->active = User::factory()->create();
    selfDeletionRow($this->active);

    $this->deletedBeforeOwnRow = User::factory()->create();
    $this->deletedBeforeOwnRow->delete();

    $this->ownThenImpersonated = User::factory()->create();
    selfDeletionRow($this->ownThenImpersonated);

    $this->travel(1)->hours();
    selfDeletionRow($this->deletedBeforeOwnRow);
    selfDeletionRow($this->ownThenImpersonated, $this->admin);
    $this->ownThenImpersonated->delete();
    $this->restoredThenAdminDeleted->restore();
    adminUserRow($this->admin, $this->restoredThenAdminDeleted, 'user.restored');

    $this->travel(1)->hours();
    adminUserRow($this->admin, $this->restoredThenAdminDeleted, 'user.deleted');
    $this->restoredThenAdminDeleted->delete();

    $this->travel(1)->days();
});

function selfErasedAt(User $user): ?string
{
    return User::withTrashed()->whereKey($user->getKey())->toBase()->value('self_erased_at');
}

it('reports the proven and unproven accounts and writes nothing without --apply', function (): void {
    $output = runSelfErasureBackfill(false);

    expect(idsOnLine($output, 'Proven ids'))->toBe([$this->proven->getKey()])
        ->and(idsOnLine($output, 'Unproven Google ids'))->toBe([$this->google->getKey()])
        ->and(idsOnLine($output, 'Unproven other ids'))->toBe([$this->legacy->getKey(), $this->deletedBeforeOwnRow->getKey()])
        ->and($output)->toMatch('/Deleted by an admin \(never marked\)\s*\.*\s*4/');

    foreach ([$this->proven, $this->google, $this->legacy, $this->adminDeleted, $this->impersonated, $this->restoredThenAdminDeleted, $this->active, $this->deletedBeforeOwnRow, $this->ownThenImpersonated] as $user) {
        expect(selfErasedAt($user))->toBeNull();
    }
});

it('marks only the accounts an own deletion row proves, at their deletion time, and never an admin deletion', function (): void {
    $markedBefore = selfErasedAt($this->alreadyMarked);

    runSelfErasureBackfill(true);

    $proven = User::withTrashed()->findOrFail($this->proven->getKey());

    expect($proven->self_erased_at?->equalTo($proven->deleted_at))->toBeTrue()
        ->and($markedBefore)->not->toBeNull()
        ->and(selfErasedAt($this->alreadyMarked))->toBe($markedBefore);

    foreach ([$this->google, $this->legacy, $this->adminDeleted, $this->impersonated, $this->restoredThenAdminDeleted, $this->active, $this->deletedBeforeOwnRow, $this->ownThenImpersonated] as $user) {
        expect(selfErasedAt($user))->toBeNull();
    }
});

it('changes nothing on a second --apply run', function (): void {
    runSelfErasureBackfill(true);

    $snapshot = User::withTrashed()->orderBy('id')->toBase()->pluck('self_erased_at', 'id')->all();

    $this->travel(1)->days();

    $output = runSelfErasureBackfill(true);

    expect(User::withTrashed()->orderBy('id')->toBase()->pluck('self_erased_at', 'id')->all())->toBe($snapshot)
        ->and(idsOnLine($output, 'Proven ids'))->toBe([])
        ->and($output)->toMatch('/Marked now\s*\.*\s*0/');
});
