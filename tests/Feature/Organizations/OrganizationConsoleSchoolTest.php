<?php

use App\Enums\OrganizationRole;
use App\Enums\OrganizationSubscriptionStatus;
use App\Http\Requests\Organizations\StoreOrganizationInvitesRequest;
use App\Mail\Organizations\OrganizationEventMail;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\PaymentIntent;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Services\Organizations\InviteService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationNotificationService;
use App\Services\Organizations\OrganizationQuoteService;
use App\Services\Organizations\SeatService;
use App\Support\RecentAuthentication;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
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
        ->not->toContain(__('organization.console.order_open'));
})->with([
    'never bought' => ['never bought', "Litsenziya yo'q"],
    'order ran out' => ['order ran out', "Litsenziya yo'q"],
    'ended' => ['ended', 'Litsenziya 30.12.2026 da tugadi'],
    'ended, new order ran out' => ['ended, new order ran out', 'Litsenziya 30.12.2026 da tugadi'],
    'paid back' => ['paid back', "Litsenziya yo'q"],
])->with(['overview' => '', 'billing' => '/billing', 'members' => '/members']);

it('tells of an unfinished order in every language and keeps the way to buy', function (string $locale, string $paid, string $unpaid, string $path): void {
    $school = OrganizationTestSupport::organization();
    consoleOrder(consolePendingLicence($school));

    $html = html_entity_decode((string) $this->actingAs($school->owner)->get('/'.$locale.'/dashboard/organization'.$path.'?organization='.$school->uuid)->assertOk()->getContent(), ENT_QUOTES);

    expect($html)->toContain($paid)
        ->toContain($unpaid)
        ->toContain('href="/'.$locale.'/pricing?for=team&organization='.$school->uuid.'"')
        ->not->toContain(__('billing.result.school.pending', [], $locale))
        ->not->toContain(__('organization.console.overview.no_licence_description', [], $locale))
        ->not->toContain('name="emails_raw"');
})->with([
    ['uz', "To'lagan bo'lsangiz, bir necha daqiqa kuting va qayta to'lamang.", "To'lamagan bo'lsangiz, davom eting."],
    ['ru', 'Если вы уже оплатили, подождите несколько минут и не платите ещё раз.', 'Если не оплатили, продолжайте.'],
    ['en', 'If you have paid, wait a few minutes and do not pay again.', 'If you have not paid, continue.'],
    ['de', 'Wenn Sie bezahlt haben, warten Sie einige Minuten und zahlen Sie nicht noch einmal.', 'Wenn Sie nicht bezahlt haben, fahren Sie fort.'],
    ['es', 'Si ya pagó, espere unos minutos y no pague de nuevo.', 'Si no ha pagado, continúe.'],
])->with(['overview' => '', 'billing' => '/billing', 'members' => '/members']);

it('leads on from an unfinished order and to the payments made', function (string $locale, string $continue, string $history, string $buy, string $path): void {
    $school = OrganizationTestSupport::organization();
    consoleOrder(consolePendingLicence($school));
    $ended = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($ended, 6, ['status' => 'expired', 'active_organization_id' => null, 'current_period_ends_at' => '2026-12-30 10:00:00']);
    $ways = function (Organization $school) use ($locale, $path): array {
        $html = html_entity_decode((string) $this->actingAs($school->owner)->get('/'.$locale.'/dashboard/organization'.$path)->assertOk()->getContent(), ENT_QUOTES);
        preg_match_all('/<a href="([^"]+)".*?<\/svg>(.*?)<\/a>/s', Str::between($html, 'data-no-licence>', '</div>'), $links);

        return array_combine($links[1], array_map(trim(...), $links[2]));
    };

    expect($ways($school))->toBe(['/'.$locale.'/pricing?for=team&organization='.$school->uuid => $continue, '/'.$locale.'/payments' => $history])
        ->and($ways($ended))->toBe(['/'.$locale.'/pricing?for=team&organization='.$ended->uuid => $buy]);
})->with([
    ['uz', 'Davom etish', "To'lovlar tarixi", 'Sotib olish'],
    ['ru', 'Продолжить', 'История оплат', 'Купить'],
    ['en', 'Continue', 'Payment history', 'Buy'],
    ['de', 'Fortfahren', 'Zahlungsverlauf', 'Kaufen'],
    ['es', 'Continuar', 'Historial de pagos', 'Comprar'],
])->with(['overview' => '', 'billing' => '/billing', 'members' => '/members']);

