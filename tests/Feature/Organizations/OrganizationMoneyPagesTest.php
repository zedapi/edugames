<?php

use App\Enums\OrganizationRole;
use App\Filament\Resources\Organizations\OrganizationResource;
use App\Filament\Resources\Organizations\Pages\ListOrganizations;
use App\Filament\Resources\Organizations\Pages\ViewOrganization;
use App\Filament\Resources\Organizations\RelationManagers\LicenceReviewsRelationManager;
use App\Jobs\SendLicenceReviewAlertJob;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\OrganizationSubscription;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationQuoteService;
use App\Services\Organizations\ReceivedMoney;
use App\Services\Organizations\SeatService;
use App\Support\Money;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo('2026-12-29 10:00:00');
    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'organizations.enabled' => true,
    ]);
    $this->seed(PlansSeeder::class);
    $this->seed(RolesAndPermissionsSeeder::class);
    activeLocalPaymentProviders();
    OrganizationTestSupport::teamPlan()->forceFill(['is_public' => true])->save();
    Bus::fake([SendLicenceReviewAlertJob::class]);
});

function pagesStaff(): User
{
    $staff = User::factory()->create();
    $staff->assignRole(config('admin.roles.superadmin'));

    return $staff->fresh();
}

/**
 * The head takes one of the places with the grant.
 */
function pagesSchool(int $seats = 6, int $used = 1): Organization
{
    $school = OrganizationTestSupport::organization();
    app(OrganizationLicenceService::class)->grantByAdmin($school, OrganizationTestSupport::teamPlan(), $seats, 12, pagesStaff());

    for ($i = 1; $i < $used; $i++) {
        app(SeatService::class)->activate(OrganizationTestSupport::member($school));
    }

    return $school->fresh();
}

function pagesNextYear(Organization $school, int $seats, bool $paid = true): OrganizationSubscription
{
    $money = $paid ? ReceivedMoney::entered(199_000 * $seats, 'bank', '2026-12-29', 'MT-1') : null;

    return app(OrganizationLicenceService::class)->grantByAdmin($school, OrganizationTestSupport::teamPlan(), $seats, 12, pagesStaff(), received: $money);
}

function pagesAddSeat(Organization $school): void
{
    $licence = $school->latestLicence();
    $plan = OrganizationTestSupport::teamPlan();
    $intent = app(CheckoutService::class)->createOrganizationIntent($school->owner, $licence, $plan, app(OrganizationLicenceService::class)->seatsQuote($licence, $plan, 1), 'click')['intent'];
    app(CheckoutService::class)->confirmPaid($intent, 'ext-'.$intent->getKey(), []);
}

function pagesRead(Organization $school, string $path): string
{
    return (string) test()->actingAs($school->owner)->get('/uz'.$path)->assertOk()->getContent();
}

function pagesText(string $key, array $replace = [], string $locale = 'uz'): string
{
    return e(__('organization.'.$key, $replace, $locale));
}

function pagesSummary(int $seats): string
{
    $quote = app(OrganizationQuoteService::class)->quote(OrganizationTestSupport::teamPlan(), $seats);

    return pagesText('checkout.summary', [
        'seats' => $seats,
        'unit' => Money::nonBreaking(Money::formatLocalized((int) $quote['unit_price_minor'])),
        'total' => Money::nonBreaking(Money::formatLocalized((int) $quote['total_gross_minor'])),
    ]);
}

it('opens the form for the next year with the number of the school and not with the one of the pricing page', function (int $chosen, int $shown, bool $raised): void {
    $school = pagesSchool(6, 5);
    $this->actingAs($school->owner)->post('/uz/checkout/team/select', ['seats' => $chosen, 'channel' => 'card']);

    $html = pagesRead($school, '/checkout/team');

    expect($html)->toContain('name="seats" value="'.$shown.'"')
        ->toContain('/uz/dashboard/organization/billing?organization='.$school->uuid)
        ->and(str_contains($html, 'data-seats-raised'))->toBe($raised)
        ->and(str_contains($html, pagesText('checkout.seats_raised', ['chosen' => $chosen, 'seats' => $shown])))->toBe($raised);
})->with([
    'fewer than the school has' => [3, 6, true],
    'more than the school has' => [8, 8, false],
]);

