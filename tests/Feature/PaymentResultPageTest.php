<?php

use App\Enums\OrganizationRole;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PaymentReceiptMailService;
use App\Services\Billing\PaymentReceiptService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationQuoteService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(fn () => $this->seed(PlansSeeder::class));

function resultIntent(User $user, string $status): PaymentIntent
{
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = PaymentProvider::query()->firstOrCreate(['code' => 'click'], ['name' => 'Click', 'is_active' => true]);

    return PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => 'UZS',
        'status' => $status,
        'metadata' => [],
        'expires_at' => now()->addHour(),
    ]);
}

function resultUrl(string $intentId): string
{
    return route('payments.return', ['locale' => 'uz', 'provider' => 'click', 'intent' => $intentId]);
}

it('shows a success result when the returned intent is paid', function (): void {
    $user = User::factory()->create();
    $intent = resultIntent($user, 'paid');

    $this->actingAs($user)
        ->get(resultUrl($intent->public_id))
        ->assertOk()
        ->assertSee(__('billing.result.paid.title'))
        ->assertSee(__('home.hero.dashboard_cta'))
        ->assertDontSee(__('billing.result.cta_dashboard'));
});

it('lists the unlocked game sets with the same monthly copy as the pricing page', function (): void {
    $user = User::factory()->create();
    $intent = resultIntent($user, 'paid');

    $this->actingAs($user)
        ->get(resultUrl($intent->public_id))
        ->assertOk()
        ->assertSee(__('pricing.features_monthly.game_set', ['count' => 100]))
        ->assertSee(__('pricing.feature_details.game_set_questions', ['count' => 60]))
        ->assertDontSee(__('pricing.features_unlimited.game_set'));
});

it('shows a pending result while awaiting provider confirmation', function (): void {
    $user = User::factory()->create();
    $intent = resultIntent($user, 'pending');

    $this->actingAs($user)
        ->get(resultUrl($intent->public_id))
        ->assertOk()
        ->assertSee(__('billing.result.pending.title'));
});

it('shows a failed result and offers a retry', function (): void {
    $user = User::factory()->create();
    $intent = resultIntent($user, 'failed');

    $this->actingAs($user)
        ->get(resultUrl($intent->public_id))
        ->assertOk()
        ->assertSee(__('billing.result.failed.title'))
        ->assertSee(__('billing.result.cta_retry'));
});

it('shows a not-found result for an unknown intent', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(resultUrl('does-not-exist'))
        ->assertOk()
        ->assertSee(__('billing.result.not_found.title'));
});

it('does not leak another user\'s intent on the result page', function (): void {
    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $intent = resultIntent($owner, 'paid');

    $this->actingAs($intruder)
        ->get(resultUrl($intent->public_id))
        ->assertOk()
        ->assertSee(__('billing.result.not_found.title'))
        ->assertDontSee(__('billing.result.paid.title'));
});

function resultActions(string $html): string
{
    preg_match('/<div class="dashboard-page-actions">(.*?)<\/div>/s', $html, $matches);

    return $matches[1] ?? '';
}

it('links the result page to the payment history only when that payment is listed there', function (string $status, bool $historyLinked, ?string $primaryPath, ?string $primaryKey): void {
    $user = User::factory()->create(['locale' => 'en']);
    $intent = resultIntent($user, $status);

    $actions = resultActions($this->actingAs($user)
        ->get(route('payments.return', ['locale' => 'en', 'provider' => 'click', 'intent' => $intent->public_id]))
        ->assertOk()
        ->getContent());

    expect($actions)->not->toBe('')
        ->and(str_contains($actions, 'href="/en/payments"'))->toBe($historyLinked)
        ->and(str_contains($actions, e(__('billing.result.cta_history', [], 'en'))))->toBe($historyLinked);

    if (! $historyLinked) {
        preg_match_all('/<a href="([^"]+)"/', $actions, $hrefs);

        // A retry has no page left to link to: it opens the payment dialog in place, so it is
        // a button and the support link is the only anchor beside it.
        expect($hrefs[1])->toBe($primaryPath === null ? ['/en/support'] : [$primaryPath, '/en/support'])
            ->and($actions)->toContain(e(__($primaryKey, [], 'en')));

        if ($primaryPath === null) {
            expect($actions)->toContain("\$dispatch('checkout:open', JSON.parse(");
        }
    }
})->with([
    'paid' => ['paid', true, null, null],
    'pending' => ['pending', true, null, null],
    'expired' => ['expired', false, '/en/pricing', 'billing.result.cta_restart'],
    'cancelled' => ['cancelled', false, null, 'billing.result.cta_retry'],
    'failed' => ['failed', false, null, 'billing.result.cta_retry'],
]);

