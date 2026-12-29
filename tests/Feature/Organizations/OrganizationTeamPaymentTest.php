<?php

use App\Filament\Resources\Organizations\OrganizationResource;
use App\Filament\Resources\Organizations\Pages\ListOrganizations;
use App\Filament\Resources\Organizations\Pages\ViewOrganization;
use App\Filament\Resources\Organizations\RelationManagers\LicenceReviewsRelationManager;
use App\Jobs\SendLicenceReviewAlertJob;
use App\Models\Organization;
use App\Models\OrganizationBillingProfile;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationLicenceEntry;
use App\Models\OrganizationSubscription;
use App\Models\PaymentIntent;
use App\Models\PaymentTransaction;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Services\Organizations\OrganizationInvoiceService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationQuoteService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(now()->setDate(2026, 12, 29)->setTime(10, 0));
    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
        'organizations.enabled' => true,
    ]);
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();
    OrganizationTestSupport::teamPlan()->forceFill(['is_public' => true])->save();
    Bus::fake([SendLicenceReviewAlertJob::class]);
});

function teamClickCall(PaymentIntent $intent, int $transactionId, ?PaymentTransaction $prepared = null): TestResponse
{
    $payload = [
        'click_trans_id' => $transactionId,
        'service_id' => 'service-1',
        'click_paydoc_id' => $transactionId + 1,
        'merchant_trans_id' => (string) data_get($intent->metadata, 'merchant_reference'),
        'amount' => intdiv((int) $intent->amount_minor, 100),
        'action' => $prepared === null ? 0 : 1,
        'error' => 0,
        'sign_time' => (string) now()->timestamp,
    ];

    if ($prepared !== null) {
        $payload['merchant_prepare_id'] = $prepared->getKey();
    }

    $payload['sign_string'] = signClickWebhook($payload, 'click-secret', $prepared !== null);

    return test()->postJson('/payments/click/webhook', $payload);
}

function teamForm(array $overrides = []): array
{
    return array_merge([
        'seats' => 6,
        'name' => 'Direct School',
        'type' => 'school',
        'region_label' => 'Toshkent',
        'district_label' => 'Chilonzor',
        'contact_phone' => '+998901234567',
        'payment_method' => 'click',
    ], $overrides);
}

function teamInvoiceForm(): array
{
    return teamForm([
        'legal_name' => 'Direct School LLC',
        'tin' => '123456789',
        'vat_registered' => false,
        'bank_name' => 'Ipoteka Bank',
        'bank_mfo' => '00123',
        'bank_account' => '20208000000000000001',
        'legal_address' => 'Toshkent, Chilonzor 1',
        'director_name' => 'Direktor Ismi',
        'billing_phone' => '+998901234567',
        'billing_email' => 'billing@school.test',
    ]);
}

function heldTeamPayment(): OrganizationLicenceEntry
{
    $owner = User::factory()->create();
    $licence = OrganizationTestSupport::licence(OrganizationTestSupport::organization($owner), 6);
    $plan = OrganizationTestSupport::teamPlan();
    $intent = app(CheckoutService::class)->createOrganizationIntent($owner, $licence, $plan, app(OrganizationQuoteService::class)->quote($plan, 4), 'click')['intent'];
    $licence->forceFill(['seats_used' => 5])->save();
    app(CheckoutService::class)->confirmPaid($intent, 'ext-held', []);

    return $licence->entries()->awaitingDecision()->sole();
}

function teamStaff(): User
{
    test()->seed(RolesAndPermissionsSeeder::class);
    $staff = User::factory()->create();
    $staff->assignRole(config('admin.roles.superadmin'));
    test()->actingAs($staff->fresh(), 'admin');
    Filament::setCurrentPanel('admin');

    return $staff->fresh();
}