it('takes a smaller next year from the billing page and never one below the used places', function (int $planned, int $shown): void {
    $school = pagesSchool(6, 4);
    $this->actingAs($school->owner)->post('/uz/dashboard/organization/seats', ['organization' => $school->uuid, 'seats_next' => $planned]);
    $this->actingAs($school->owner)->post('/uz/checkout/team/select', ['seats' => 9, 'channel' => 'card']);

    expect(pagesRead($school, '/dashboard/organization/billing'))->toContain('data-pay-next-period')
        ->and(pagesRead($school, '/checkout/team?organization='.$school->uuid))->toContain('name="seats" value="'.$shown.'"');
})->with(['planned' => [5, 5], 'planned below the used' => [3, 4]]);

it('leaves the chosen number to a buyer without a running licence', function (): void {
    $buyer = User::factory()->create();
    $this->actingAs($buyer)->post('/uz/checkout/team/select', ['seats' => 3, 'channel' => 'card']);

    $this->actingAs($buyer)->get('/uz/checkout/team')->assertOk()
        ->assertSee('name="seats" value="3"', false)
        ->assertDontSee('data-seats-raised', false);
});

it('ties the refusal of a forged number to the number on the page', function (): void {
    $school = pagesSchool(6, 5);

    $this->actingAs($school->owner)->from('/uz/checkout/team')->followingRedirects()
        ->post('/uz/checkout/team', [
            'organization' => $school->uuid, 'seats' => 3, 'name' => 'School', 'type' => 'school', 'region_label' => 'Toshkent',
            'district_label' => 'Chilonzor', 'contact_phone' => '+998901234567', 'payment_method' => 'click',
        ])
        ->assertOk()
        ->assertSee('<a href="#org-seats" class="underline underline-offset-2 hover:no-underline">'.pagesText('errors.seats_below_used', ['used' => 5]).'</a>', false)
        ->assertSee('id="org-seats"', false)
        ->assertSee('data-next-period', false);

    expect($school->latestLicence()->entries()->count())->toBe(1);
});

it('offers to pay the next year only while it can be paid', function (string $case, bool $offered): void {
    $school = pagesSchool();

    match ($case) {
        'no method' => PaymentProvider::query()->where('code', '!=', 'paynet')->update(['is_active' => false]),
        'next year paid' => pagesNextYear($school, 4),
        'licence over' => OrganizationTestSupport::runOut($school->latestLicence()),
        default => null,
    };

    expect(str_contains(pagesRead($school, '/dashboard/organization/billing'), 'data-pay-next-period'))->toBe($offered);
})->with([
    'open' => ['open', true],
    'no method' => ['no method', false],
    'next year paid' => ['next year paid', false],
    'licence over' => ['licence over', false],
]);

it('shows the running year with its own places and sum, and the next one on one line', function (bool $paid): void {
    $school = pagesSchool(6);
    pagesAddSeat($school);
    $licence = $school->latestLicence();
    $sum = Money::format((int) $licence->total_price_minor, 'UZS');
    pagesNextYear($school, 4, $paid);

    $html = pagesRead($school, '/dashboard/organization/billing');
    $line = pagesText('console.billing.'.($paid ? 'next_period_paid' : 'next_period_given'), ['seats' => 4, 'date' => '29.12.2027']);

    expect($html)->toContain('29.12.2026 – 29.12.2027')
        ->not->toContain('29.12.2026 – 29.12.2028')
        ->toContain($line)
        ->toContain($sum)
        ->toMatch('/'.preg_quote(pagesText('console.billing.period_seats'), '/').'.{0,400}>7</s')
        ->and(pagesRead($school, '/dashboard/organization'))->toContain($line);

    $this->actingAs(pagesStaff(), 'admin');
    $this->get(OrganizationResource::getUrl('view', ['record' => $school], panel: 'admin'))->assertOk()
        ->assertSee('29.12.2026 – 29.12.2027')
        ->assertDontSee('29.12.2026 – 29.12.2028')
        ->assertSee(__('organization.console.billing.'.($paid ? 'next_period_paid' : 'next_period_given'), ['seats' => 4, 'date' => '29.12.2027']))
        ->assertSee($sum);
})->with(['paid' => true, 'given' => false]);

