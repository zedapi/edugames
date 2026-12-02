<?php

use App\Models\User;
use App\Services\Admin\AdminAuditLogService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('records a cleared value in before and after instead of dropping the key', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $actor = User::factory()->create();
    $actor->assignRole(config('admin.roles.superadmin'));
    $target = User::factory()->create();

    $log = app(AdminAuditLogService::class)->record(
        $actor,
        $target,
        'settings.updated',
        null,
        before: ['billing.trial_price_minor' => 500000, 'billing.promo_note' => 'Yozgi chegirma'],
        after: ['billing.trial_price_minor' => null, 'billing.promo_note' => ''],
    );

    expect($log->before)->toHaveKeys(['billing.trial_price_minor', 'billing.promo_note'])
        ->and($log->after)->toHaveKeys(['billing.trial_price_minor', 'billing.promo_note'])
        ->and($log->after['billing.trial_price_minor'])->toBeNull()
        ->and($log->after['billing.promo_note'])->toBeNull();
});

it('keeps dropping empty context keys', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $actor = User::factory()->create();
    $actor->assignRole(config('admin.roles.superadmin'));

    $log = app(AdminAuditLogService::class)->record(
        $actor,
        null,
        'settings.updated',
        null,
        context: ['groups' => ['billing'], 'reason' => null, 'note' => ''],
    );

    expect($log->context)->toBe(['groups' => ['billing']]);
});