it('refuses Paynet for a school on both forms and on the server', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 6);

    $this->actingAs(User::factory()->create())
        ->post('/uz/checkout/team', teamForm(['payment_method' => 'paynet']))
        ->assertSessionHasErrors('payment_method');

    $this->actingAs($organization->owner)
        ->post('/uz/dashboard/organization/seats', ['added_seats' => 1, 'payment_method' => 'paynet'])
        ->assertSessionHasErrors('payment_method');

    $plan = OrganizationTestSupport::teamPlan();
    expect(fn () => app(CheckoutService::class)->createOrganizationIntent($organization->owner, $licence, $plan, app(OrganizationQuoteService::class)->quote($plan, 6), 'paynet'))
        ->toThrow(Illuminate\Validation\ValidationException::class);

    expect(PaymentIntent::query()->count())->toBe(0)
        ->and(app(CheckoutService::class)->defaultLicenceProvider())->toBe('click')
        ->and(app(CheckoutService::class)->licenceProviderOptions())->not->toHaveKey('paynet');
});

it('shows a school neither Paynet nor a Paynet choice made for it', function (string $page): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 6);

    $this->actingAs($organization->owner)
        ->get('/uz'.$page)
        ->assertOk()
        ->assertDontSee('value="paynet"', false)
        ->assertSee('value="click"', false);
})->with(['/checkout/team', '/dashboard/organization/billing']);

it('keeps Paynet for a personal plan and takes a school payment already begun by it', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    expect(app(CheckoutService::class)->createIntent($user, 'plus', 'paynet', null)['intent']->provider->code)->toBe('paynet');

    $owner = User::factory()->create();
    $licence = OrganizationTestSupport::licence(OrganizationTestSupport::organization($owner), 6);
    $plan = OrganizationTestSupport::teamPlan();
    $endsAt = $licence->current_period_ends_at->copy();
    $intent = app(CheckoutService::class)->createOrganizationIntent($owner, $licence, $plan, app(OrganizationQuoteService::class)->quote($plan, 6), 'click')['intent'];
    $paynet = App\Models\PaymentProvider::query()->where('code', 'paynet')->value('id');
    $intent->forceFill(['provider_id' => $paynet])->save();
    $intent->payment->forceFill(['provider_id' => $paynet])->save();

    app(CheckoutService::class)->confirmPaid($intent->fresh(), 'ext-paynet', []);

    expect($intent->fresh()->status)->toBe('paid')
        ->and($licence->refresh()->current_period_ends_at->equalTo($endsAt->copy()->addYear()))->toBeTrue();
});

it('counts added seats once, down to a whole soum', function (string $today, string $startsAt, string $endsAt, int $added, int $days, int $yearDays, int $soum): void {
    $this->travelTo(Illuminate\Support\Carbon::parse($today));

    $quote = app(OrganizationQuoteService::class)->addSeatsQuote(
        OrganizationTestSupport::teamPlan(),
        6,
        $added,
        Illuminate\Support\Carbon::parse($startsAt),
        Illuminate\Support\Carbon::parse($endsAt),
    );

    expect([$quote['remaining_days'], $quote['period_days']])->toBe([$days, $yearDays])
        ->and($quote['total_gross_minor'])->toBe($soum * 100)
        ->and($quote['net_minor'] + $quote['vat_minor'])->toBe($quote['total_gross_minor'])
        ->and(array_sum(array_column($quote['seat_parts'], 'total_minor')))->toBe($quote['total_gross_minor']);
})->with([
    'two seats' => ['2026-12-29 10:00:00', '2026-12-27 10:00:00', '2027-12-27 10:00:00', 2, 363, 365, 395_819],
    'one seat in a leap year' => ['2028-10-05 00:00:00', '2028-01-01 00:00:00', '2029-01-01 00:00:00', 1, 88, 366, 47_846],
    'one seat on the first day of a month' => ['2026-12-29 10:00:00', '2026-12-29 10:00:00', '2027-01-29 10:00:00', 1, 31, 365, 16_901],
    'one seat on the first day of two years' => ['2026-12-29 10:00:00', '2026-12-29 10:00:00', '2028-12-29 10:00:00', 1, 731, 365, 398_545],
]);

