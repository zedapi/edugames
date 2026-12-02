<?php

use App\Enums\EmailNotificationCategory;
use App\Models\EmailSuppression;
use App\Models\User;
use App\Models\UserEmailPreference;
use App\Models\UserEmailPreferenceEvent;
use App\Services\Auth\AdminUserManagementService;
use App\Services\Notifications\EmailAudienceResolver;
use App\Services\Profile\AccountDeletionService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->superadmin = User::factory()->create();
    $this->superadmin->assignRole(config('admin.roles.superadmin'));
    $this->superadmin = $this->superadmin->fresh();

    $this->target = User::factory()->create();
    $this->target->forceFill(['email_verified_at' => now(), 'is_ban' => false])->save();
    $this->target = $this->target->fresh();
});

function adminUsers(): AdminUserManagementService
{
    return app(AdminUserManagementService::class);
}

function audience(): EmailAudienceResolver
{
    return app(EmailAudienceResolver::class);
}

it('records an admin switching a category back on with the evidence and the administrator who acted', function (): void {
    audience()->unsubscribe(
        $this->target,
        EmailNotificationCategory::Promotions,
        UserEmailPreference::SOURCE_ADMIN,
    );

    $after = adminUsers()->setEmailPreferences(
        $this->superadmin,
        $this->target,
        [EmailNotificationCategory::Promotions->value => true],
        'Signed school form #12',
    );

    $row = UserEmailPreference::query()
        ->where('user_id', $this->target->getKey())
        ->where('category', EmailNotificationCategory::Promotions->value)
        ->firstOrFail();

    expect($after[EmailNotificationCategory::Promotions->value])->toBeTrue()
        ->and($row->source)->toBe(UserEmailPreference::SOURCE_ADMIN)
        ->and($row->note)->toBe('Signed school form #12')
        ->and($row->recorded_by_id)->toBe($this->superadmin->getKey())
        ->and($row->accepted_at)->not->toBeNull()
        ->and(UserEmailPreferenceEvent::query()->where('user_id', $this->target->getKey())->count())->toBe(2);
});

it('refuses to switch a category back on with no evidence', function (): void {
    audience()->unsubscribe(
        $this->target,
        EmailNotificationCategory::Social,
        UserEmailPreference::SOURCE_ADMIN,
    );

    expect(fn () => adminUsers()->setEmailPreferences(
        $this->superadmin,
        $this->target,
        [EmailNotificationCategory::Social->value => true],
        '',
    ))->toThrow(ValidationException::class);

    expect(audience()->allows($this->target->fresh(), EmailNotificationCategory::Social))->toBeFalse();
});

/**
 * A one-click unsubscribe is the account holder's own decision. The preferences
 * row is overwritten in place, so without this guard an administrator could
 * erase that refusal and the audience would silently include them again.
 */
it('refuses to switch a category back on over the account holder own refusal', function (): void {
    audience()->unsubscribe(
        $this->target,
        EmailNotificationCategory::Updates,
        UserEmailPreference::SOURCE_UNSUBSCRIBE_LINK,
    );

    expect(fn () => adminUsers()->setEmailPreferences(
        $this->superadmin,
        $this->target,
        [EmailNotificationCategory::Updates->value => true],
        'Asked us by phone',
    ))->toThrow(ValidationException::class);

    expect(audience()->allows($this->target->fresh(), EmailNotificationCategory::Updates))->toBeFalse();
});

it('always lets an administrator stop mail without evidence', function (): void {
    $after = adminUsers()->setEmailPreferences(
        $this->superadmin,
        $this->target,
        [EmailNotificationCategory::Updates->value => false],
        '',
    );

    expect($after[EmailNotificationCategory::Updates->value])->toBeFalse();
});

it('lets a superadmin set their own preferences', function (): void {
    $after = adminUsers()->setEmailPreferences(
        $this->superadmin,
        $this->superadmin,
        [EmailNotificationCategory::Promotions->value => false],
        '',
    );

    expect($after[EmailNotificationCategory::Promotions->value])->toBeFalse()
        ->and(audience()->allows($this->superadmin->fresh(), EmailNotificationCategory::Promotions))->toBeFalse();
});

it('refuses an actor who may not update the target', function (): void {
    $outsider = User::factory()->create();

    expect(fn () => adminUsers()->setEmailPreferences(
        $outsider->fresh(),
        $this->target,
        [EmailNotificationCategory::Updates->value => false],
        '',
    ))->toThrow(Illuminate\Auth\Access\AuthorizationException::class);
});

/**
 * Three different rules meet here. The preference row is a setting and goes with the
 * account, which is soft-deleted, so without an explicit purge it would outlive the
 * account with its id attached. The suppression must survive — a bounced address may
 * never be mailed again — but keeps only the hash. The event log is evidence, declared
 * append-only and mirroring `user_consents`: it is kept and scrubbed, never deleted,
 * because it is the only record of who opted this address in and on what basis.
 */
it('purges the preference, scrubs the evidence and keeps the suppression as a hash', function (): void {
    audience()->subscribe($this->target, EmailNotificationCategory::Promotions, UserEmailPreference::SOURCE_PROFILE);
    audience()->suppress($this->target->email, EmailSuppression::REASON_BOUNCE);

    $userId = (int) $this->target->getKey();

    UserEmailPreferenceEvent::query()->where('user_id', $userId)->update([
        'ip_hash' => str_repeat('a', 64),
        'locale' => 'uz',
    ]);

    expect(EmailSuppression::query()->where('user_id', $userId)->count())->toBe(1);

    app(AccountDeletionService::class)->delete($this->target->fresh());

    $events = UserEmailPreferenceEvent::query()->where('user_id', $userId)->get();

    expect(UserEmailPreference::query()->where('user_id', $userId)->count())->toBe(0)
        ->and($events)->not->toBeEmpty()
        ->and($events->pluck('ip_hash')->filter()->all())->toBe([])
        ->and($events->pluck('locale')->filter()->all())->toBe([])
        ->and($events->pluck('source')->filter()->all())->not->toBeEmpty()
        ->and(EmailSuppression::query()->count())->toBe(1)
        ->and(EmailSuppression::query()->whereNotNull('user_id')->count())->toBe(0);
});
