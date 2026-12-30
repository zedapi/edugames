<?php

use App\Enums\OrganizationRole;
use App\Exceptions\Organizations\SeatConflictException;
use App\Filament\Resources\Organizations\Pages\ListOrganizations;
use App\Jobs\SendLicenceReviewAlertJob;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\OrganizationLicenceEntry;
use App\Models\OrganizationSubscription;
use App\Models\Payment;
use App\Models\PaymentProvider;
use App\Models\User;
use App\Services\Billing\BillingInvariantMonitor;
use App\Services\Billing\CheckoutService;
use App\Services\Organizations\InviteService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationQuoteService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-29 10:00:00'));
    config()->set('organizations.enabled', true);
    $this->seed([PlansSeeder::class, RolesAndPermissionsSeeder::class]);
    activeLocalPaymentProviders();
    Bus::fake([SendLicenceReviewAlertJob::class]);
});

/**
 * @return array{0: Organization, 1: OrganizationSubscription}
 */
function rollbackSchool(int $seats = 6): array
{
    $school = OrganizationTestSupport::organization();
    app(OrganizationLicenceService::class)->grantByAdmin($school, OrganizationTestSupport::teamPlan(), $seats, 12, User::factory()->create());

    return [$school, $school->currentLicence()];
}

function rollbackBuy(OrganizationSubscription $licence, ?int $added = null): Payment
{
    $plan = OrganizationTestSupport::teamPlan();
    $quote = $added === null
        ? app(OrganizationQuoteService::class)->quote($plan, (int) $licence->fresh()->seats_paid)
        : app(OrganizationLicenceService::class)->seatsQuote($licence->fresh(), $plan, $added);
    $intent = app(CheckoutService::class)->createOrganizationIntent($licence->organization->owner, $licence, $plan, $quote, 'click')['intent'];
    app(CheckoutService::class)->confirmPaid($intent, 'ext-'.$intent->getKey(), []);

    return $intent->fresh()->payment;
}

/**
 * What the earlier release writes when it takes money: the payment and the columns alone.
 */
function rollbackSold(OrganizationSubscription $licence, array $columns, array $payment = []): Payment
{
    $sold = (new Payment)->forceFill($payment + [
        'public_id' => 'PAY-OLD-'.Payment::query()->count(),
        'user_id' => $licence->organization->owner_user_id,
        'organization_subscription_id' => $licence->getKey(),
        'provider_id' => PaymentProvider::query()->where('code', 'click')->value('id'),
        'amount_minor' => 39_800_000,
        'currency' => 'UZS',
        'status' => 'paid',
        'paid_at' => now(),
    ]);
    $sold->save();
    $licence->forceFill($columns)->save();

    return $sold;
}

function rollbackJob(): void
{
    foreach ([1, 2] as $ignored) {
        test()->artisan('organizations:maintain')->assertExitCode(0);
    }
}

function rollbackAlerts(): int
{
    return Bus::dispatched(SendLicenceReviewAlertJob::class)->count();
}

function rollbackCounted(string $key = 'organization_rows_left_by_refund'): int
{
    return app(BillingInvariantMonitor::class)->snapshot()[$key];
}

it('keeps the seats an earlier release sold until the next year begins', function (): void {
    [$school, $licence] = rollbackSchool();
    app(OrganizationLicenceService::class)->grantByAdmin($school, OrganizationTestSupport::teamPlan(), 7, 12, User::factory()->create());
    $this->travel(5)->days();
    rollbackSold($licence->refresh(), ['seats_paid' => 8]);
    rollbackJob();

    expect((int) $licence->refresh()->seats_paid)->toBe(8)
        ->and(rollbackAlerts())->toBe(1)
        ->and(rollbackCounted('organization_paid_without_active_licence'))->toBe(1);

    $this->travelTo(Carbon::parse('2027-12-29 10:00:00'));
    rollbackJob();

    expect((int) $licence->refresh()->seats_paid)->toBe(7)
        ->and($licence->isUsable())->toBeTrue()
        ->and($licence->current_period_ends_at->toDateString())->toBe('2028-12-29');
});