it('answers another account the same way as for a payment that does not exist and names the way out', function (string $locale, string $sentence): void {
    $owner = User::factory()->create();
    $intent = resultIntent($owner, 'paid');
    $this->actingAs(User::factory()->create());

    $words = function (string $id) use ($locale): string {
        preg_match('/<p class="dashboard-page-subtitle">(.*?)<\/p>/s', $this->get("/{$locale}/payments/return/click?intent={$id}")->assertOk()->assertViewHas('state', 'not_found')->getContent(), $match);

        return html_entity_decode($match[1], ENT_QUOTES);
    };

    expect($words($intent->public_id))->toEndWith(' '.$sentence)
        ->and($words($intent->public_id))->toBe($words('does-not-exist'));
})->with([
    ['uz', "Agar boshqa hisobdan to'lagan bo'lsangiz, o'sha hisob bilan kiring."],
    ['ru', 'Если вы платили с другого аккаунта, войдите в него.'],
]);

/**
 * @return array{0: Organization, 1: OrganizationSubscription}
 */
function resultSchool(bool $running = true): array
{
    test()->travelTo('2026-12-29 10:00:00');
    config()->set('organizations.enabled', true);
    activeLocalPaymentProviders();
    $school = OrganizationTestSupport::organization();
    $plan = OrganizationTestSupport::teamPlan();
    $licence = $running
        ? OrganizationTestSupport::licence($school, 6, ['current_period_starts_at' => now()->subMonths(6), 'current_period_ends_at' => now()->addMonths(6)])
        : app(OrganizationLicenceService::class)->createPending($school, $plan, app(OrganizationQuoteService::class)->quote($plan, 6), 'card');

    return [$school, $licence];
}

function resultSchoolOrder(OrganizationSubscription $licence, int $seats, bool $added = false): PaymentIntent
{
    $plan = OrganizationTestSupport::teamPlan();
    $quote = $added
        ? app(OrganizationLicenceService::class)->seatsQuote($licence->fresh(), $plan, $seats)
        : app(OrganizationQuoteService::class)->quote($plan, $seats);

    return app(CheckoutService::class)->createOrganizationIntent($licence->organization->owner, $licence, $plan, $quote, 'click')['intent'];
}

function resultSchoolPaid(string $case): PaymentIntent
{
    [, $licence] = resultSchool($case !== 'first purchase');
    $intent = resultSchoolOrder($licence, $case === 'added places' ? 2 : 7, $case === 'added places');

    if ($case === 'held') {
        $licence->forceFill(['seats_used' => 8])->save();
    }

    app(CheckoutService::class)->confirmPaid($intent, 'ext-'.$intent->getKey(), []);

    return $intent->fresh(['payment', 'user']);
}

function resultSchoolPage(PaymentIntent $intent): string
{
    $html = (string) test()->actingAs($intent->user)->get(resultUrl($intent->public_id))->assertOk()->getContent();

    expect($html)->not->toContain('checkout:open')
        ->not->toContain('checkout-modal-title')
        ->not->toContain(e(__('billing.result.unlocked_title')))
        ->not->toContain(e(__('billing.result.paid.message')))
        ->and(resultActions($html))->not->toContain('/uz/pricing')
        ->not->toContain('href="/uz/dashboard"');

    return $html;
}

function resultRow(string $label, string $value): string
{
    return '/'.preg_quote(e($label), '/').'<\/dt>\s*<dd class="[^"]*">'.preg_quote($value, '/').'<\/dd>/';
}

