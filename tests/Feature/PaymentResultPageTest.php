<?php

use App\Enums\OrganizationRole;
use App\Models\Organization;
use App\Models\OrganizationMember;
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
use Database\Seeders\RolesAndPermissionsSeeder;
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
        ->and(str_contains($words, '/uz/dashboard/organization/billing?organization='))->toBe(! $personal)
        ->and($words)->not->toContain('/uz/dashboard/organization/members');
})->with(['school' => false, 'personal' => true]);

/**
 * @return array{words: string, link: string, label: string}
 */
function resultSchoolLetter(PaymentIntent $intent): array
{
    $payment = $intent->payment()->sole();
    $receipt = app(PaymentReceiptService::class)->generate($payment, 'uz');
    app()->detectEnvironment(fn (): string => 'local');
    expect(app(PaymentReceiptMailService::class)->send($payment, $receipt))->toBeTrue();
    app()->detectEnvironment(fn (): string => 'testing');

    $letter = Mail::mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage();
    $text = (string) $letter->getTextBody();
    $words = html_entity_decode((string) $letter->getHtmlBody(), ENT_QUOTES).$text;
    preg_match_all('/^(.+): https?:\/\/[^\/\s]+(\/\S+)$/m', $text, $links, PREG_SET_ORDER);
    [, $label, $link] = $links[0];

    expect($words)->toMatch('/<a href="https?:\/\/[^\/"]+'.preg_quote($link, '/').'"[^>]*>\s*'.preg_quote($label, '/').'\s*<\/a>/');

    return ['words' => $words, 'link' => $link, 'label' => $label];
}

it('links the letter to the billing page of the school that paid, whichever the console opens first', function (): void {
    $intent = resultSchoolPaid('added places');
    $paid = $intent->organizationSubscription->organization;
    $other = OrganizationTestSupport::organization($intent->user);
    OrganizationTestSupport::licence($other, 6);
    OrganizationMember::query()->where('organization_id', $paid->getKey())->where('user_id', $intent->user_id)->update(['role' => OrganizationRole::Admin->value, 'held_seat_user_id' => null]);
    OrganizationMember::query()->where('organization_id', $other->getKey())->where('user_id', $intent->user_id)->update(['held_seat_user_id' => $intent->user_id]);

    $letter = resultSchoolLetter($intent);

    expect(OrganizationMember::query()->forConsole($intent->user_id)->pluck('organization_id')->all())->toBe([$other->getKey(), $paid->getKey()])
        ->and($letter['link'])->toBe('/uz/dashboard/organization/billing?organization='.$paid->uuid)
        ->and($letter['label'])->toBe("To'lovlar sahifasiga o'tish")
        ->and($letter['words'])->not->toContain($other->uuid);
    $this->actingAs($intent->user)->get($letter['link'])->assertOk()
        ->assertViewHas('organization', fn (Organization $shown): bool => $shown->is($paid));
});

it('sends a payer who no longer manages the school to their own payments', function (string $case): void {
    $intent = resultSchoolPaid('paid ahead');
    $school = $intent->organizationSubscription->organization;
    OrganizationTestSupport::licence(OrganizationTestSupport::organization($intent->user), 6);
    $member = OrganizationMember::query()->where('organization_id', $school->getKey())->where('user_id', $intent->user_id);

    match ($case) {
        'teacher' => $member->update(['role' => OrganizationRole::Teacher->value]),
        'gone' => $member->delete(),
        'gone superadmin' => [
            $member->delete(),
            $this->seed(RolesAndPermissionsSeeder::class),
            $intent->user->assignRole(config('admin.roles.superadmin')),
        ],
        'suspended' => $school->forceFill(['status' => 'suspended'])->save(),
        'switched off' => config()->set('organizations.enabled', false),
    };

    $letter = resultSchoolLetter($intent->fresh());

    expect($letter['link'])->toBe('/uz/payments')
        ->and($letter['label'])->toBe(__('billing.result.cta_history'))
        ->and($letter['words'])->not->toContain('/dashboard/organization');
    $this->actingAs($intent->user->fresh())->get($letter['link'])->assertOk()
        ->assertViewHas('payments', fn ($payments): bool => $payments->contains($intent->payment->getKey()));
})->with(['teacher', 'gone', 'gone superadmin', 'suspended', 'switched off']);

