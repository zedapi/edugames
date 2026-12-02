<?php

use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Mail\Auth\EmailRebindAlertMail;
use App\Models\AdminAuditLog;
use App\Models\TelegramConnection;
use App\Models\User;
use App\Models\UserDevice;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\DeleteAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    config()->set('broadcasting.default', 'null');
    config()->set('session.driver', 'database');
    config()->set('session.table', 'sessions');

    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin, 'admin');
    Filament::setCurrentPanel(config('admin.panel.id'));

    $this->target = User::factory()->create([
        'name' => 'Target Person',
        'username' => 'target_person1',
        'email' => 'owner@example.test',
    ]);
    $this->target->assignRole(config('admin.roles.user'));
});

function seedIdentityAuditSession(User $user): void
{
    $sessionId = 'identity-audit-session-'.$user->getKey();
    $userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/135.0 Safari/537.36';

    DB::table('sessions')->insert([
        'id' => $sessionId,
        'user_id' => $user->getKey(),
        'ip_address' => '10.1.2.3',
        'user_agent' => $userAgent,
        'payload' => 'test-payload',
        'last_activity' => now()->subMinutes(2)->timestamp,
    ]);

    UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => $sessionId,
        'device_name' => 'Chrome 135.0 on Windows',
        'user_agent_hash' => hash('sha256', $userAgent),
        'ip_hash' => hash('sha256', '10.1.2.3'),
        'last_used_at' => now()->subMinutes(2),
    ]);
}

function editTargetEmail(User $target, string $email): void
{
    Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])
        ->fillForm(['email' => $email])
        ->call('save')
        ->assertHasNoFormErrors();
}

it('audits an admin e-mail rewrite with the old and new address', function (): void {
    $this->admin->assignRole(config('admin.roles.superadmin'));
    editTargetEmail($this->target, 'attacker@example.test');

    $log = AdminAuditLog::query()
        ->where('action', 'user.identity_changed')
        ->where('target_user_id', $this->target->getKey())
        ->sole();

    expect((int) $log->actor_user_id)->toBe((int) $this->admin->getKey())
        ->and($log->before['email'])->toBe('owner@example.test')
        ->and($log->after['email'])->toBe('attacker@example.test');
});

it('clears e-mail verification when an admin rewrites the address', function (): void {
    $this->admin->assignRole(config('admin.roles.superadmin'));
    editTargetEmail($this->target, 'attacker@example.test');

    expect($this->target->fresh()->email)->toBe('attacker@example.test')
        ->and($this->target->fresh()->email_verified_at)->toBeNull();
});

it('alerts the previous address when an admin rewrites the e-mail', function (): void {
    $this->admin->assignRole(config('admin.roles.superadmin'));
    Mail::fake();

    editTargetEmail($this->target, 'attacker@example.test');

    Mail::assertQueued(EmailRebindAlertMail::class, fn (EmailRebindAlertMail $mail): bool => $mail->hasTo('owner@example.test')
        && ! $mail->hasTo('attacker@example.test')
        && $mail->maskedEmail === 'a***@example.test');
});

it('revokes the target sessions when an admin rewrites the e-mail', function (): void {
    $this->admin->assignRole(config('admin.roles.superadmin'));
    seedIdentityAuditSession($this->target);

    editTargetEmail($this->target, 'attacker@example.test');

    expect(DB::table('sessions')->where('user_id', $this->target->getKey())->count())->toBe(0)
        ->and(UserDevice::query()->where('user_id', $this->target->getKey())->whereNull('revoked_at')->count())->toBe(0);
});

it('audits admin name and username edits without touching verification or sessions', function (): void {
    seedIdentityAuditSession($this->target);

    Livewire::test(EditUser::class, ['record' => $this->target->getRouteKey()])
        ->fillForm(['name' => 'Renamed Person', 'username' => 'renamed_person1'])
        ->call('save')
        ->assertHasNoFormErrors();

    $log = AdminAuditLog::query()->where('action', 'user.identity_changed')->sole();

    expect($log->before)->toBe(['name' => 'Target Person', 'username' => 'target_person1'])
        ->and($log->after)->toBe(['name' => 'Renamed Person', 'username' => 'renamed_person1'])
        ->and($this->target->fresh()->email_verified_at)->not->toBeNull()
        ->and(DB::table('sessions')->where('user_id', $this->target->getKey())->count())->toBe(1);
});