it('keeps the seats of a year an earlier release sold ahead, and begins that year', function (): void {
    [, $licence] = rollbackSchool();
    $this->travel(5)->days();
    rollbackSold($licence, [
        'seats_paid' => 8,
        'current_period_starts_at' => now(),
        'current_period_ends_at' => Carbon::parse('2028-12-29 10:00:00'),
        'ends_at' => Carbon::parse('2028-12-29 10:00:00'),
    ]);
    rollbackJob();
    expect((int) $licence->refresh()->seats_paid)->toBe(8)->and(rollbackAlerts())->toBe(1);

    $this->travelTo(Carbon::parse('2027-12-29 10:00:01'));
    rollbackJob();

    expect($licence->refresh()->isUsable())->toBeTrue()
        ->and((int) $licence->seats_paid)->toBe(8)
        ->and($licence->current_period_starts_at->toDateTimeString())->toBe('2027-12-29 10:00:00')
        ->and($licence->current_period_ends_at->toDateString())->toBe('2028-12-29');
});

it('does not open again a licence an earlier release refunded, but begins a paid year', function (bool $nextYear): void {
    $school = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($school, 6, ['status' => 'expired', 'active_organization_id' => null, 'current_period_ends_at' => now()->subDay()]);
    $payment = rollbackBuy($licence);
    $nextYear && rollbackBuy($licence);
    expect($licence->refresh()->isUsable())->toBeTrue();

    $payment->forceFill(['status' => 'refunded', 'refunded_at' => now()])->save();
    $licence->forceFill(['status' => 'cancelled', 'active_organization_id' => null, 'cancelled_at' => now()])->save();
    rollbackJob();

    expect($licence->refresh()->getRawOriginal('status'))->toBe('cancelled')
        ->and(rollbackAlerts())->toBe(1)
        ->and(rollbackCounted())->toBe(1);

    $this->travelTo(Carbon::parse('2027-12-29 10:00:00'));
    rollbackJob();

    expect($licence->refresh()->isUsable())->toBe($nextYear)
        ->and(rollbackAlerts())->toBe(1);
})->with(['with a year ahead' => true, 'alone' => false]);

it('does not bring back added seats an earlier release refunded', function (): void {
    [, $licence] = rollbackSchool();
    $payment = rollbackBuy($licence, 2);
    expect((int) $licence->refresh()->seats_paid)->toBe(8);

    $payment->forceFill(['status' => 'refunded', 'refunded_at' => now()])->save();
    $licence->forceFill(['seats_paid' => 6])->save();
    rollbackJob();

    expect((int) $licence->refresh()->seats_paid)->toBe(6)
        ->and(rollbackAlerts())->toBe(1)
        ->and(rollbackCounted())->toBe(1);

    app(OrganizationLicenceService::class)->addSeats($licence, app(OrganizationLicenceService::class)->seatsQuote($licence, OrganizationTestSupport::teamPlan(), 1));
    expect((int) $licence->refresh()->seats_paid)->toBe(7);
});

it('reads a licence sold again after a refund by the earlier release from its columns', function (): void {
    $licence = OrganizationTestSupport::licence(OrganizationTestSupport::organization(), 6, ['status' => 'expired', 'active_organization_id' => null, 'current_period_ends_at' => now()->subDay()]);
    rollbackBuy($licence)->forceFill(['status' => 'refunded'])->save();
    $this->travel(10)->days();
    rollbackSold($licence->refresh(), ['seats_paid' => 6, 'current_period_starts_at' => now(), 'current_period_ends_at' => now()->addYear(), 'ends_at' => now()->addYear()]);

    expect(app(OrganizationLicenceService::class)->seatsQuote($licence->fresh(), OrganizationTestSupport::teamPlan(), 1)['total_gross_minor'])->toBeGreaterThan(0);
});

it('completes a half-made table on the next run and leaves a whole one alone', function (): void {
    $table = 'organization_licence_entries';
    $migration = require database_path('migrations/2026_12_29_210000_create_organization_licence_entries_table.php');
    $shape = fn (): array => [
        collect(Schema::getIndexes($table))->sortBy('name')->map(fn (array $index): array => [$index['name'], $index['columns'], $index['unique']])->values()->all(),
        collect(Schema::getForeignKeys($table))->sortBy(fn (array $key): string => $key['columns'][0])->map(fn (array $key): array => [$key['columns'], $key['foreign_table'], $key['on_delete']])->values()->all(),
    ];
    $whole = $shape();
    expect($whole[0])->toHaveCount(6)->and($whole[1])->toHaveCount(5);

    Schema::table($table, function (Blueprint $blueprint): void {
        $blueprint->dropUnique('org_lic_entries_payment_unique');
        $blueprint->dropUnique('org_lic_entries_grant_unique');
        $blueprint->dropIndex('org_lic_entries_review_idx');
        $blueprint->dropForeign(['payment_id']);
        $blueprint->dropForeign(['decided_by_admin_id']);
    });
    expect($shape())->not->toBe($whole);

    $migration->up();
    expect($shape())->toBe($whole);

    $migration->up();
    expect($shape())->toBe($whole);
});