it('tells a payer who no longer manages the school only that the payment was received, once', function (string $case, bool $manages): void {
    $intent = resultSchoolPaid($case);
    $manages || OrganizationMember::query()->where('organization_id', $intent->organizationSubscription->organization_id)->where('user_id', $intent->user_id)->delete();

    $letter = resultSchoolLetter($intent->fresh());
    $text = (string) Mail::mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage()->getTextBody();
    $received = __('billing.result.school.received', [], 'uz');
    $bought = __('billing.result.school.'.['first purchase' => 'running', 'added places' => 'seats', 'paid ahead' => 'ahead'][$case], ['date' => '29.06.2027'], 'uz');

    expect(substr_count($text, $received))->toBe(1)
        ->and(substr_count($letter['words'], $bought))->toBe($manages ? 3 : 0)
        ->and(substr_count($letter['words'], $received))->toBe($manages ? 1 : 3)
        ->and($letter['words'])->not->toContain(__('billing.receipt.note', [], 'uz'))
        ->not->toContain(__('billing.receipt.email_confirmation', ['plan' => $intent->plan->name], 'uz'));
})->with(['first purchase', 'added places', 'paid ahead'])->with(['manages' => true, 'gone' => false]);

it('says in the letter about a held payment what its document says and links to support', function (bool $manages): void {
    $intent = resultSchoolPaid('held');
    $manages || OrganizationMember::query()->where('organization_id', $intent->organizationSubscription->organization_id)->where('user_id', $intent->user_id)->delete();
    $notice = __('billing.receipt.licence_deferred', [], 'uz');
    $letter = resultSchoolLetter($intent);

    expect(app(PaymentReceiptService::class)->data($intent->payment->fresh(), 'uz')['documentSubtitle'])->toBe($notice)
        ->and(substr_count($letter['words'], $notice))->toBe(3)
        ->and($letter['link'])->toBe('/uz/support')
        ->and($letter['label'])->toBe(__('billing.result.cta_support'))
        ->and($letter['words'])->not->toContain('/dashboard/organization');
})->with(['manages' => true, 'gone' => false]);

it('says in the document of a school payment what its letter says', function (string $case, string $locale): void {
    $intent = resultSchoolPaid($case);
    $kind = ['first purchase' => 'running', 'added places' => 'seats', 'paid ahead' => 'ahead'][$case];
    $sentence = __('billing.result.school.'.$kind, ['date' => '29.06.2027'], $locale);
    $data = app(PaymentReceiptService::class)->data($intent->payment->fresh(), $locale);
    $html = html_entity_decode(view('pdf.payment-receipt', $data)->render(), ENT_QUOTES);

    expect($data['documentSubtitle'])->toBe($sentence)
        ->and($html)->toContain($sentence)
        ->not->toContain(__('billing.receipt.note', [], $locale))
        ->not->toContain(__('billing.receipt.plan_activated', ['plan' => $intent->plan->name], $locale));
})->with(['first purchase', 'added places', 'paid ahead'])->with(['en', 'uz', 'ru', 'de', 'es']);

it('leaves the document of a personal payment as it was', function (): void {
    activeLocalPaymentProviders();
    $intent = app(CheckoutService::class)->createIntent(User::factory()->create(), 'premium', 'click', null)['intent'];
    app(CheckoutService::class)->confirmPaid($intent, 'ext-personal', []);
    $data = app(PaymentReceiptService::class)->data($intent->payment()->sole(), 'uz');

    expect($data['documentSubtitle'])->toBe(__('billing.receipt.plan_activated', ['plan' => $data['receipt']['plan']], 'uz'))
        ->and($data['security']['points'][0])->toBe(__('billing.receipt.note', [], 'uz'));
});