it('charges a seat added to a month given by our staff for that month alone', function (): void {
    $organization = OrganizationTestSupport::organization();
    $plan = OrganizationTestSupport::teamPlan();
    $licences = app(OrganizationLicenceService::class);
    $licence = $licences->grantByAdmin($organization, $plan, 6, 1, teamStaff());

    expect($licences->seatsQuote($licence, $plan, 1)['total_gross_minor'])->toBe(16_901 * 100);
});

it('takes the money for added seats with an uneven number of days through Click', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 6, [
        'current_period_starts_at' => now()->subDays(2),
        'current_period_ends_at' => now()->subDays(2)->addYear(),
    ]);

    $this->actingAs($organization->owner)
        ->post('/uz/dashboard/organization/seats', ['added_seats' => 2, 'payment_method' => 'click'])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $intent = PaymentIntent::query()->sole();
    expect((int) $intent->amount_minor)->toBe(39_581_900)
        ->and((int) $intent->payment->amount_minor)->toBe(39_581_900);

    teamClickCall($intent, 7001)->assertOk()->assertJsonPath('error', 0);
    $prepared = PaymentTransaction::query()->where('payment_id', $intent->payment->getKey())->sole();
    teamClickCall($intent, 7001, $prepared)->assertOk()->assertJsonPath('error', 0);

    expect($intent->fresh()->status)->toBe('paid')
        ->and((int) $licence->refresh()->seats_paid)->toBe(8);
});

it('shows the sum that is stored', function (): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, 6, [
        'current_period_starts_at' => now()->subDays(2),
        'current_period_ends_at' => now()->subDays(2)->addYear(),
    ]);
    $quoted = $this->actingAs($organization->owner)
        ->withHeaders(['User-Agent' => 'Pest Test Browser', 'X-Requested-With' => 'XMLHttpRequest', 'Origin' => config('app.url'), 'Referer' => config('app.url').'/uz', 'Sec-Fetch-Site' => 'same-origin'])
        ->getJson('/api/v1/organizations/'.$organization->uuid.'/seats/quote?seats=2')
        ->assertOk()
        ->json('data');

    $this->actingAs($organization->owner)->post('/uz/dashboard/organization/seats', ['added_seats' => 2, 'payment_method' => 'click']);

    expect($quoted['total_gross_minor'])->toBe((int) PaymentIntent::query()->sole()->amount_minor);
});

it('answers no to Click for an order that can no longer be applied', function (string $case): void {
    $owner = User::factory()->create();
    $licence = OrganizationTestSupport::licence(OrganizationTestSupport::organization($owner), $case === 'over 99' ? 98 : 6);
    $plan = OrganizationTestSupport::teamPlan();
    $licences = app(OrganizationLicenceService::class);
    $quote = $case === 'next year paid' ? app(OrganizationQuoteService::class)->quote($plan, 6) : $licences->seatsQuote($licence, $plan, 1);
    $intent = app(CheckoutService::class)->createOrganizationIntent($owner, $licence, $plan, $quote, 'click')['intent'];

    match ($case) {
        'next year paid' => $licences->grantByAdmin($licence->organization, $plan, 6, 12, User::factory()->create()),
        'over 99' => $licences->addSeats($licence, $licences->seatsQuote($licence, $plan, 1)),
        'licence ended' => $licences->expire(OrganizationTestSupport::runOut($licence)),
    };

    teamClickCall($intent, 7100)->assertOk()->assertJsonPath('error', -9);

    expect(PaymentTransaction::query()->count())->toBe(0)
        ->and($intent->fresh()->status)->toBe('pending');
})->with(['next year paid', 'over 99', 'licence ended']);