it('shows a licence that ended minutes ago as ended on every page before the hourly job', function (string $case, string $path): void {
    $school = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($school, 6, ['current_period_starts_at' => '2026-01-01 09:55:00', 'current_period_ends_at' => '2027-01-01 09:55:00']);

    if ($case !== 'nothing paid') {
        $order = consoleOrder($licence);
    }

    if ($case === 'money held') {
        $school->forceFill(['status' => 'suspended'])->save();
        app(CheckoutService::class)->confirmPaid($order, 'ext-held', []);
        $school->forceFill(['status' => 'active'])->save();
    }

    $html = consolePage($school->owner, $path);
    $shows = fn (string $words): bool => str_contains($html, $words);

    expect($licence->fresh()->status)->toBe(OrganizationSubscriptionStatus::Active)
        ->and($shows('Litsenziya 01.01.2027 da tugadi'))->toBe($case === 'nothing paid')
        ->and($shows('/uz/pricing?for=team&organization='.$school->uuid))->toBe($case !== 'money held')
        ->and($shows(__('organization.console.order_open')))->toBe($case === 'order open')
        ->and($shows(__('organization.console.renewal_awaiting_review')))->toBe($case === 'money held')
        ->and($html)->not->toContain(__('organization.console.overview.licence_ends', ['date' => '01.01.2027']))
        ->not->toContain('name="added_seats"')
        ->not->toContain('name="emails_raw"');
})->with(['nothing paid', 'order open', 'money held'])->with(['overview' => '', 'billing' => '/billing', 'members' => '/members']);

it('keeps a licence paid ahead running when its first year ends', function (string $path, string $shown): void {
    $school = OrganizationTestSupport::organization();
    $quote = app(OrganizationQuoteService::class)->quote(OrganizationTestSupport::teamPlan(), 6);
    $this->travelTo('2026-01-01 09:55:00');
    $licence = app(OrganizationLicenceService::class)->activate(consolePendingLicence($school), $quote);
    app(OrganizationLicenceService::class)->renew($licence, $quote);
    $this->travelTo('2027-01-01 10:00:00');

    expect(consolePage($school->owner, $path))->toContain($shown)
        ->not->toContain('data-no-licence');
})->with([
    'overview' => ['', '01.01.2028'],
    'billing' => ['/billing', '01.01.2027 – 01.01.2028'],
    'members' => ['/members', 'name="emails_raw"'],
]);

it('offers to pay only to a person who may pay for the school', function (string $case): void {
    $school = OrganizationTestSupport::organization();
    $licence = OrganizationTestSupport::licence($school, 6, ['current_period_ends_at' => '2027-01-01 09:55:00']);
    $teacher = OrganizationTestSupport::member($school, null, ['seat_status' => 'active'])->user;

    if (str_ends_with($case, 'order open')) {
        consoleOrder($licence);
    }

    if (str_starts_with($case, 'suspended school')) {
        $school->forceFill(['status' => 'suspended'])->save();
    }

    $html = consolePage(str_starts_with($case, 'suspended school') ? $school->owner : $teacher, '', $school);

    expect($html)->toContain('Litsenziya 01.01.2027 da tugadi')
        ->not->toContain(__('organization.console.order_open'))
        ->not->toContain(__('organization.console.overview.no_licence_description'))
        ->and(Str::between($html, 'data-no-licence>', '</section>'))->not->toContain('<a ')
        ->and(str_contains($html, __('organization.teacher.ask_administrator')))->toBe(str_starts_with($case, 'teacher'));
})->with(['teacher', 'teacher, order open', 'suspended school', 'suspended school, order open']);

