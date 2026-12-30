<?php

use App\Enums\OrganizationRole;
use App\Filament\Resources\Organizations\OrganizationResource;
use App\Filament\Resources\Organizations\Pages\CreateOrganization;
use App\Filament\Resources\Organizations\Pages\EditOrganization;
use App\Filament\Resources\Organizations\Pages\ListOrganizations;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationMember;
use App\Models\PaymentIntent;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationMetricsService;
use App\Services\Organizations\OrganizationQuoteService;
use App\Services\Organizations\SeatCapacityService;
use App\Services\Organizations\SeatService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(now()->setDate(2026, 12, 29)->setTime(10, 0));
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();
    config()->set('organizations.enabled', true);
    OrganizationTestSupport::teamPlan()->forceFill(['is_public' => true])->save();
});

/**
 * @return array{person: User, works: Organization, own: Organization}
 */
function teacherWithOwnSchool(): array
{
    $person = User::factory()->create();
    $works = OrganizationTestSupport::organization(null, ['name' => 'School A']);
    OrganizationTestSupport::licence($works, 6);
    app(SeatService::class)->activate(OrganizationTestSupport::member($works, $person));

    return ['person' => $person, 'works' => $works, 'own' => OrganizationTestSupport::organization($person, ['name' => 'School B'])];
}

/**
 * @return array<string, mixed>
 */
function purchaseOf(?Organization $school, array $overrides = []): array
{
    return array_merge([
        'seats' => 6,
        'name' => $school->name ?? 'New School',
        'type' => 'school',
        'region_label' => 'Toshkent',
        'district_label' => 'Chilonzor',
        'contact_phone' => '+998901234567',
        'payment_method' => 'click',
        'legal_name' => 'School LLC',
        'tin' => '123456789',
        'vat_registered' => false,
        'bank_name' => 'Ipoteka Bank',
        'bank_mfo' => '00123',
        'bank_account' => '20208000000000000001',
        'legal_address' => 'Toshkent, Chilonzor 1',
        'director_name' => 'Direktor Ismi',
        'billing_phone' => '+998901234567',
        'billing_email' => 'billing@school.test',
    ], $school === null ? [] : ['organization' => $school->uuid], $overrides);
}

it('sells a teacher of one school the licence of their own school and leaves the first alone', function (bool $named): void {
    ['person' => $person, 'works' => $works, 'own' => $own] = teacherWithOwnSchool();
    $untouched = fn (): array => [$works->fresh()->getAttributes(), $works->fresh()->licences()->sole()->getAttributes()];
    $before = $untouched();

    $this->actingAs($person)->get('/uz/checkout/team')->assertOk()
        ->assertViewHas('organization', fn (Organization $school): bool => $school->is($own))
        ->assertSee('name="organization" value="'.$own->uuid.'"', false);

    $form = purchaseOf($own);

    if (! $named) {
        unset($form['organization']);
    }

    $this->actingAs($person)->post('/uz/checkout/team', $form)->assertSessionHasNoErrors()->assertRedirect();

    expect(PaymentIntent::query()->sole()->organization_subscription_id)->toBe($own->licences()->sole()->getKey())
        ->and($untouched())->toBe($before)
        ->and(Organization::query()->count())->toBe(2);

    app(CheckoutService::class)->confirmPaid(PaymentIntent::query()->sole(), 'ext-b', []);

    expect($own->fresh()->currentLicence()?->isUsable())->toBeTrue()
        ->and($untouched())->toBe($before);
})->with(['the page names the school' => true, 'an old page without the field' => false]);

it('lets an administrator pay for a school of another owner while they teach elsewhere', function (): void {
    $person = User::factory()->create();
    $works = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($works, 6);
    app(SeatService::class)->activate(OrganizationTestSupport::member($works, $person));
    $runs = OrganizationTestSupport::organization();
    OrganizationTestSupport::member($runs, $person, ['role' => OrganizationRole::Admin->value]);

    $this->actingAs($person)->get('/uz/checkout/team')->assertOk()
        ->assertViewHas('organization', fn (Organization $school): bool => $school->is($runs));
    $this->actingAs($person)->post('/uz/checkout/team', purchaseOf(null))->assertSessionHasNoErrors();

    expect(PaymentIntent::query()->sole()->organization_subscription_id)->toBe($runs->licences()->sole()->getKey());
});

it('issues the bank invoice for the school the page names', function (): void {
    OrganizationTestSupport::openInvoices();
    ['person' => $person, 'own' => $own] = teacherWithOwnSchool();

    $this->actingAs($person)->post('/uz/checkout/team/invoice', purchaseOf($own))
        ->assertSessionHasNoErrors()
        ->assertRedirect('/uz/dashboard/organization/billing?organization='.$own->uuid);

    expect(OrganizationInvoice::query()->sole()->organization_id)->toBe($own->getKey());
});