it('tells a school what its payment bought', function (string $case, string $message, string $seats, string $endsOn): void {
    $html = resultSchoolPage(resultSchoolPaid($case));
    preg_match_all('/<a href="([^"]+)"/', resultActions($html), $hrefs);

    expect($html)->toContain(e($message))
        ->toMatch(resultRow("To'langan o'rinlar", $seats))
        ->toMatch(resultRow(__('billing.result.valid_until'), $endsOn))
        ->and($hrefs[1])->toBe(['/uz/dashboard/organization/members?organization='.PaymentIntent::query()->latest('id')->first()->organizationSubscription->organization->uuid, '/uz/payments'])
        ->and(resultActions($html))->toContain(e("O'qituvchi taklif qilish"));
})->with([
    'first purchase' => ['first purchase', "Maktab litsenziyasi to'landi. Endi o'qituvchilaringizni taklif qiling.", '7', '29.12.2027'],
    'added places' => ['added places', "Maktab litsenziyasiga yangi o'rinlar qo'shildi. Endi o'qituvchilaringizni taklif qiling.", '2', '29.06.2027'],
    'paid ahead' => ['paid ahead', "Maktab litsenziyasining keyingi davri to'landi. U 29.06.2027 da boshlanadi, shu kungacha o'rinlar soni o'zgarmaydi.", '7', '29.06.2028'],
]);

it('promises a school no licence while its payment is held or after it was taken back', function (string $case): void {
    $intent = resultSchoolPaid($case === 'held' ? 'held' : 'paid ahead');

    if ($case === 'taken back') {
        DB::transaction(fn () => app(OrganizationLicenceService::class)->reverseForPayment($intent->payment, 'refund'));
    }

    $html = resultSchoolPage($intent);

    expect($html)->toContain(e(__($case === 'held' ? 'billing.result.licence_deferred.message' : 'billing.result.school.received')))
        ->not->toContain(e(__('billing.result.school.running')))
        ->not->toContain(e(__('billing.result.valid_until')))
        ->not->toContain(e(__('billing.result.school.paid_seats')))
        ->and(resultActions($html))->not->toContain('/dashboard/organization/members');
})->with(['held', 'taken back']);

it('leads the head of two schools to the members of the school that was paid', function (): void {
    $intent = resultSchoolPaid('first purchase');
    $paid = $intent->organizationSubscription->organization;
    $paid->forceFill(['name' => 'Paid School'])->save();
    $first = OrganizationTestSupport::organization($intent->user, ['name' => 'First School']);
    OrganizationTestSupport::licence($first, 6);
    $member = fn ($school) => $school->members()->where('user_id', $intent->user_id)->sole();
    $member($paid)->forceFill(['role' => OrganizationRole::Admin->value, 'held_seat_user_id' => null, 'seat_status' => 'removed'])->save();
    $member($first)->forceFill(['held_seat_user_id' => $intent->user_id, 'seat_status' => 'active'])->save();

    $this->actingAs($intent->user)->get('/uz/dashboard/organization')->assertOk()->assertViewHas('organization', fn ($school): bool => $school->is($first));

    preg_match_all('/<a href="([^"]+)"/', resultActions(resultSchoolPage($intent)), $hrefs);
    expect($hrefs[1][0])->toBe('/uz/dashboard/organization/members?organization='.$paid->uuid);
    $this->get($hrefs[1][0])->assertOk()->assertSee('Paid School')->assertDontSee('First School');
});

it('tells a school whose payment is not confirmed about its licence and not to pay again', function (string $locale, string $notAgain): void {
    [, $licence] = resultSchool(false);
    $intent = resultSchoolOrder($licence, 7);

    $html = (string) $this->actingAs($intent->user)->get(route('payments.return', ['locale' => $locale, 'provider' => 'click', 'intent' => $intent->public_id]))
        ->assertOk()->assertViewHas('state', 'pending')->getContent();

    expect($html)->toContain(e($notAgain))
        ->toContain(e(__('billing.result.school.pending', [], $locale)))
        ->not->toContain(e(__('billing.result.pending.message', [], $locale)));
})->with([
    ['uz', "Qayta to'lamang"],
    ['ru', 'Не платите ещё раз'],
    ['en', 'Please do not pay again'],
    ['de', 'Bitte zahlen Sie nicht noch einmal'],
    ['es', 'No pague de nuevo'],
]);

it('leads a school back to its own order', function (string $status, bool $added): void {
    [$school, $licence] = resultSchool();
    $intent = resultSchoolOrder($licence, $added ? 2 : 7, $added);
    $intent->forceFill(['status' => $status])->save();
    $page = $added ? '/uz/dashboard/organization/billing' : '/uz/checkout/team';

    $html = resultSchoolPage($intent);
    preg_match_all('/<a href="([^"]+)"/', resultActions($html), $hrefs);

    expect($hrefs[1])->toBe([$page.'?organization='.$school->uuid, '/uz/support'])
        ->and(str_contains($html, e(__('billing.result.expired.message'))))->toBeFalse();

    OrganizationTestSupport::teamPlan()->forceFill(['is_public' => true])->save();
    $this->get(html_entity_decode($hrefs[1][0]))->assertOk();
})->with(['failed', 'cancelled', 'expired'])->with(['the licence' => false, 'added places' => true]);