it('shows no price, no subtitle and no contract link on a page that refuses the next year', function (): void {
    $school = pagesSchool();
    $open = pagesRead($school, '/checkout/team');
    $summary = pagesSummary(6);
    pagesNextYear($school, 6);

    expect($open)->toContain($summary)
        ->and(pagesRead($school, '/checkout/team'))->toContain('data-purchase-refused')
        ->not->toContain($summary)
        ->not->toContain(pagesText('checkout.organization_description'))
        ->not->toContain(pagesText('pricing.invoice_enquiry'));
});

it('tells of places used beyond the paid ones on every page of the school', function (): void {
    $school = pagesSchool(6);
    $school->latestLicence()->forceFill(['seats_used' => 8])->save();

    foreach (['', '/members', '/billing'] as $page) {
        $notice = Str::before(Str::after(pagesRead($school, '/dashboard/organization'.$page), 'data-seats-over-used'), '</div>');

        expect($notice)->toContain(e(trans_choice('organization.console.billing.over_used', 2, [], 'uz')))
            ->and(str_contains($notice, '/dashboard/organization/billing?organization='.$school->uuid))->toBe($page !== '/billing');
    }
});

it('counts the places and names the way out in every language', function (string $locale, string $way): void {
    app()->setLocale($locale);

    expect(trans_choice('organization.console.billing.over_used', 1))->toContain($way)->not->toContain('|')
        ->and(trans_choice('organization.console.billing.over_used', 2))->toContain($way)->not->toContain('|');

    if ($locale === 'de') {
        expect(trans_choice('organization.console.billing.over_used', 1))->toStartWith('1 Platz mehr')
            ->and(trans_choice('organization.console.billing.over_used', 2))->toStartWith('2 Plätze mehr belegt als bezahlt');
    }
})->with([
    ['uz', "o'rin qo'shing"], ['en', 'add places'], ['ru', 'добавьте места'], ['de', 'fügen Sie Plätze hinzu'], ['es', 'añada plazas'],
]);

it('shows the ways out before a refusal and offers no invitation that cannot work', function (): void {
    $school = pagesSchool(3, 3);
    $html = pagesRead($school, '/dashboard/organization/members');

    expect($html)->toContain('data-seat-ways-out')
        ->toContain(pagesText('errors.no_free_seat'))
        ->toContain(pagesText('console.members.invite_admin_only'))
        ->not->toContain('<option value="teacher"')
        ->toContain('<option value="admin"');

    $administrator = OrganizationTestSupport::member($school, attributes: ['role' => OrganizationRole::Admin->value]);
    $this->actingAs($administrator->user)->get('/uz/dashboard/organization/members')->assertOk()
        ->assertSee('data-seat-ways-out', false)
        ->assertDontSee('name="emails_raw"', false);

    expect(pagesRead(pagesSchool(4, 3), '/dashboard/organization/members'))
        ->not->toContain('data-seat-ways-out')
        ->toContain('<option value="teacher"');
});

it('offers to cancel an invitation only while an open one holds a place', function (): void {
    $school = pagesSchool(3, 3);
    $link = 'href="#pending-invites"';
    $invite = fn (string $email) => OrganizationInvite::query()->create([
        'organization_id' => $school->getKey(), 'email' => $email, 'role' => OrganizationRole::Teacher->value, 'token_hash' => hash('sha256', $email),
        'status' => OrganizationInvite::STATUS_PENDING, 'expires_at' => now()->addWeek(), 'invited_by_user_id' => $school->owner_user_id,
    ]);

    expect(pagesRead($school, '/dashboard/organization/members'))->toContain('data-seat-ways-out')->not->toContain($link);

    $invite($school->members()->where('role', OrganizationRole::Teacher->value)->firstOrFail()->user->email);
    expect(pagesRead($school, '/dashboard/organization/members'))->not->toContain($link);

    $invite('new@school.test');
    expect(pagesRead($school, '/dashboard/organization/members'))->toContain($link);
});

it('makes the payment for the next year the main button only in the last thirty days', function (string $day, bool $solid): void {
    $school = pagesSchool();
    $this->travelTo($day);
    $button = Str::before(Str::after(pagesRead($school, '/dashboard/organization/billing'), 'data-pay-next-period'), '>');

    expect(str_contains($button, 'bg-brand-500'))->toBe($solid)
        ->and(str_contains($button, 'border-gray-300'))->toBe(! $solid);
})->with([['2027-11-28 10:00:00', false], ['2027-11-29 10:00:00', true]]);