it('takes no second payment for a year already paid', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 6);
    app(OrganizationLicenceService::class)->grantByAdmin($organization, OrganizationTestSupport::teamPlan(), 6, 12, User::factory()->create());
    $until = $licence->refresh()->current_period_ends_at->format('d.m.Y');
    $message = __('organization.errors.next_year_paid', ['date' => $until], 'uz');

    $this->actingAs($organization->owner)
        ->get('/uz/checkout/team')
        ->assertOk()
        ->assertSee($message)
        ->assertDontSee(__('organization.checkout.submit_card', [], 'uz'));

    $this->actingAs($organization->owner)
        ->post('/uz/checkout/team', teamForm())
        ->assertSessionHasErrors(['seats' => $message]);

    expect(PaymentIntent::query()->count())->toBe(0);
});

it('refuses fewer seats than are used before any payment', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 6);
    $licence->forceFill(['seats_used' => 5])->save();

    $this->actingAs($organization->owner)
        ->post('/uz/checkout/team', teamForm(['seats' => 4]))
        ->assertSessionHasErrors(['seats' => __('organization.errors.seats_below_used', ['used' => 5], 'uz')]);

    expect(PaymentIntent::query()->count())->toBe(0);
});

it('offers no second payment while the first is checked', function (): void {
    $entry = heldTeamPayment();
    $organization = $entry->licence->organization;

    $this->actingAs($organization->owner)
        ->post('/uz/checkout/team', teamForm(['seats' => 6]))
        ->assertSessionHasErrors('seats');

    $this->actingAs($organization->owner)
        ->get('/uz/checkout/team')
        ->assertOk()
        ->assertDontSee(__('organization.checkout.submit_card', [], 'uz'));

    expect(PaymentIntent::query()->count())->toBe(1);
});

it('closes every entry to the bank invoice and writes nothing', function (bool $json): void {
    $user = User::factory()->create();
    $call = fn (string $uri, array $data): TestResponse => $json
        ? $this->actingAs($user)->postJson($uri, $data)
        : $this->actingAs($user)->post($uri, $data);

    foreach ([['/uz/checkout/team/select', ['seats' => 6, 'channel' => 'invoice']], ['/uz/checkout/team/invoice', teamInvoiceForm()], ['/uz/checkout/team/invoice', []]] as [$uri, $data]) {
        $response = $call($uri, $data);
        $json
            ? $response->assertStatus(409)->assertJsonPath('message', __('organization.errors.invoice_unavailable', [], 'uz'))
            : $response->assertRedirect('/uz/organizations/enquiry');
    }

    expect(Organization::query()->count())->toBe(0)
        ->and(OrganizationBillingProfile::query()->count())->toBe(0)
        ->and(OrganizationSubscription::query()->count())->toBe(0)
        ->and(OrganizationInvoice::query()->count())->toBe(0);
})->with(['page' => false, 'json' => true]);

it('leads an old invoice choice and the pricing page to the enquiry', function (): void {
    $this->actingAs(User::factory()->create())
        ->withSession(['team_checkout' => ['seats' => 6, 'channel' => 'invoice']])
        ->get('/uz/checkout/team')
        ->assertRedirect('/uz/organizations/enquiry');

    $this->get('/uz/pricing')
        ->assertOk()
        ->assertDontSee('name="channel" value="invoice"', false)
        ->assertSee('/uz/organizations/enquiry', false);
});

it('keeps an issued invoice open to its school after the channel closed', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 6);
    $quote = app(OrganizationQuoteService::class)->quote(OrganizationTestSupport::teamPlan(), 6, OrganizationQuoteService::CHANNEL_INVOICE);

    expect(fn () => app(OrganizationInvoiceService::class)->issue($organization, $licence, $quote))
        ->toThrow(Illuminate\Validation\ValidationException::class);

    OrganizationTestSupport::openInvoices();
    $invoice = app(OrganizationInvoiceService::class)->issue($organization, $licence, $quote);
    app()->forgetInstance(App\Services\Organizations\OrganizationInvoiceAvailability::class);

    $this->actingAs($organization->owner)
        ->get('/uz/dashboard/organization/billing')
        ->assertOk()
        ->assertSee($invoice->number);

    expect($organization->owner->can('view', $invoice->fresh()))->toBeTrue()
        ->and(User::factory()->create()->can('view', $invoice->fresh()))->toBeFalse();
});