it('goes on with the other schools when one fails, and says how many failed', function (string $case): void {
    Exceptions::fake();
    [, $broken] = rollbackSchool();
    [, $healthy] = rollbackSchool();

    match ($case) {
        'advance' => collect([$broken, $healthy])->each->forceFill(['seats_paid' => 5])->each->save(),
        'expire' => collect([$broken, $healthy])->each(fn ($licence) => $licence->entries()->update(['ends_at' => now()->subMinute()]))->each(fn ($licence) => OrganizationTestSupport::runOut($licence)),
        'repair' => collect([$broken, $healthy])->each->forceFill(['seats_used' => 4])->each->save(),
    };
    OrganizationSubscription::updating(fn (OrganizationSubscription $licence) => $licence->is($broken) ? throw new RuntimeException('broken licence') : null);

    $this->artisan('organizations:maintain')->expectsOutputToContain('failed=1')->assertExitCode(0);

    $column = ['advance' => 'seats_paid', 'expire' => 'status', 'repair' => 'seats_used'][$case];
    $expected = ['advance' => 6, 'expire' => 'expired', 'repair' => 1][$case];
    expect($healthy->fresh()->getRawOriginal($column))->toEqual($expected)
        ->and($broken->fresh()->getRawOriginal($column))->not->toEqual($expected);
    Exceptions::assertReported(RuntimeException::class);
})->with(['advance', 'expire', 'repair']);

it('ends the invitations of the past one by one, by their id', function (): void {
    [$school] = rollbackSchool();
    app(InviteService::class)->issue($school, ['a@school.test', 'b@school.test', 'c@school.test'], OrganizationRole::Teacher, $school->owner);
    OrganizationInvite::query()->where('email', '!=', 'c@school.test')->update(['expires_at' => now()->subMinute()]);
    DB::enableQueryLog();

    expect(app(InviteService::class)->expireStale())->toBe(2)
        ->and(OrganizationInvite::query()->where('status', OrganizationInvite::STATUS_PENDING)->sole()->email)->toBe('c@school.test');
    $updates = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => str_starts_with($sql, 'update'));

    expect($updates)->toHaveCount(2)
        ->and($updates->every(fn (string $sql): bool => str_contains($sql, '"organization_invites"."id" = ?')))->toBeTrue();
});

it('gives no licence past the last day a date column can hold', function (): void {
    [$school, $licence] = rollbackSchool();
    $licences = app(OrganizationLicenceService::class);
    $plan = OrganizationTestSupport::teamPlan();
    $licences->grantByAdmin($school, $plan, 6, 120, User::factory()->create());
    $endsAt = $licence->refresh()->current_period_ends_at->toDateString();
    expect($endsAt)->toBe('2037-12-29')
        ->and(fn () => $licences->grantByAdmin($school, $plan, 6, 1, User::factory()->create()))
        ->toThrow(SeatConflictException::class, SeatConflictException::PERIOD_TOO_LONG)
        ->and($licence->refresh()->current_period_ends_at->toDateString())->toBe($endsAt);

    $fresh = OrganizationTestSupport::licence(OrganizationTestSupport::organization(), 6, ['current_period_ends_at' => Carbon::parse('2037-01-05'), 'ends_at' => Carbon::parse('2037-01-05')]);
    expect($licences->purchaseRefusal($fresh, 6, 12)?->reason)->toBe(SeatConflictException::PERIOD_TOO_LONG)
        ->and($licences->purchaseRefusal($fresh, 6, 11))->toBeNull();

    $intent = app(CheckoutService::class)->createOrganizationIntent($fresh->organization->owner, $fresh, $plan, app(OrganizationQuoteService::class)->quote($plan, 6), 'click')['intent'];
    expect($licences->orderRefusal($intent)?->reason)->toBe(SeatConflictException::PERIOD_TOO_LONG);

    foreach (['en', 'uz', 'ru', 'de', 'es'] as $locale) {
        expect(__('organization.errors.period_too_long', ['date' => '31.12.2037'], $locale))->toContain('31.12.2037');
    }
});

