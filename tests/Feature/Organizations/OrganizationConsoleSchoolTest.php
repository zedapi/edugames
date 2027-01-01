<?php

use App\Enums\OrganizationRole;
use App\Enums\OrganizationSubscriptionStatus;
use App\Http\Requests\Organizations\StoreOrganizationInvitesRequest;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\PaymentIntent;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Services\Organizations\InviteService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationQuoteService;
use App\Services\Organizations\SeatService;
use App\Support\RecentAuthentication;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo('2027-01-01 10:00:00');
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();
    config()->set('organizations.enabled', true);
    OrganizationTestSupport::teamPlan()->forceFill(['is_public' => true])->save();
});

/**
 * @return array{0: User, 1: Organization, 2: Organization}
 */
function consoleTwoSchools(): array
{
    $head = User::factory()->create();
    $first = OrganizationTestSupport::organization($head, ['name' => 'First School', 'join_code' => 'FIRST234']);
    $second = OrganizationTestSupport::organization($head, ['name' => 'Second School', 'join_code' => 'SECOND34']);
    OrganizationTestSupport::licence($first, 6);
    OrganizationTestSupport::licence($second, 6);

    return [$head, $first, $second];
}

function consolePendingLicence(Organization $school, int $seats = 6): OrganizationSubscription
{
    $plan = OrganizationTestSupport::teamPlan();

    return app(OrganizationLicenceService::class)->createPending($school, $plan, app(OrganizationQuoteService::class)->quote($plan, $seats), 'card');
}

function consoleOrder(OrganizationSubscription $licence, int $seats = 6): PaymentIntent
{
    $plan = OrganizationTestSupport::teamPlan();

    return app(CheckoutService::class)->createOrganizationIntent($licence->organization->owner, $licence, $plan, app(OrganizationQuoteService::class)->quote($plan, $seats), 'click')['intent'];
}

function consolePage(User $person, string $path, ?Organization $school = null): string
{
    $response = test()->actingAs($person)->get('/uz/dashboard/organization'.$path.($school === null ? '' : '?organization='.$school->uuid));

    return html_entity_decode((string) $response->assertOk()->getContent(), ENT_QUOTES);
}

it('offers the licence again on every page of a school that has none running', function (string $case, string $heading, string $path): void {
    $school = OrganizationTestSupport::organization();
    $teacher = OrganizationTestSupport::member($school, null, ['seat_released_reason' => 'licence_expired', 'seat_released_at' => now()->subDay()]);

    match ($case) {
        'never bought' => null,
        'order ran out' => consoleOrder(consolePendingLicence($school))->forceFill(['status' => 'expired'])->save(),
        'ended' => OrganizationTestSupport::licence($school, 6, ['status' => 'expired', 'active_organization_id' => null, 'current_period_ends_at' => '2026-12-30 10:00:00']),
        'ended, new order ran out' => tap(
            OrganizationTestSupport::licence($school, 6, ['status' => 'expired', 'active_organization_id' => null, 'current_period_ends_at' => '2026-12-30 10:00:00']),
            fn () => consoleOrder(consolePendingLicence($school))->forceFill(['status' => 'expired'])->save(),
        ),
        'paid back' => OrganizationTestSupport::licence($school, 6, ['status' => OrganizationSubscriptionStatus::Cancelled->value, 'active_organization_id' => null, 'cancelled_at' => now()->subMonth(), 'current_period_ends_at' => '2026-12-30 10:00:00']),
    };

    $html = consolePage($school->owner, $path);

    expect($html)->toContain('>'.$heading.'</h2>')
        ->toContain('href="/uz/pricing?for=team&organization='.$school->uuid.'"')
        ->not->toContain('name="emails_raw"')
        ->not->toContain("prefillInvite('".$teacher->user->email)
        ->not->toContain(__('billing.result.school.pending'));
})->with([
    'never bought' => ['never bought', "Litsenziya yo'q"],
    'order ran out' => ['order ran out', "Litsenziya yo'q"],
    'ended' => ['ended', 'Litsenziya 30.12.2026 da tugadi'],
    'ended, new order ran out' => ['ended, new order ran out', 'Litsenziya 30.12.2026 da tugadi'],
    'paid back' => ['paid back', "Litsenziya yo'q"],
])->with(['overview' => '', 'billing' => '/billing', 'members' => '/members']);