it('grants once for two presses and asks before it extends', function (): void {
    teamStaff();
    $organization = OrganizationTestSupport::organization();
    $data = ['plan_id' => OrganizationTestSupport::teamPlan()->getKey(), 'seats' => 6, 'duration_months' => 12, 'grant_key' => 'window-1'];
    $grant = fn (array $form) => Livewire::test(ListOrganizations::class)
        ->callAction(TestAction::make('grantLicence')->table($organization), data: $form);

    $grant($data)->assertHasNoFormErrors();
    $endsAt = $organization->refresh()->currentLicence()->current_period_ends_at->copy();

    $grant($data)->assertHasFormErrors(['extend']);
    $grant($data + ['extend' => true])->assertHasNoFormErrors();
    expect($organization->refresh()->currentLicence()->current_period_ends_at->equalTo($endsAt))->toBeTrue()
        ->and(OrganizationLicenceEntry::query()->count())->toBe(1);

    $grant(['grant_key' => 'window-2', 'extend' => true] + $data)->assertHasNoFormErrors();
    expect($organization->refresh()->currentLicence()->current_period_ends_at->equalTo($endsAt->copy()->addYear()))->toBeTrue();
});

it('gives every grant window a number of its own and says until when', function (): void {
    teamStaff();
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 6);

    $window = Livewire::test(ListOrganizations::class)
        ->mountAction(TestAction::make('grantLicence')->table($organization));

    $window->assertMountedActionModalSee(__('admin.organizations.licence_running', [
        'seats' => 6,
        'date' => $licence->current_period_ends_at->format('d.m.Y'),
        'until' => $licence->current_period_ends_at->copy()->addYear()->format('d.m.Y'),
    ]));

    $other = Livewire::test(ListOrganizations::class)
        ->mountAction(TestAction::make('grantLicence')->table($organization));

    expect($window->get('mountedActions.0.data.grant_key'))->toBeString()->not->toBeEmpty()
        ->and($other->get('mountedActions.0.data.grant_key'))->not->toBe($window->get('mountedActions.0.data.grant_key'));
});

it('lets our staff end a payment under check from the panel', function (string $action, int $years): void {
    $entry = heldTeamPayment();
    $staff = teamStaff();
    $licence = $entry->licence;
    $endsAt = $licence->current_period_ends_at->copy();
    $action === 'returnEntry' && $entry->payment->forceFill(['status' => 'refunded'])->save();

    $list = Livewire::test(LicenceReviewsRelationManager::class, [
        'ownerRecord' => $licence->organization,
        'pageClass' => ViewOrganization::class,
    ])
        ->assertCanSeeTableRecords([$entry])
        ->assertSee(__('organization.errors.seats_below_used', ['used' => 5]))
        ->callAction(TestAction::make($action)->table($entry));

    $list->assertCanNotSeeTableRecords([$entry]);

    expect($entry->refresh()->decided_by_admin_id)->toBe((int) $staff->getKey())
        ->and($entry->status)->toBe($years === 1 ? 'applied' : 'reversed')
        ->and($licence->refresh()->current_period_ends_at->equalTo($endsAt->copy()->addYears($years)))->toBeTrue();
})->with(['Apply' => ['applyEntry', 1], 'Money returned' => ['returnEntry', 0]]);

it('shows the payments under check on the page of the school', function (): void {
    $entry = heldTeamPayment();
    teamStaff();

    $this->get(OrganizationResource::getUrl('view', ['record' => $entry->licence->organization]))
        ->assertOk()
        ->assertSee(__('admin.organizations.review_title'));
});