it('shows the billing page of their own school to a teacher of another', function (): void {
    ['person' => $person, 'own' => $own, 'works' => $works] = teacherWithOwnSchool();
    OrganizationTestSupport::licence($own, 5);

    $this->actingAs($person)->get('/uz/dashboard/organization/billing')->assertOk()
        ->assertViewHas('organization', fn (Organization $school): bool => $school->is($own));
    $this->actingAs($person)->get('/uz/dashboard/organization/billing?organization='.$works->uuid)->assertForbidden();
    $this->actingAs($person)->get('/uz/dashboard/organization/billing?organization=nobody')->assertNotFound();
});

it('keeps the answer for a person who only works in a school', function (): void {
    $works = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($works, 6);
    $person = User::factory()->create();
    app(SeatService::class)->activate(OrganizationTestSupport::member($works, $person));

    $this->actingAs($person)->get('/uz/checkout/team')->assertForbidden()->assertSee(__('organization.errors.billing_not_allowed', locale: 'uz'));
    $this->actingAs($person)->post('/uz/checkout/team', purchaseOf(null))->assertForbidden();
    $this->actingAs($person)->get('/uz/dashboard/organization/billing')->assertForbidden();

    expect(PaymentIntent::query()->count())->toBe(0)
        ->and(Organization::query()->count())->toBe(1);
});

it('refuses a purchase that names a school the person may not pay for', function (): void {
    ['person' => $person, 'works' => $works] = teacherWithOwnSchool();
    $stranger = OrganizationTestSupport::organization();

    foreach ([$works, $stranger] as $school) {
        $this->actingAs($person)->get('/uz/checkout/team?organization='.$school->uuid)->assertForbidden();
        $this->actingAs($person)->post('/uz/checkout/team', purchaseOf($school))->assertForbidden();
        $this->actingAs($person)->post('/uz/dashboard/organization/seats', [
            'organization' => $school->uuid, 'added_seats' => 1, 'payment_method' => 'click',
        ])->assertForbidden();
    }

    expect(PaymentIntent::query()->count())->toBe(0);
});

it('answers an old page only while there is one school it can mean', function (): void {
    $person = User::factory()->create();
    $first = OrganizationTestSupport::organization($person, ['name' => 'School A']);
    OrganizationTestSupport::licence($first, 5);
    $second = OrganizationTestSupport::organization(null, ['name' => 'School B']);
    OrganizationTestSupport::member($second, $person, ['role' => OrganizationRole::Admin->value]);
    $second->licences()->delete();

    $this->actingAs($person)->from('/uz/checkout/team')->post('/uz/checkout/team', purchaseOf(null))
        ->assertRedirect('/uz/checkout/team')
        ->assertSessionHasErrors(['seats' => __('organization.errors.page_outdated', locale: 'uz')]);

    expect(PaymentIntent::query()->count())->toBe(0);

    $this->actingAs($person)->post('/uz/checkout/team', purchaseOf($second))->assertSessionHasNoErrors();

    expect(PaymentIntent::query()->sole()->organization_subscription_id)->toBe($second->licences()->sole()->getKey());
});

it('adds seats to the school the billing page was rendered for', function (): void {
    $person = User::factory()->create();
    $first = OrganizationTestSupport::organization($person, ['name' => 'School A']);
    OrganizationTestSupport::licence($first, 5);
    $second = OrganizationTestSupport::organization(null, ['name' => 'School B']);
    OrganizationTestSupport::member($second, $person, ['role' => OrganizationRole::Admin->value]);
    $licence = OrganizationTestSupport::licence($second, 7);

    $page = $this->actingAs($person)->get('/uz/dashboard/organization/billing?organization='.$second->uuid)->assertOk();

    expect(substr_count($page->getContent(), 'name="organization" value="'.$second->uuid.'"'))->toBe(2);

    $this->actingAs($person)->post('/uz/dashboard/organization/seats', [
        'organization' => $second->uuid, 'added_seats' => 1, 'payment_method' => 'click',
    ])->assertSessionHasNoErrors();

    expect(PaymentIntent::query()->sole()->organization_subscription_id)->toBe($licence->getKey());
});

it('opens a first school once when a second page has made one meanwhile', function (): void {
    $person = User::factory()->create();

    $this->actingAs($person)->post('/uz/checkout/team', purchaseOf(null))->assertSessionHasNoErrors();
    $this->actingAs($person)->post('/uz/checkout/team', purchaseOf(null, ['name' => 'Second name']))->assertSessionHasNoErrors();

    expect(Organization::query()->sole()->name)->toBe('Second name');
});