it('shows a payer who no longer manages the school neither its data nor a closed door', function (string $status, string $change): void {
    $intent = resultSchoolPaid('first purchase');
    $school = $intent->organizationSubscription->organization;
    $intent->forceFill(['status' => $status])->save();
    $member = $school->members()->where('user_id', $intent->user_id)->sole();

    match ($change) {
        'teacher' => $member->forceFill(['role' => OrganizationRole::Teacher->value])->save(),
        'gone' => $member->delete(),
        'suspended' => $school->forceFill(['status' => 'suspended'])->save(),
        'switched off' => config()->set('organizations.enabled', false),
    };

    $html = resultSchoolPage($intent);
    preg_match_all('/<a href="([^"]+)"/', resultActions($html), $hrefs);
    $shown = Str::betweenFirst($html, '<section class="dashboard-surface">', '</section>');

    expect($hrefs[1])->toBe($status === 'paid' ? ['/uz/payments', '/uz/support'] : ['/uz/support'])
        ->and($shown)->toContain('dashboard-page-title')
        ->not->toContain('29.12.2027')
        ->not->toContain(e(__('billing.result.school.paid_seats')))
        ->not->toContain($school->uuid);
})->with(['paid', 'failed', 'expired'])->with(['teacher', 'gone', 'suspended', 'switched off']);

it('leaves the pages of a personal purchase as they were', function (): void {
    $user = User::factory()->create();
    $page = fn (string $status): string => (string) $this->actingAs($user)->get(resultUrl(resultIntent($user, $status)->public_id))->assertOk()->getContent();

    $paid = $page('paid');
    preg_match_all('/<a href="([^"]+)"/', resultActions($paid), $hrefs);
    expect($paid)->toContain(e(__('billing.result.paid.message')))
        ->toContain(e(__('billing.result.unlocked_title')))
        ->not->toContain(e(__('billing.result.school.paid_seats')))
        ->and($hrefs[1])->toBe(['/uz/dashboard', '/uz/payments'])
        ->and($page('pending'))->toContain(e(__('billing.result.pending.message')))
        ->and(resultActions($page('failed')))->toContain("\$dispatch('checkout:open', JSON.parse(")
        ->and(resultActions($page('expired')))->toContain('href="/uz/pricing"');
});

it('writes to a school about the school in the receipt letter', function (bool $personal): void {
    $intent = $personal ? null : resultSchoolPaid('paid ahead');

    if ($personal) {
        activeLocalPaymentProviders();
        $user = User::factory()->create();
        $intent = app(CheckoutService::class)->createIntent($user, 'premium', 'click', null)['intent'];
        app(CheckoutService::class)->confirmPaid($intent, 'ext-personal', []);
    }

    $payment = $intent->payment()->sole();
    $receipt = app(PaymentReceiptService::class)->generate($payment, 'uz');
    app()->detectEnvironment(fn (): string => 'local');

    expect(app(PaymentReceiptMailService::class)->send($payment, $receipt))->toBeTrue();

    $letter = Mail::mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage();
    $words = html_entity_decode($letter->getHtmlBody(), ENT_QUOTES).$letter->getTextBody();
    $personalWords = [
        __('billing.receipt.email_subtitle'),
        __('billing.receipt.email_confirmation', ['plan' => $payment->plan->name]),
        __('billing.receipt.hero_copy'),
        __('billing.receipt.note'),
        __('billing.receipt.cta_dashboard'),
    ];

    foreach ($personalWords as $sentence) {
        expect(str_contains($words, $sentence))->toBe($personal, $sentence);
    }

    expect(substr_count($words, "Maktab litsenziyasining keyingi davri to'landi. U 29.06.2027 da boshlanadi"))->toBe($personal ? 0 : 3)
        ->and(str_contains($words, '/uz/dashboard/organization/members'))->toBe(! $personal);
})->with(['school' => false, 'personal' => true]);