it('excuses more used than paid only for what changed in the running period', function (string $case, int $counted): void {
    [, $licence] = rollbackSchool();
    $licence->forceFill(['seats_used' => 9])->save();
    $row = $licence->entries()->sole()->replicate()->forceFill(['kind' => 'seats', 'granted_by_admin_id' => null, 'grant_key' => null]);
    $this->travel(1)->days();
    $row->forceFill(match ($case) {
        'reversed now' => ['status' => 'reversed', 'reversed_at' => now()],
        'ended now' => ['ends_at' => now()],
        'reversed long ago' => ['status' => 'reversed', 'reversed_at' => now()->subYear(), 'ends_at' => now()->addYear()],
        'ended long ago' => ['starts_at' => now()->subYears(2), 'ends_at' => now()->subYear()],
    })->save();

    expect(rollbackCounted('organization_licences_oversold'))->toBe($counted);
})->with([['reversed now', 0], ['ended now', 0], ['reversed long ago', 1], ['ended long ago', 1]]);

it('counts a transfer without a row, and the earlier note only once rows exist', function (): void {
    [, $licence] = rollbackSchool();
    $transfer = rollbackSold($licence, [], ['paid_at' => now()->subDay()]);
    $count = fn (): int => rollbackCounted('organization_paid_without_active_licence');
    expect($count())->toBe(1);

    $transfer->forceFill(['note' => 'organization-grant:licence:'.$licence->getKey()])->save();
    expect($count())->toBe(1);

    OrganizationLicenceEntry::query()->delete();
    expect($count())->toBe(0);
});

it('counts an order an earlier release settled after the rows were written, and no older one', function (string $paidAt, int $counted): void {
    [, $licence] = rollbackSchool();
    $intent = app(CheckoutService::class)->createOrganizationIntent($licence->organization->owner, $licence, OrganizationTestSupport::teamPlan(), app(OrganizationQuoteService::class)->quote(OrganizationTestSupport::teamPlan(), 6), 'click')['intent'];
    $intent->payment->forceFill(['status' => 'paid', 'paid_at' => $paidAt])->save();
    $intent->forceFill(['status' => 'paid'])->save();

    expect(rollbackCounted('organization_paid_without_active_licence'))->toBe($counted);
})->with([['2026-12-29 10:00:01', 1], ['2026-12-28 10:00:00', 0]]);

it('counts a refund that waits for our staff', function (): void {
    $licence = OrganizationTestSupport::licence(OrganizationTestSupport::organization(), 6, ['status' => 'expired', 'active_organization_id' => null, 'current_period_ends_at' => now()->subDay()]);
    $payment = rollbackBuy($licence);
    rollbackBuy($licence);
    $payment->forceFill(['status' => 'refunded'])->save();
    DB::transaction(fn () => app(OrganizationLicenceService::class)->reverseForPayment($payment->fresh(), 'refund'));

    expect($licence->entries()->awaitingDecision()->count())->toBe(1)
        ->and(rollbackCounted('organization_paid_without_active_licence'))->toBe(1)
        ->and(rollbackCounted())->toBe(0);
});

it('seats the owner named by the locked row of the school', function (): void {
    $school = OrganizationTestSupport::organization();
    $member = $school->members()->where('user_id', $school->owner_user_id)->firstOrFail();
    $reads = [];
    DB::listen(function ($query) use (&$reads): void {
        str_contains($query->sql, 'from "organizations"') && $reads[] = $query->sql;
    });
    app(OrganizationLicenceService::class)->grantByAdmin($school, OrganizationTestSupport::teamPlan(), 6, 12, User::factory()->create());

    expect($member->fresh()->hasLiveSeat())->toBeTrue()
        ->and(collect($reads)->filter(fn (string $sql): bool => str_starts_with($sql, 'select "owner_user_id"')))->toBeEmpty();
});

it('lists the schools without a query for each', function (): void {
    $staff = User::factory()->create();
    $staff->assignRole(config('admin.roles.superadmin'));
    $this->actingAs($staff->fresh(), 'admin');
    Filament::setCurrentPanel('admin');
    [, $licence] = rollbackSchool();
    $licence->forceFill(['seats_used' => 2])->save();

    $invites = function (): int {
        $count = 0;
        DB::listen(function ($query) use (&$count): void {
            $count += (int) str_contains($query->sql, 'from "organization_invites"');
        });
        Livewire::test(ListOrganizations::class)->assertSee('2 / 6');

        return $count;
    };

    expect($invites())->toBe(0);

    $licence->forceFill(['current_period_ends_at' => now()->subMinute()])->save();
    Livewire::test(ListOrganizations::class)->assertSee('0 / 0');
});