it('leads to the payments only the person who made the unfinished one', function (string $path): void {
    $school = OrganizationTestSupport::organization();
    $admin = OrganizationTestSupport::member($school, null, ['role' => OrganizationRole::Admin->value])->user;
    consoleOrder(consolePendingLicence($school));
    $ways = function (User $person) use ($school, $path): array {
        preg_match_all('/<a href="([^"]+)"/', Str::between(consolePage($person, $path, $school), 'data-no-licence>', '</div>'), $links);

        return $links[1];
    };
    $continue = '/uz/pricing?for=team&organization='.$school->uuid;

    expect($ways($admin))->toBe([$continue])
        ->and($ways($school->owner))->toBe([$continue, '/uz/payments']);
})->with(['overview' => '', 'billing' => '/billing', 'members' => '/members']);

it('sends an administrator who removed themself to a page they may open', function (): void {
    [$head, , $second] = consoleTwoSchools();
    $admin = OrganizationTestSupport::member($second, null, ['role' => OrganizationRole::Admin->value]);
    $teacher = app(SeatService::class)->activate(OrganizationTestSupport::member($second));
    $page = '/uz/dashboard/organization/members?organization='.$second->uuid;
    $this->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp]);
    $remove = fn (User $actor, int $member) => $this->actingAs($actor)->from($page)->delete('/uz/dashboard/organization/members/'.$member);

    $remove($admin->user, $teacher->id)->assertRedirect($page);
    $remove($admin->user, $admin->id)->assertRedirect('/uz/dashboard')->assertSessionHas('status', __('organization.flash.member_removed'));
    $this->get('/uz/dashboard')->assertOk();
    $this->get($page)->assertForbidden();

    $again = OrganizationTestSupport::member($second, null, ['role' => OrganizationRole::Admin->value]);
    $remove($head, $again->id)->assertRedirect($page);
});

it('opens no people and no use of a closed school even to a superadmin who headed it', function (string $path): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $school = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($school, 6);
    $school->owner->assignRole(config('admin.roles.superadmin'));
    $open = fn () => $this->actingAs($school->owner)->get('/uz/dashboard/organization'.$path.'?organization='.$school->uuid);

    $open()->assertOk();
    $school->forceFill(['status' => Organization::STATUS_CLOSED])->save();
    $open()->assertNotFound();
})->with(['overview' => '', 'members' => '/members', 'usage' => '/usage', 'export' => '/usage/export']);

it('invites nobody to pay while money that came is checked', function (string $path): void {
    $school = OrganizationTestSupport::organization();
    $licence = consolePendingLicence($school);
    $order = consoleOrder($licence);
    consoleOrder($licence);
    $school->forceFill(['status' => 'suspended'])->save();
    app(CheckoutService::class)->confirmPaid($order, 'ext-held', []);
    $school->forceFill(['status' => 'active'])->save();

    expect(consolePage($school->owner, $path))->toContain(__('organization.console.renewal_awaiting_review'))
        ->not->toContain(__('organization.console.order_open'))
        ->not->toContain('/uz/pricing?for=team&organization=')
        ->not->toContain('name="emails_raw"');
})->with(['overview' => '', 'billing' => '/billing', 'members' => '/members']);

