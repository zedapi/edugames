<?php

use App\Filament\Resources\Users\Pages\ViewUser;
use App\Models\AdminAuditLog;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Auth\AdminUserManagementService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->superAdmin = User::factory()->create();
    $this->superAdmin->assignRole(config('admin.roles.superadmin'));

    Filament::setCurrentPanel(config('admin.panel.id'));
});

function googleUnlinkTarget(int $links = 2): User
{
    $user = User::factory()->create(['email' => 'teacher@school.example', 'registered_via' => 'google']);

    foreach (range(1, $links) as $index) {
        SocialAccount::query()->create([
            'user_id' => $user->getKey(),
            'provider' => 'google',
            'provider_id' => 'google-sub-'.$index,
            'email' => $user->email,
            'profile' => [],
        ]);
    }

    UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => 'target-session',
        'device_name' => 'Target browser',
        'signed_in_at' => now()->subDay(),
        'last_used_at' => now()->subHour(),
    ]);

    return $user;
}

function googleUnlinkActingAs(object $test, User $actor): void
{
    $test->actingAs($actor, 'admin');
    $test->actingAs($actor);
}

it('lets a super-admin unlink one google link through the confirmation modal and audits only the evidence type', function (): void {
    $target = googleUnlinkTarget();
    $removed = SocialAccount::query()->where('provider_id', 'google-sub-2')->sole();
    googleUnlinkActingAs($this, $this->superAdmin);

    Livewire::test(ViewUser::class, ['record' => $target->getKey()])
        ->assertActionVisible('unlink_google')
        ->mountAction('unlink_google')
        ->fillForm(['social_account_id' => $removed->getKey(), 'evidence_type' => 'telegram_confirmation'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified(__('admin.users.google_unlink.done'));

    expect(SocialAccount::query()->where('user_id', $target->getKey())->pluck('provider_id')->all())->toBe(['google-sub-1'])
        ->and(UserDevice::query()->where('user_id', $target->getKey())->whereNull('revoked_at')->count())->toBe(0);

    expect(AdminAuditLog::query()->count())->toBe(1);

    $log = AdminAuditLog::query()->sole();

    expect($log->action)->toBe('user.google_unlinked')
        ->and((int) $log->actor_user_id)->toBe((int) $this->superAdmin->getKey())
        ->and((int) $log->target_user_id)->toBe((int) $target->getKey())
        ->and($log->before)->toBe(['google_links' => 2])
        ->and($log->after)->toBe(['google_links' => 1])
        ->and($log->context)->toBe([
            'social_account_id' => $removed->getKey(),
            'provider_id_hash' => hash('sha256', 'google-sub-2'),
            'evidence_type' => 'telegram_confirmation',
            'sessions_revoked' => true,
        ]);
});

it('offers exactly the fixed evidence list', function (): void {
    expect(AdminUserManagementService::GOOGLE_UNLINK_EVIDENCE)->toBe([
        'payment_provider_proof',
        'telegram_confirmation',
        'prior_support_thread',
        'private_set_content',
    ]);
});

it('hides the unlink action from an admin who is not a super-admin and refuses the service call', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole(config('admin.roles.admin'));
    $target = googleUnlinkTarget();
    $account = SocialAccount::query()->where('provider_id', 'google-sub-1')->sole();
    googleUnlinkActingAs($this, $admin);

    expect($admin->hasAdminPermission(config('admin.permissions.users_update')))->toBeTrue()
        ->and($admin->hasAdminPermission(config('admin.permissions.audit_view')))->toBeTrue();

    Livewire::test(ViewUser::class, ['record' => $target->getKey()])
        ->assertActionHidden('unlink_google');

    expect(fn () => app(AdminUserManagementService::class)->unlinkGoogleAccount($admin, $target, $account->getKey(), 'telegram_confirmation'))
        ->toThrow(AuthorizationException::class);

    expect(SocialAccount::query()->where('user_id', $target->getKey())->count())->toBe(2)
        ->and(AdminAuditLog::query()->count())->toBe(0);
});

it('shows the unlink action to a super-admin only while the account has a google link', function (array $providers): void {
    $target = User::factory()->create(['registered_via' => 'email']);

    foreach ($providers as $provider) {
        SocialAccount::query()->create([
            'user_id' => $target->getKey(),
            'provider' => $provider,
            'provider_id' => $provider.'-subject',
            'email' => $target->email,
            'profile' => [],
        ]);
    }

    googleUnlinkActingAs($this, $this->superAdmin);

    Livewire::test(ViewUser::class, ['record' => $target->getKey()])
        ->assertActionHidden('unlink_google');
})->with([
    'no link' => [[]],
    'only a link of another provider' => [['telegram']],
]);

it('requires both the google link and the evidence type in the modal', function (string $missing): void {
    $target = googleUnlinkTarget();
    $account = SocialAccount::query()->where('provider_id', 'google-sub-1')->sole();
    googleUnlinkActingAs($this, $this->superAdmin);

    $data = ['social_account_id' => $account->getKey(), 'evidence_type' => 'prior_support_thread'];
    unset($data[$missing]);

    Livewire::test(ViewUser::class, ['record' => $target->getKey()])
        ->mountAction('unlink_google')
        ->fillForm($data)
        ->callMountedAction()
        ->assertHasFormErrors([$missing => 'required']);

    expect(SocialAccount::query()->where('user_id', $target->getKey())->count())->toBe(2)
        ->and(AdminAuditLog::query()->count())->toBe(0);
})->with(['social_account_id', 'evidence_type']);

it('refuses an evidence type outside the fixed list', function (string $evidence): void {
    $target = googleUnlinkTarget();
    $account = SocialAccount::query()->where('provider_id', 'google-sub-1')->sole();

    expect(fn () => app(AdminUserManagementService::class)->unlinkGoogleAccount($this->superAdmin, $target, $account->getKey(), $evidence))
        ->toThrow(ValidationException::class, __('admin.users.google_unlink.evidence_required'));

    expect(SocialAccount::query()->where('user_id', $target->getKey())->count())->toBe(2)
        ->and(AdminAuditLog::query()->count())->toBe(0);
})->with([
    'empty' => [''],
    'a requester statement' => ['requester_statement'],
    'a contact on the disputed domain' => ['school_contact'],
]);

it('refuses a link that belongs to another account or another provider', function (Closure $foreignAccount): void {
    $target = googleUnlinkTarget();
    $account = $foreignAccount($target);

    expect(fn () => app(AdminUserManagementService::class)->unlinkGoogleAccount($this->superAdmin, $target, $account->getKey(), 'private_set_content'))
        ->toThrow(ValidationException::class, __('admin.users.google_unlink.not_found'));

    expect(SocialAccount::query()->whereKey($account->getKey())->exists())->toBeTrue()
        ->and(SocialAccount::query()->where('user_id', $target->getKey())->where('provider', 'google')->count())->toBe(2)
        ->and(AdminAuditLog::query()->count())->toBe(0);
})->with([
    'a google link of another account' => [function (User $target): SocialAccount {
        $other = User::factory()->create();

        return SocialAccount::query()->create([
            'user_id' => $other->getKey(),
            'provider' => 'google',
            'provider_id' => 'google-other-sub',
            'email' => $other->email,
            'profile' => [],
        ]);
    }],
    'a link of another provider on the same account' => [fn (User $target): SocialAccount => SocialAccount::query()->create([
        'user_id' => $target->getKey(),
        'provider' => 'telegram',
        'provider_id' => 'telegram-subject',
        'email' => $target->email,
        'profile' => [],
    ])],
]);

it('lists every google link of the account on the admin view', function (): void {
    $target = googleUnlinkTarget(links: 7);
    googleUnlinkActingAs($this, $this->superAdmin);

    $page = Livewire::test(ViewUser::class, ['record' => $target->getKey()]);

    expect($page->instance()->getRecord()->getAttribute('social_accounts_feed'))->toHaveCount(7);
});

it('lets the new google identity link once support removed the old one', function (): void {
    publishLegalArchive();
    $target = googleUnlinkTarget(links: 1);
    $old = SocialAccount::query()->where('provider_id', 'google-sub-1')->sole();

    app(AdminUserManagementService::class)->unlinkGoogleAccount($this->superAdmin, $target, $old->getKey(), 'payment_provider_proof');

    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'google-access-token',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
        ]),
        'https://www.googleapis.com/oauth2/v3/userinfo' => Http::response([
            'sub' => 'google-new-sub',
            'email' => 'teacher@school.example',
            'email_verified' => true,
            'name' => 'Google Holder',
        ]),
    ]);

    $this->withSession(['auth.google_state' => 'google-state'])
        ->withCookie('locale', 'uz')
        ->get('/auth/google/callback?state=google-state&code=google-code')
        ->assertRedirect('/uz/dashboard');

    $this->assertAuthenticatedAs($target->fresh());

    expect(SocialAccount::query()->where('user_id', $target->getKey())->pluck('provider_id')->all())->toBe(['google-new-sub']);
});