it('buys for the school that another page made while this one waited for the person', function (): void {
    $person = User::factory()->create();
    $outermost = DB::connection()->transactionLevel();
    $made = null;
    User::retrieved(function (User $user) use ($person, $outermost, &$made): void {
        if ($made === null && $user->is($person) && DB::connection()->transactionLevel() > $outermost) {
            $made = false;
            $made = OrganizationTestSupport::organization($person);
        }
    });

    $this->actingAs($person)->post('/uz/checkout/team', purchaseOf(null))->assertSessionHasNoErrors();

    expect($made)->toBeInstanceOf(Organization::class)
        ->and(Organization::query()->sole()->is($made))->toBeTrue()
        ->and(PaymentIntent::query()->sole()->organization_subscription_id)->toBe($made->licences()->sole()->getKey());
});

it('tells the teachers of a refunded licence about the refund and gives the seat back when it is paid again', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 6);
    $licences = app(OrganizationLicenceService::class);
    $checkout = app(CheckoutService::class);
    $member = app(SeatService::class)->activate(OrganizationTestSupport::member($organization));
    $licences->expire(OrganizationTestSupport::runOut($licence));

    $pay = function () use ($checkout, $organization, $licence): PaymentIntent {
        $plan = OrganizationTestSupport::teamPlan();
        $intent = $checkout->createOrganizationIntent($organization->owner, $licence, $plan, app(OrganizationQuoteService::class)->quote($plan, 6), 'click')['intent'];

        return $checkout->confirmPaid($intent, 'ext-'.$intent->getKey(), []);
    };
    $intent = $pay();

    expect($member->fresh()->consumesSeat())->toBeTrue();
    $told = Notification::query()->max('id');

    $licences->reverseForPayment($intent->fresh()->payment, 'refund');

    $texts = Notification::query()
        ->where('id', '>', $told)
        ->whereHas('recipients', fn ($recipients) => $recipients->where('user_id', $member->user_id))
        ->pluck('message_key');

    expect($member->fresh()->consumesSeat())->toBeFalse()
        ->and($member->fresh()->seat_released_reason)->toBe(OrganizationMember::RELEASE_LICENCE_REVERSED)
        ->and($texts->all())->toBe(['organization.notifications.licence_refunded']);

    $pay();

    expect($member->fresh()->consumesSeat())->toBeTrue();
});

it('reads one number of used seats in the panel, the figures and the purchase page', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 6);
    app(SeatService::class)->activate(OrganizationTestSupport::member($organization));
    $licence->forceFill(['seats_used' => 5])->save();
    $used = app(SeatCapacityService::class)->numbers($licence->fresh())['used'];

    expect(OrganizationResource::seatsOf($licence->fresh()))->toBe($used.' / 6')
        ->and(app(OrganizationMetricsService::class)->platform())->toMatchArray(['seats_paid' => 6, 'seats_used' => $used]);

    $this->travelTo($licence->current_period_ends_at->copy()->addMinute());

    expect(OrganizationResource::seatsOf($licence->fresh()))->toBe('0 / 0')
        ->and(app(OrganizationMetricsService::class)->platform())->toMatchArray(['seats_paid' => 0, 'seats_used' => 0]);
});

it('never opens a closed school from the panel and asks no question about approval', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $staff = User::factory()->create();
    $staff->assignRole(config('admin.roles.superadmin'));
    $this->actingAs($staff->fresh(), 'admin');
    Filament::setCurrentPanel('admin');
    $closed = OrganizationTestSupport::organization(null, ['status' => Organization::STATUS_CLOSED]);
    $open = OrganizationTestSupport::organization();

    Livewire::test(ListOrganizations::class)
        ->assertActionHidden(TestAction::make('toggleSuspension')->table($closed))
        ->assertActionVisible(TestAction::make('toggleSuspension')->table($open));

    Livewire::test(EditOrganization::class, ['record' => $closed->getRouteKey()])
        ->assertFormFieldHidden('status')
        ->call('save')
        ->assertHasNoFormErrors();
    Livewire::test(CreateOrganization::class)->assertFormFieldDoesNotExist('join_requires_approval');

    expect($closed->fresh()->status)->toBe(Organization::STATUS_CLOSED);

    Organization::query()->whereKey($open->getKey())->update(['status' => Organization::STATUS_CLOSED]);
    OrganizationResource::toggleSuspensionAction()->record($open)->call();

    expect($open->fresh()->status)->toBe(Organization::STATUS_CLOSED);
});