it('invites nobody to pay twice while an order is open or money is checked', function (string $case, string $path): void {
    $school = OrganizationTestSupport::organization();
    $licence = consolePendingLicence($school);
    $order = consoleOrder($licence);

    if ($case === 'held') {
        $school->forceFill(['status' => 'suspended'])->save();
        app(CheckoutService::class)->confirmPaid($order, 'ext-held', []);
        $school->forceFill(['status' => 'active'])->save();
    }

    expect(consolePage($school->owner, $path))->toContain(__($case === 'held' ? 'organization.console.renewal_awaiting_review' : 'billing.result.school.pending'))
        ->not->toContain('/uz/pricing?for=team&organization=')
        ->not->toContain('name="emails_raw"');
})->with(['open', 'held'])->with(['overview' => '', 'billing' => '/billing', 'members' => '/members']);

it('keeps the invitation form while the licence runs', function (): void {
    [$head, $first] = consoleTwoSchools();
    $teacher = OrganizationTestSupport::member($first);

    expect(consolePage($head, '/members', $first))->toContain('name="emails_raw"')
        ->toContain('prefillInvite(')
        ->not->toContain('data-no-licence');
});

it('sells the school whose page led to the prices and not the first one', function (): void {
    [$head, , $second] = consoleTwoSchools();
    $second->licences()->sole()->forceFill(['status' => 'expired', 'active_organization_id' => null, 'current_period_ends_at' => now()->subDay()])->save();

    preg_match('/href="([^"]*\/pricing\?for=team[^"]*)"/', consolePage($head, '/billing', $second), $buy);
    $prices = (string) $this->get($buy[1])->assertOk()->getContent();
    expect($prices)->toContain('name="organization" value="'.$second->uuid.'"');

    $page = $this->post('/uz/checkout/team/select', ['seats' => 9, 'channel' => 'card', 'organization' => $second->uuid])
        ->assertRedirect('/uz/checkout/team?organization='.$second->uuid);
    $this->get($page->headers->get('Location'))->assertOk()
        ->assertViewHas('organization', fn (Organization $school): bool => $school->is($second))
        ->assertSee('name="seats" value="9"', false);

    $this->get('/uz/pricing?for=team&organization=%22%3E%3Cb%3E')->assertOk()->assertDontSee('name="organization"', false);
});

it('opens, names and links the school its address names on every page of the console', function (string $path): void {
    [$head, $first, $second] = consoleTwoSchools();

    foreach ([[$first, $second], [$second, $first]] as [$named, $other]) {
        $html = consolePage($head, $path, $named);
        $shown = Str::between($html, '<div class="dashboard-page', '</section>');

        expect($html)->toMatch('/data-organization-name>'.$named->name.'</')
            ->and($shown)->not->toContain($other->uuid)
            ->not->toContain($other->name);

        foreach (['', '/members', '/usage', '/billing'] as $tab) {
            expect($html)->toContain('href="/uz/dashboard/organization'.$tab.'?organization='.$named->uuid.'"');
        }
    }
})->with(['overview' => '', 'members' => '/members', 'usage' => '/usage', 'billing' => '/billing']);

it('downloads the use of the school the page names', function (): void {
    [$head, $first, $second] = consoleTwoSchools();
    $teacher = User::factory()->create(['name' => 'Teacher Of Second']);
    app(SeatService::class)->activate(OrganizationTestSupport::member($second, $teacher));

    expect(consolePage($head, '/usage', $second))->toMatch('/href="[^"]*\/usage\/export\?organization='.$second->uuid.'"/')
        ->and($this->get('/uz/dashboard/organization/usage/export?organization='.$second->uuid)->assertOk()->streamedContent())->toContain('Teacher Of Second')
        ->and($this->get('/uz/dashboard/organization/usage/export?organization='.$first->uuid)->assertOk()->streamedContent())->not->toContain('Teacher Of Second');
});

it('opens no school and tells no name for an address that is foreign, unknown or malformed', function (string $path): void {
    [$head] = consoleTwoSchools();
    $foreign = OrganizationTestSupport::organization(null, ['name' => 'Foreign School']);
    OrganizationTestSupport::licence($foreign, 6);
    $works = OrganizationTestSupport::organization(null, ['name' => 'Workplace']);
    OrganizationTestSupport::licence($works, 6);
    app(SeatService::class)->activate(OrganizationTestSupport::member($works, $head));
    $at = fn (string $query) => $this->actingAs($head)->get('/uz/dashboard/organization'.$path.'?organization'.$query);

    $at('='.$foreign->uuid)->assertStatus($path === '' ? 404 : 403)->assertDontSee('Foreign School');
    $at('='.Str::uuid())->assertNotFound();
    $at('=no-such-school')->assertNotFound();
    $at('=')->assertNotFound();
    $at('[]=x')->assertNotFound();

    $path === ''
        ? $at('='.$works->uuid)->assertOk()->assertSee('Workplace')->assertDontSee('/organization/members')
        : $at('='.$works->uuid)->assertForbidden()->assertDontSee('Workplace');
})->with(['overview' => '', 'members' => '/members', 'usage' => '/usage', 'export' => '/usage/export', 'billing' => '/billing']);