it('invites a seated teacher as administrator when no place is free, and nobody else', function (): void {
    $school = pagesSchool(3, 3);
    $seated = $school->members()->where('role', OrganizationRole::Teacher->value)->firstOrFail()->user;
    $invite = fn (string $email) => $this->actingAs($school->owner)->from('/uz/dashboard/organization/members')
        ->post('/uz/dashboard/organization/invites', ['organization' => $school->uuid, 'emails' => [$email], 'role' => 'admin']);

    $invite('new@school.test')->assertSessionHasErrors('emails');
    $invite($seated->email)->assertSessionHasNoErrors();

    expect(OrganizationInvite::query()->sole()->email)->toBe($seated->email);
});

it('plans no fewer places than the field allows', function (): void {
    $school = pagesSchool(6);
    $school->latestLicence()->forceFill(['seats_used' => 8, 'seats_next' => 4])->save();

    expect(pagesRead($school, '/dashboard/organization/billing'))->toMatch('/name="seats_next" type="number" min="8" max="99"\s+value="8"/');
});

it('says why no place can be added at the ceiling', function (): void {
    expect(pagesRead(pagesSchool(99), '/dashboard/organization/billing'))
        ->toContain('data-seats-at-limit')
        ->toContain(pagesText('errors.seats_over_limit', ['max' => 99]))
        ->and(pagesRead(pagesSchool(98), '/dashboard/organization/billing'))->not->toContain('data-seats-at-limit');
});

it('ties the refusal of added places to its field and takes the reader to the message', function (): void {
    $school = pagesSchool(98);

    $this->actingAs($school->owner)->from('/uz/dashboard/organization/billing')->followingRedirects()
        ->post('/uz/dashboard/organization/seats', ['organization' => $school->uuid, 'added_seats' => 5, 'payment_method' => 'click'])
        ->assertOk()
        ->assertSee('aria-invalid="true" aria-describedby="added-seats-error"', false)
        ->assertSee('id="added-seats-error"', false)
        ->assertSee('role="alert" tabindex="-1" x-data x-init="$nextTick(() => $el.focus())"', false);
});

it('renews the cards of the school after a decision and after money or a licence is entered', function (): void {
    $school = pagesSchool(6);
    $licence = $school->latestLicence();
    $plan = OrganizationTestSupport::teamPlan();
    $intent = app(CheckoutService::class)->createOrganizationIntent($school->owner, $licence, $plan, app(OrganizationQuoteService::class)->quote($plan, 4), 'click')['intent'];
    $licence->forceFill(['seats_used' => 5])->save();
    app(CheckoutService::class)->confirmPaid($intent, 'ext-held', []);
    $held = $licence->entries()->awaitingDecision()->sole();
    $licence->forceFill(['seats_used' => 0])->save();
    $this->actingAs(pagesStaff(), 'admin');
    Filament::setCurrentPanel('admin');
    app()->setLocale('uz');

    $page = Livewire::test(ViewOrganization::class, ['record' => $school->getRouteKey()])->assertDontSee('29.12.2027 dan');
    Livewire::test(LicenceReviewsRelationManager::class, ['ownerRecord' => $school, 'pageClass' => ViewOrganization::class])
        ->callAction(TestAction::make('applyEntry')->table($held))
        ->assertDispatched(ViewOrganization::LICENCE_CHANGED);
    $page->dispatch(ViewOrganization::LICENCE_CHANGED)->assertSee('29.12.2027 dan');

    Livewire::test(ViewOrganization::class, ['record' => $school->getRouteKey()])
        ->callAction('enterPayment', data: ['entry_id' => $licence->entries()->whereNull('payment_id')->sole()->getKey(), 'received_sum' => 1_000_000, 'received_via' => 'bank', 'received_on' => '2026-12-29'])
        ->assertHasNoFormErrors()
        ->assertDispatched(ViewOrganization::LICENCE_CHANGED);

    $other = OrganizationTestSupport::organization();
    Livewire::test(ListOrganizations::class)
        ->callAction(TestAction::make('grantLicence')->table($other), data: ['plan_id' => $plan->getKey(), 'seats' => 6, 'duration_months' => 12, 'grant_key' => 'w-1'])
        ->assertDispatched(ViewOrganization::LICENCE_CHANGED);
});