it('loses no money when the first order is paid after the second one', function (bool $expired): void {
    $school = OrganizationTestSupport::organization();
    $orders = [consoleOrder(consolePendingLicence($school, 6), 6), consoleOrder(consolePendingLicence($school, 8), 8), consoleOrder(consolePendingLicence($school, 8), 8)];

    config()->set(['edugames.payments.click.service_id' => 'service-1', 'edugames.payments.click.secret_key' => 'click-secret', 'edugames.payments.click.allowed_ips' => []]);
    $send = function (PaymentIntent $order, int $number, array $extra = []): array {
        $payload = [
            'click_trans_id' => $number, 'service_id' => 'service-1', 'click_paydoc_id' => $number + 1, 'merchant_trans_id' => $order->public_id,
            'amount' => number_format($order->amount_minor / 100, 2, '.', ''), 'action' => $extra === [] ? 0 : 1, 'error' => 0, 'error_note' => 'Success', 'sign_time' => now()->format('Y-m-d H:i:s'), ...$extra,
        ];

        return $this->postJson('/payments/click/webhook', [...$payload, 'sign_string' => signClickWebhook($payload, 'click-secret', $extra !== [])])->assertOk()->json();
    };
    $first = $send($orders[0], 7001);
    $second = $send($orders[1], 7003);
    expect([$first['error'], $second['error']])->toBe([0, 0])
        ->and($send($orders[1], 7003, ['merchant_prepare_id' => $second['merchant_prepare_id']])['error'])->toBe(0);

    if ($expired) {
        $this->travel(2)->hours();
        $this->artisan('billing:expire-pending')->assertSuccessful();
        expect($orders[0]->fresh()->status)->toBe('expired');
    }

    expect($send($orders[0], 7001, ['merchant_prepare_id' => $first['merchant_prepare_id']])['error'])->toBe(0);
    $entries = $school->latestLicence()->entries()->where('status', 'applied')->orderBy('starts_at')->get();

    expect($entries->pluck('seats')->all())->toBe([8, 6])
        ->and($entries->pluck('payment_id')->all())->toBe([$orders[1]->payment->getKey(), $orders[0]->payment->getKey()])
        ->and($entries[1]->starts_at->equalTo($entries[0]->ends_at))->toBeTrue()
        ->and($orders[0]->fresh()->status)->toBe('paid')
        ->and($send($orders[2], 7005)['error'])->toBeLessThan(0);
})->with(['open' => false, 'run out' => true]);

it('leads from a notice and its letter to the school it is about', function (): void {
    Mail::fake();
    [$head, , $second] = consoleTwoSchools();
    $admin = User::factory()->create();
    OrganizationTestSupport::member($second, $admin, ['role' => OrganizationRole::Admin->value]);
    $teacher = User::factory()->create();
    $notices = app(OrganizationNotificationService::class);
    $seat = app(SeatService::class)->activate(OrganizationTestSupport::member($second, $teacher));

    foreach ([$head, $admin] as $manager) {
        $notices->licenceExpiring($manager, $second, 7);
        $notices->invoicePaid($manager, $second, 'N-1');
        $notices->joinRequested($manager, $second, $teacher);
        $notices->invitesWithdrawn($manager, $second, 'new@school.test');
    }

    $opened = fn (User $person) => Notification::query()->whereHas('recipients', fn ($own) => $own->where('user_id', $person->getKey()))->orderBy('id')->pluck('link')
        ->map(function (string $link) use ($person, $second): string {
            $path = Str::after($link, rtrim((string) config('app.url'), '/'));
            $this->actingAs($person)->get($path)->assertOk();

            if (str_contains($path, '/dashboard/organization')) {
                $this->actingAs($person)->get($path)->assertViewHas('organization', fn (Organization $school): bool => $school->is($second));
            }

            return Str::after($path, '/'.$person->preferredLocale());
        })->all();
    $named = '?organization='.$second->uuid;
    $forManagers = ['/dashboard/organization/billing'.$named, '/dashboard/organization/billing'.$named, '/dashboard/organization/members'.$named, '/dashboard/organization/members'.$named];

    expect($opened($head))->toBe($forManagers)
        ->and($opened($admin))->toBe($forManagers)
        ->and($opened($teacher))->toBe(['/dashboard/organization'.$named]);

    Mail::assertQueued(OrganizationEventMail::class, fn (OrganizationEventMail $letter): bool => $letter->eventKey === 'licence_expiring'
        && $letter->target->is($head)
        && str_ends_with($letter->content()->with['ctaUrl'], '/dashboard/organization/billing'.$named));

    app(SeatService::class)->remove($seat, $head);
    expect(Str::after((string) Notification::query()->latest('id')->value('link'), '/'.$teacher->preferredLocale()))->toBe('/pricing');

    $invite = app(InviteService::class)->issue($second, ['new@school.test'], OrganizationRole::Teacher, $head)[0];
    $this->actingAs(User::factory()->create(['email' => 'new@school.test']))->get('/uz/organizations/join/'.$invite['token'])->assertOk();
});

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
        ->assertRedirect('/uz/checkout/team?organization='.$second->uuid.'&chosen=1');
    $this->get($page->headers->get('Location'))->assertOk()
        ->assertViewHas('organization', fn (Organization $school): bool => $school->is($second))
        ->assertSee('name="seats" value="9"', false);

    $this->get('/uz/pricing?for=team&organization=%22%3E%3Cb%3E')->assertOk()->assertDontSee('name="organization"', false);
});