it('returns to the page of the named school after an act on it', function (): void {
    [$head, , $second] = consoleTwoSchools();
    $member = app(SeatService::class)->activate(OrganizationTestSupport::member($second));
    $page = '/uz/dashboard/organization/members?organization='.$second->uuid;
    $this->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp]);
    $this->actingAs($head)->get($page)->assertOk();

    $this->post('/uz/dashboard/organization/invites', ['organization' => $second->uuid, 'emails' => ['new@school.test']])->assertRedirect($page);
    $this->patch('/uz/dashboard/organization/members/'.$member->id, ['seat_action' => 'suspend'])->assertRedirect($page);
    $this->get($page)->assertOk()->assertSee('new@school.test');
});

it('leads into the school that was joined and not into the first one', function (): void {
    [$head, , $second] = consoleTwoSchools();
    $third = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($third, 6);
    $invite = app(InviteService::class)->issue($third, [$head->email], OrganizationRole::Teacher, $third->owner)[0];

    $this->actingAs($head)->post('/uz/organizations/join/'.$invite['token'])->assertRedirect('/uz/dashboard/organization?organization='.$third->uuid);
    $this->actingAs($head)->post('/uz/organizations/join', ['join_code' => $second->join_code])->assertRedirect('/uz/dashboard/organization?organization='.$second->uuid);
    $this->actingAs($head)->get('/uz/dashboard')->assertOk()->assertSee('href="/uz/dashboard/organization?organization='.$third->uuid.'"', false);
});

it('leads to the console of the school an order without an address of a provider was made for', function (): void {
    [$head, , $second] = consoleTwoSchools();
    $this->partialMock(CheckoutService::class, fn ($checkout) => $checkout->shouldReceive('createOrganizationIntent')->once()->andReturn(['checkout' => []]));

    $this->actingAs($head)->post('/uz/checkout/team', [
        'organization' => $second->uuid, 'seats' => 6, 'name' => 'Second School', 'type' => 'school', 'region_label' => 'Toshkent',
        'district_label' => 'Chilonzor', 'contact_phone' => '+998901234567', 'payment_method' => 'click',
    ])->assertSessionHasNoErrors()->assertRedirect('/uz/dashboard/organization?organization='.$second->uuid);
});

it('names the field of an empty invitation in the language of the page', function (string $locale, string $words): void {
    [$head, $first] = consoleTwoSchools();

    $this->actingAs($head)->from('/'.$locale.'/dashboard/organization/members')
        ->post('/'.$locale.'/dashboard/organization/invites', ['organization' => $first->uuid, 'emails_raw' => ''])
        ->assertSessionHasErrors(['emails' => $words]);

    app()->setLocale($locale);
    expect((new StoreOrganizationInvitesRequest)->attributes())->toHaveKeys(['emails', 'emails.*', 'role']);
})->with([
    ['uz', 'E-pochta majburiy.'],
    ['ru', 'Поле E-mail обязательно.'],
    ['en', 'The E-mail field is required.'],
    ['de', 'Das Feld E-Mail ist erforderlich.'],
    ['es', 'El campo Correo es obligatorio.'],
]);

it('keeps the sum of added places in one live region that is never hidden', function (): void {
    [$head, $first] = consoleTwoSchools();
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="utf-8">'.$this->actingAs($head)->get('/uz/dashboard/organization/billing?organization='.$first->uuid)->assertOk()->getContent());
    $read = new DOMXPath($document);
    $region = $read->query('//*[@id="added-seats-sum"]')->item(0);

    expect($region?->getAttribute('aria-live'))->toBe('polite')
        ->and($read->query('ancestor-or-self::*[@x-show or @x-cloak or @hidden]', $region)->length)->toBe(0)
        ->and($read->query('.//*[@x-text="sum" and not(@x-show)]', $region)->length)->toBe(1)
        ->and($read->query('//form[@x-data]//button[@type="submit" and @aria-describedby="added-seats-sum"]')->length)->toBe(1);
});