it('asks for the sum only where a payment is entered, and says what is missing in words', function (): void {
    $school = pagesSchool(6);
    $entry = $school->latestLicence()->entries()->sole();
    $this->actingAs(pagesStaff(), 'admin');
    Filament::setCurrentPanel('admin');
    app()->setLocale('uz');
    $enter = fn (array $money) => Livewire::test(ViewOrganization::class, ['record' => $school->getRouteKey()])
        ->callAction('enterPayment', data: ['entry_id' => $entry->getKey()] + $money);

    Livewire::test(ViewOrganization::class, ['record' => $school->getRouteKey()])
        ->mountAction('enterPayment')
        ->assertMountedActionModalSee(__('admin.organizations.received_sum_help_required', ['max' => Money::formatLocalized($entry->priceMinor(12))]))
        ->assertMountedActionModalDontSee("Bo'sh qolsa");
    $enter([])->assertHasFormErrors(['received_sum' => __('admin.organizations.received_sum_missing')]);
    $enter(['received_sum' => 1_000_000])->assertHasFormErrors([
        'received_via' => __('admin.organizations.received_via_missing'),
        'received_on' => __('admin.organizations.received_day_missing'),
    ]);
});

it('names the state of a school in the language of the panel', function (string $status, string $key): void {
    $school = OrganizationTestSupport::organization(attributes: ['status' => $status]);
    $this->actingAs(pagesStaff(), 'admin');
    Filament::setCurrentPanel('admin');
    app()->setLocale('uz');

    Livewire::test(ListOrganizations::class)->assertTableColumnFormattedStateSet('status', __('admin.organizations.status_'.$key), $school);
    expect(OrganizationResource::statusLabel($status))->toBe(['active' => 'Faol', 'suspended' => "To'xtatilgan", 'closed' => 'Yopilgan'][$key]);
})->with([['active', 'active'], ['suspended', 'suspended'], ['closed', 'closed']]);

/**
 * @return array<string, mixed>
 */
function pagesSeatSum(string $html): array
{
    preg_match('/x-data="addedSeatsSum\(JSON\.parse\(\'(.*?)\'\)\)"/', $html, $found);

    return json_decode(json_decode('"'.html_entity_decode($found[1] ?? '', ENT_QUOTES).'"') ?? '[]', true) ?? [];
}

it('shows the sum and the end of added places that the order then takes', function (int $added, ?int $nextYear): void {
    $school = pagesSchool(6, 2);

    if ($nextYear !== null) {
        pagesNextYear($school, $nextYear);
    }

    $this->travel(40)->days();
    $html = pagesRead($school, '/dashboard/organization/billing');
    $sum = pagesSeatSum($html);

    expect($html)->toContain('data-added-seats-sum')
        ->and($sum)->toMatchArray(['currency' => "so'm", 'text' => "Jami: :total. O'rinlar :date gacha amal qiladi."])
        ->and($added)->toBeLessThanOrEqual($sum['max']);

    $quote = $this->getJson($sum['url'].'?seats='.$added, trustedBrowserApiHeaders())->assertOk()->json('data');
    $this->post('/uz/dashboard/organization/seats', ['organization' => $school->uuid, 'added_seats' => $added, 'payment_method' => 'click'])->assertSessionHasNoErrors();

    $order = PaymentIntent::query()->sole();
    $endsAt = collect($order->metadata['seat_parts'])->pluck('ends_at')->max();

    expect($quote['total_gross_minor'])->toBe((int) $order->amount_minor)
        ->and($quote['currency'])->toBe($order->currency)
        ->and($added <= $sum['seatsInNext'] ? $sum['nextStartsOn'] : $sum['endsOn'])->toBe(Illuminate\Support\Carbon::parse($endsAt)->format('d.m.Y'));
})->with([
    'one place' => [1, null],
    'seven places' => [7, null],
    'the ninety third' => [93, null],
    'all held by the next year' => [2, 8],
    'some beyond the next year' => [5, 8],
]);

it('asks for no sum where no place can be bought', function (): void {
    expect(pagesRead(pagesSchool(99, 2), '/dashboard/organization/billing'))->not->toContain('addedSeatsSum(JSON')
        ->not->toContain('data-added-seats-sum');
});