it('writes nothing when the stored address differs from the form only by case', function (): void {
    $this->admin->assignRole(config('admin.roles.superadmin'));
    Mail::fake();
    seedIdentityAuditSession($this->target);
    $this->target->forceFill(['email' => 'Owner@Example.test'])->save();

    Livewire::test(EditUser::class, ['record' => $this->target->getRouteKey()])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(AdminAuditLog::query()->where('action', 'user.identity_changed')->exists())->toBeFalse()
        ->and($this->target->fresh()->email_verified_at)->not->toBeNull()
        ->and(DB::table('sessions')->where('user_id', $this->target->getKey())->count())->toBe(1);

    Mail::assertNothingQueued();
});

it('audits an admin delete and ends the deleted account sessions and telegram link', function (): void {
    seedIdentityAuditSession($this->target);
    TelegramConnection::query()->create([
        'user_id' => $this->target->getKey(),
        'telegram_user_id' => '700001',
        'telegram_chat_id' => '700001',
        'active_identity' => TelegramConnection::identityKey('700001', '700001'),
        'linked_at' => now(),
    ]);

    Livewire::test(EditUser::class, ['record' => $this->target->getRouteKey()])
        ->callAction(DeleteAction::class);

    expect($this->target->fresh()->trashed())->toBeTrue()
        ->and(AdminAuditLog::query()
            ->where('action', 'user.deleted')
            ->where('actor_user_id', $this->admin->getKey())
            ->where('target_user_id', $this->target->getKey())
            ->exists())->toBeTrue()
        ->and(DB::table('sessions')->where('user_id', $this->target->getKey())->count())->toBe(0)
        ->and(UserDevice::query()->where('user_id', $this->target->getKey())->whereNull('revoked_at')->count())->toBe(0)
        ->and(TelegramConnection::query()->where('user_id', $this->target->getKey())->whereNull('revoked_at')->exists())->toBeFalse()
        ->and(TelegramConnection::query()->where('user_id', $this->target->getKey())->exists())->toBeTrue();
});

it('audits every account a bulk delete removes', function (): void {
    $second = User::factory()->create();
    seedIdentityAuditSession($second);

    Livewire::test(ListUsers::class)
        ->selectTableRecords([$this->target->getKey(), $second->getKey()])
        ->callAction(TestAction::make('delete')->table()->bulk());

    expect($this->target->fresh()->trashed())->toBeTrue()
        ->and($second->fresh()->trashed())->toBeTrue()
        ->and(AdminAuditLog::query()->where('action', 'user.deleted')->pluck('target_user_id')->map(fn ($id): int => (int) $id)->sort()->values()->all())
        ->toBe(collect([(int) $this->target->getKey(), (int) $second->getKey()])->sort()->values()->all())
        ->and(DB::table('sessions')->where('user_id', $second->getKey())->count())->toBe(0);
});

it('audits an admin restore', function (): void {
    $this->target->delete();

    Livewire::test(ListUsers::class)
        ->filterTable('trashed', false)
        ->callAction(TestAction::make('restore')->table($this->target));

    expect($this->target->fresh()->trashed())->toBeFalse()
        ->and(AdminAuditLog::query()
            ->where('action', 'user.restored')
            ->where('actor_user_id', $this->admin->getKey())
            ->where('target_user_id', $this->target->getKey())
            ->exists())->toBeTrue();
});

it('keeps verification and sessions when a superadmin rewrites their own e-mail', function (): void {
    Mail::fake();
    $superadmin = User::factory()->create(['email' => 'boss@example.test']);
    $superadmin->assignRole(config('admin.roles.superadmin'));
    seedIdentityAuditSession($superadmin);
    $this->actingAs($superadmin, 'admin');

    editTargetEmail($superadmin, 'boss-new@example.test');

    $log = AdminAuditLog::query()->where('action', 'user.identity_changed')->sole();

    expect($superadmin->fresh()->email)->toBe('boss-new@example.test')
        ->and($superadmin->fresh()->email_verified_at)->not->toBeNull()
        ->and(DB::table('sessions')->where('user_id', $superadmin->getKey())->count())->toBe(1)
        ->and((int) $log->actor_user_id)->toBe((int) $superadmin->getKey())
        ->and((int) $log->target_user_id)->toBe((int) $superadmin->getKey())
        ->and($log->before['email'])->toBe('boss@example.test')
        ->and($log->after['email'])->toBe('boss-new@example.test')
        ->and(AdminAuditLog::query()->where('action', 'user.roles_changed')->exists())->toBeFalse();

    Mail::assertQueued(EmailRebindAlertMail::class, fn (EmailRebindAlertMail $mail): bool => $mail->hasTo('boss@example.test'));
});