it('pays for the planned number of a school after an older choice made for it', function (string $channel): void {
    OrganizationTestSupport::openInvoices();
    [$head, , $second] = consoleTwoSchools();
    $this->actingAs($head)->post('/uz/checkout/team/select', ['seats' => 40, 'channel' => $channel, 'organization' => $second->uuid]);
    $this->post('/uz/dashboard/organization/seats', ['organization' => $second->uuid, 'seats_next' => 10])->assertSessionHasNoErrors();

    preg_match('/<a href="([^"]+)" data-pay-next-period/', consolePage($head, '/billing', $second), $pay);
    $this->get($pay[1])->assertOk()
        ->assertViewHas('organization', fn (Organization $school): bool => $school->is($second))
        ->assertViewHas('channel', 'card')
        ->assertSee('name="seats" value="10"', false);
})->with(['card', 'invoice']);

it('keeps the choice just made through a reload, a refused form, another language and the way back', function (): void {
    [$head, , $second] = consoleTwoSchools();
    $chosen = $this->actingAs($head)->post('/uz/checkout/team/select', ['seats' => 9, 'channel' => 'card', 'organization' => $second->uuid])->headers->get('Location');
    $shows = fn (string $url) => $this->get($url)->assertOk()
        ->assertViewHas('organization', fn (Organization $school): bool => $school->is($second))
        ->assertSee('name="seats" value="9"', false);

    $shows($chosen);
    $shows($chosen);
    $refused = $this->post('/uz/checkout/team', ['organization' => $second->uuid, 'seats' => 9])->assertSessionHasErrors('name');
    $page = html_entity_decode((string) $shows($refused->headers->get('Location'))->getContent(), ENT_QUOTES);

    expect(preg_match('/href="([^"]*\/ru\/checkout\/team\?[^"]*)"/', $page, $russian))->toBe(1);
    $shows($russian[1]);

    $this->get('/uz/checkout/team?organization='.$second->uuid)->assertOk()->assertSee('name="seats" value="6"', false);
    $shows($chosen);
});

it('uses a choice made for one school for no other', function (string $channel): void {
    OrganizationTestSupport::openInvoices();
    [$head, $first, $second] = consoleTwoSchools();
    $this->actingAs($head)->post('/uz/checkout/team/select', ['seats' => 40, 'channel' => $channel, 'organization' => $second->uuid]);

    foreach (['', '?organization='.$first->uuid, '?organization='.$first->uuid.'&chosen=1'] as $address) {
        $this->get('/uz/checkout/team'.$address)->assertOk()
            ->assertViewHas('organization', fn (Organization $school): bool => $school->is($first))
            ->assertViewHas('channel', 'card')
            ->assertSee('name="seats" value="6"', false);
    }
})->with(['card', 'invoice']);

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