it('signs a super-admin out after they unlink a google link of their own account', function (): void {
    $own = SocialAccount::query()->create([
        'user_id' => $this->superAdmin->getKey(),
        'provider' => 'google',
        'provider_id' => 'google-admin-sub',
        'email' => $this->superAdmin->email,
        'profile' => [],
    ]);
    app()->rebinding('request', function ($app, Request $request): void {
        $request->setLaravelSession($app['session.store']);
    });
    googleUnlinkActingAs($this, $this->superAdmin);

    Livewire::test(ViewUser::class, ['record' => $this->superAdmin->getKey()])
        ->mountAction('unlink_google')
        ->fillForm(['social_account_id' => $own->getKey(), 'evidence_type' => 'prior_support_thread'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertRedirect(Filament::getPanel(config('admin.panel.id'))->getLoginUrl());

    $this->assertGuest();

    expect(SocialAccount::query()->whereKey($own->getKey())->exists())->toBeFalse()
        ->and(AdminAuditLog::query()->pluck('action')->all())->toBe(['user.google_unlinked']);
});

it('opens the unlink modal wide and start-aligned with the warning icon of the other destructive modals', function (): void {
    $target = googleUnlinkTarget();
    googleUnlinkActingAs($this, $this->superAdmin);

    $page = Livewire::test(ViewUser::class, ['record' => $target->getKey()])
        ->mountAction('unlink_google');
    $action = $page->instance()->getMountedAction();
    $ban = $page->instance()->getAction('toggle_ban');

    expect($action->getName())->toBe('unlink_google')
        ->and($action->getModalAlignment())->toBe(Alignment::Start)
        ->and($action->getModalWidth())->toBe(Width::FourExtraLarge)
        ->and($action->getModalIcon())->toBe(Heroicon::OutlinedExclamationTriangle)
        ->and($action->getModalIcon())->toBe($ban->getModalIcon())
        ->and($action->getModalIconColor())->toBe('danger')
        ->and($action->getModalIconColor())->toBe($ban->getModalIconColor());
});

it('lists the google links in the modal in the order and with the labels of the social accounts feed', function (): void {
    $target = User::factory()->create(['registered_via' => 'google']);

    foreach ([['first@school.example', '2025-01-05 08:15:00'], ['second@gmail.example', '2025-06-10 12:30:00'], ['third@gmail.example', '2026-02-20 17:45:00']] as $index => [$email, $createdAt]) {
        $account = SocialAccount::query()->create([
            'user_id' => $target->getKey(),
            'provider' => 'google',
            'provider_id' => 'google-sub-'.$index,
            'email' => $email,
            'profile' => [],
        ]);
        $account->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->save();
    }

    googleUnlinkActingAs($this, $this->superAdmin);

    $page = Livewire::test(ViewUser::class, ['record' => $target->getKey()]);

    $feed = collect($page->instance()->getRecord()->getAttribute('social_accounts_feed'))
        ->map(fn (array $row): string => $row['email'].' · '.$row['created_at']->format('d.m.Y H:i'))
        ->all();
    $ids = SocialAccount::query()->where('user_id', $target->getKey())->orderByDesc('id')->pluck('id')->all();

    expect($feed)->toBe(['third@gmail.example · 20.02.2026 17:45', 'second@gmail.example · 10.06.2025 12:30', 'first@school.example · 05.01.2025 08:15']);

    $page->mountAction('unlink_google')
        ->assertFormFieldExists('social_account_id', fn (Select $field): bool => $field->getOptions() === array_combine($ids, $feed));
});

it('locks the account row before its google link when unlinking, in the order google sign-in takes them', function (): void {
    $target = googleUnlinkTarget();
    $account = SocialAccount::query()->where('provider_id', 'google-sub-1')->sole();

    $reads = [];
    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        if (preg_match('/^select .* from "(users|social_accounts)" where/i', $query->sql, $match) === 1) {
            $reads[] = $match[1];
        }
    });

    app(AdminUserManagementService::class)->unlinkGoogleAccount($this->superAdmin, $target, $account->getKey(), 'telegram_confirmation');

    expect(array_slice(array_values(array_unique($reads)), 0, 2))->toBe(['users', 'social_accounts']);
});