it('shows that more seats are used than are paid for', function (): void {
    $organization = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($organization, 3);
    $licence->forceFill(['seats_used' => 5])->save();

    $this->actingAs($organization->owner)
        ->get('/uz/dashboard/organization/billing')
        ->assertOk()
        ->assertSee(trans_choice('organization.console.billing.over_used', 2, [], 'uz'));

    teamStaff();
    $this->get(OrganizationResource::getUrl('view', ['record' => $organization]))
        ->assertOk()
        ->assertSee(__('admin.organizations.licence_over_used', ['count' => 2]));
});

it('offers the enquiry instead of a dead button when no method is available', function (): void {
    App\Models\PaymentProvider::query()->where('code', '!=', 'paynet')->update(['is_active' => false]);

    $this->actingAs(User::factory()->create())
        ->get('/uz/checkout/team')
        ->assertOk()
        ->assertSee(__('organization.checkout.no_provider', [], 'uz'))
        ->assertDontSee(__('organization.checkout.submit_card', [], 'uz'));
});

it('reads right for one place and for many', function (string $locale): void {
    $choice = fn (int $count): string => trans_choice('organization.console.billing.over_used', $count, [], $locale);

    expect($choice(1))->toContain('1')->not->toMatch('/\\b1 (more )?(places|Plätze|plazas|мест)\\b/u')->not->toContain('|')
        ->and($choice(5))->toContain('5')->not->toMatch('/\\b5 (more )?(place|Platz|plaza|место)\\b/u')->not->toContain('|');

    if (in_array($locale, ['en', 'uz'], true)) {
        $one = __('admin.organizations.licence_over_used', ['count' => 1], $locale);

        expect(str_replace('1', '5', $one))->toBe(__('admin.organizations.licence_over_used', ['count' => 5], $locale));
    }
})->with(['en', 'uz', 'ru', 'de', 'es']);

it('shows a refused purchase with the way to the payments page and no form', function (bool $underReview): void {
    if ($underReview) {
        $organization = heldTeamPayment()->licence->organization;
    } else {
        $organization = OrganizationTestSupport::organization();
        OrganizationTestSupport::licence($organization, 6);
        app(OrganizationLicenceService::class)->grantByAdmin($organization, OrganizationTestSupport::teamPlan(), 6, 12, User::factory()->create());
    }

    $page = $this->actingAs($organization->owner)->get('/uz/checkout/team')->assertOk()
        ->assertSee('data-purchase-refused', false)
        ->assertSee('/uz/dashboard/organization/billing?organization='.$organization->uuid, false)
        ->assertSee(__('organization.checkout.open_billing', [], 'uz'))
        ->assertDontSee('id="org-name"', false)
        ->assertDontSee('id="org-error-summary"', false);

    $page->assertDontSee(__('organization.pricing.invoice_enquiry', [], 'uz'));

    $this->actingAs($organization->owner)
        ->get('/uz/dashboard/organization/billing?organization='.$organization->uuid)
        ->assertOk();
})->with(['next year paid' => false, 'under review' => true]);

it('leaves out the button for more places when there is no method or no room', function (string $case): void {
    $organization = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($organization, $case === 'no room' ? 99 : 6);

    if ($case === 'no method') {
        App\Models\PaymentProvider::query()->where('code', '!=', 'paynet')->update(['is_active' => false]);
    }

    $html = (string) $this->actingAs($organization->owner)->get('/uz/dashboard/organization/billing')->assertOk()->getContent();
    $form = Illuminate\Support\Str::before(Illuminate\Support\Str::after($html, 'for="added-seats"'), '</form>');

    expect(str_contains($form, 'type="submit"'))->toBe($case === 'open')
        ->and(str_contains($form, 'id="seat-payment-method"'))->toBe($case !== 'no method')
        ->and(str_contains($form, e(__('organization.checkout.no_provider', [], 'uz'))))->toBe($case === 'no method');
})->with(['open', 'no method', 'no room']);
