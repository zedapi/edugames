<?php

use App\Models\User;
use App\Models\UserAttribution;
use App\Services\Analytics\CampaignAttributionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

function attributionOf(User $user): ?UserAttribution
{
    return UserAttribution::query()->where('user_id', $user->getKey())->first();
}

function paidPaymentFor(User $user, int $amountMinor): App\Models\Payment
{
    $provider = App\Models\PaymentProvider::query()->firstOrCreate(
        ['code' => 'paynet'],
        ['name' => 'Paynet', 'is_active' => true],
    );

    return App\Models\Payment::query()->create([
        'public_id' => (string) Illuminate\Support\Str::ulid(),
        'user_id' => $user->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $amountMinor,
        'currency' => 'UZS',
        'status' => 'paid',
        'paid_at' => now(),
    ]);
}

function storedAttribution(): array
{
    $request = request();
    $request->setLaravelSession(app('session.store'));

    return app(CampaignAttributionService::class)->stored($request);
}

it('stores the first and last touch of a tagged arrival', function (): void {
    $this->get('/uz?utm_source=Telegram&utm_medium=Social&utm_campaign=Winter_Sale&utm_id=ABC123')
        ->assertOk();

    $payload = session('attribution.touches');

    expect($payload['f']['s'])->toBe('telegram')
        ->and($payload['f']['m'])->toBe('social')
        ->and($payload['f']['c'])->toBe('winter_sale')
        ->and($payload['f']['ci'])->toBe('ABC123')
        ->and($payload['n'])->toBe(1);
});

it('keeps the first touch and replaces the last when a second campaign arrives', function (): void {
    $this->get('/uz?utm_source=telegram&utm_medium=social&utm_campaign=one')->assertOk();
    $this->get('/uz?utm_source=instagram&utm_medium=cpc&utm_campaign=two')->assertOk();

    $payload = session('attribution.touches');

    expect($payload['f']['s'])->toBe('telegram')
        ->and($payload['l']['s'])->toBe('instagram')
        ->and($payload['l']['c'])->toBe('two')
        ->and($payload['n'])->toBe(2);
});

it('never lets a direct visit override a stored campaign', function (): void {
    $this->get('/uz?utm_source=telegram&utm_medium=social')->assertOk();
    $this->get('/uz')->assertOk();

    $payload = session('attribution.touches');

    // A lone arrival is stored once: `l` is absent and read back as `f`, so the budget is
    // not spent on a second copy of the same touch.
    expect($payload['f']['s'])->toBe('telegram')
        ->and(array_key_exists('l', $payload))->toBeFalse()
        ->and($payload['n'])->toBe(1);

    $stored = app(CampaignAttributionService::class)->stored(request());

    expect($stored['last']?->value('source'))->toBe('telegram');
});

it('writes nothing at all for a first visit that carries no campaign', function (): void {
    $response = $this->get('/uz');

    $response->assertOk();

    expect(session('attribution.touches'))->toBeNull()
        ->and($response->headers->getCookies())->not->toContain(config('edugames.attribution.cookie'));
});

it('prefers gclid over wbraid and gbraid when all three arrive', function (): void {
    $this->get('/uz?gclid=AAA111&wbraid=BBB222&gbraid=CCC333')->assertOk();

    $payload = session('attribution.touches');

    expect($payload['f']['kt'])->toBe('gclid')
        ->and($payload['f']['k'])->toBe('AAA111')
        ->and($payload['f']['s'])->toBe('google')
        ->and($payload['f']['m'])->toBe('cpc');
});

it('reads an external referrer as a referral and its own host as nothing', function (): void {
    $this->get('/uz', ['referer' => 'https://t.me/edugames/42'])->assertOk();

    expect(session('attribution.touches')['f']['s'])->toBe('t.me')
        ->and(session('attribution.touches')['f']['m'])->toBe('referral');

    session()->forget('attribution.touches');

    $this->get('/uz', ['referer' => 'https://edugames.uz/uz/games'])->assertOk();

    expect(session('attribution.touches'))->toBeNull();
});

it('keeps the campaign through the locale redirect the root path performs', function (): void {
    $this->get('/?utm_source=telegram&utm_medium=social&utm_campaign=hop')
        ->assertRedirect();

    $this->followingRedirects()
        ->get('/?utm_source=telegram&utm_medium=social&utm_campaign=hop')
        ->assertOk();

    expect(session('attribution.touches')['f']['c'])->toBe('hop');
});

it('truncates an oversized value and still answers the page', function (): void {
    $this->get('/uz?utm_source=telegram&utm_medium=social&utm_campaign='.str_repeat('a', 400))
        ->assertOk();

    expect(strlen(session('attribution.touches')['f']['c']))->toBe(255);
});

it('captures nothing from a bot, an ajax request, a post or a skipped prefix', function (): void {
    $this->get('/uz?utm_source=telegram&utm_medium=social', ['User-Agent' => 'Googlebot/2.1'])->assertOk();
    expect(session('attribution.touches'))->toBeNull();

    $this->getJson('/uz?utm_source=telegram&utm_medium=social');
    expect(session('attribution.touches'))->toBeNull();

    $this->get('/up?utm_source=telegram&utm_medium=social');
    expect(session('attribution.touches'))->toBeNull();
});

it('captures nothing when the feature is switched off', function (): void {
    config()->set('edugames.attribution.enabled', false);

    $this->get('/uz?utm_source=telegram&utm_medium=social')->assertOk();

    expect(session('attribution.touches'))->toBeNull();
});

it('ships enabled by default', function (): void {
    expect(config('edugames.attribution.enabled'))->toBeTrue()
        ->and(config('edugames.attribution.cookie_days'))->toBe(90);
});

it('attaches the stored touch to a registering account exactly once', function (): void {
    $user = User::factory()->create();

    $this->get('/uz?utm_source=telegram&utm_medium=social&utm_campaign=winter')->assertOk();

    $request = request();
    $request->setLaravelSession(app('session.store'));
    $service = app(CampaignAttributionService::class);
    $service->attachToUser($request, $user);
    $service->attachToUser($request, $user);

    $rows = UserAttribution::query()->where('user_id', $user->getKey())->get();

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->first_source)->toBe('telegram')
        ->and($rows->first()->last_campaign)->toBe('winter');
});

it('writes a direct row for a registration that carries no touch', function (): void {
    $user = User::factory()->create();

    $request = request();
    $request->setLaravelSession(app('session.store'));
    app(CampaignAttributionService::class)->attachToUser($request, $user);

    expect(attributionOf($user)->first_source)->toBe(UserAttribution::SOURCE_DIRECT)
        ->and(attributionOf($user)->first_medium)->toBe(UserAttribution::MEDIUM_NONE);
});

it('removes the attribution row when the account is deleted', function (): void {
    $user = User::factory()->create();
    $request = request();
    $request->setLaravelSession(app('session.store'));
    app(CampaignAttributionService::class)->attachToUser($request, $user);

    expect(attributionOf($user))->not->toBeNull();

    app(App\Services\Profile\AccountDeletionService::class)->delete($user);

    expect(attributionOf($user))->toBeNull();
});

it('groups registrations and revenue by campaign for the admin report', function (): void {
    $admin = User::factory()->admin()->create();
    $admin->assignRole(config('admin.roles.superadmin'));

    $payer = User::factory()->create();
    $free = User::factory()->create();

    UserAttribution::query()->create([
        'user_id' => $payer->getKey(),
        'first_source' => 'telegram', 'first_medium' => 'social', 'first_campaign' => 'winter',
        'last_source' => 'telegram', 'last_medium' => 'social', 'last_campaign' => 'winter',
        'touch_count' => 1,
    ]);
    UserAttribution::query()->create([
        'user_id' => $free->getKey(),
        'first_source' => 'telegram', 'first_medium' => 'social', 'first_campaign' => 'winter',
        'last_source' => 'instagram', 'last_medium' => 'cpc', 'last_campaign' => 'spring',
        'touch_count' => 2,
    ]);

    paidPaymentFor($payer, 5000000);

    $service = app(App\Services\Admin\AdminDashboardAnalyticsService::class);
    $last = $service->attributionBreakdown($admin, 'last', 'all', 'UZS');

    expect($last['total'])->toBe(2)
        ->and($last['model'])->toBe('last');

    $telegram = collect($last['rows'])->firstWhere('source', 'telegram');
    $instagram = collect($last['rows'])->firstWhere('source', 'instagram');

    expect($telegram['registrations'])->toBe(1)
        ->and($telegram['paying'])->toBe(1)
        ->and($telegram['revenue_minor'])->toBe(5000000)
        ->and($instagram['registrations'])->toBe(1)
        ->and($instagram['paying'])->toBe(0)
        ->and($instagram['revenue_minor'])->toBe(0);

    $first = $service->attributionBreakdown($admin, 'first', 'all', 'UZS');

    expect(collect($first['rows'])->firstWhere('source', 'telegram')['registrations'])->toBe(2)
        ->and(collect($first['rows'])->firstWhere('source', 'instagram'))->toBeNull();
});

it('renders the attribution widget for an administrator and escapes a hostile campaign name', function (): void {
    $admin = User::factory()->admin()->create();
    $admin->assignRole(config('admin.roles.superadmin'));

    $user = User::factory()->create();
    UserAttribution::query()->create([
        'user_id' => $user->getKey(),
        'first_source' => 'telegram', 'first_medium' => 'social', 'first_campaign' => '<script>alert(1)</script>',
        'last_source' => 'telegram', 'last_medium' => 'social', 'last_campaign' => '<script>alert(1)</script>',
        'touch_count' => 1,
    ]);

    $rendered = Livewire\Livewire::actingAs($admin)
        ->test(App\Filament\Widgets\Dashboard\AttributionWidget::class)
        ->html();

    expect($rendered)->toContain('dash-attribution')
        ->and($rendered)->toContain(e('<script>alert(1)</script>'))
        ->and($rendered)->not->toContain('<script>alert(1)</script>');

    expect(app(App\Filament\Pages\Dashboard::class)->getWidgets())
        ->toContain(App\Filament\Widgets\Dashboard\AttributionWidget::class);
});

it('keeps the revenue column away from an administrator who may not read money', function (): void {
    $admin = User::factory()->admin()->create();
    $admin->syncRoles([]);
    $admin->syncPermissions([
        config('admin.permissions.admin_access'),
        config('admin.permissions.users_view'),
    ]);

    $payer = User::factory()->create();
    UserAttribution::query()->create([
        'user_id' => $payer->getKey(),
        'first_source' => 'telegram', 'first_medium' => 'social',
        'last_source' => 'telegram', 'last_medium' => 'social',
        'touch_count' => 1,
    ]);
    paidPaymentFor($payer, 7700000);

    $widget = Livewire\Livewire::actingAs($admin)->test(App\Filament\Widgets\Dashboard\AttributionWidget::class);
    $stats = $widget->instance()->getStats();

    expect($widget->instance()->canSeeRevenue())->toBeFalse()
        ->and($stats['rows'][0]['revenue_minor'])->toBe(0)
        ->and($widget->html())->not->toContain(__('admin.dashboard.attribution.revenue'));
});

it('attributes an account at the registration that creates it, before any verification', function (): void {
    publishLegalArchive();

    $this->mock(App\Services\Mail\AuthCodeMailService::class)
        ->shouldReceive('sendTo')
        ->andReturn(App\Enums\MailSendResult::Sent);

    $this->get('/uz?utm_source=telegram&utm_medium=social&utm_campaign=winter')->assertOk();

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10', 'HTTP_USER_AGENT' => 'PestBrowser/1.0'])
        ->post('/uz/register', [
            'name' => 'Campaign Arrival',
            'username' => 'campaign_arrival',
            'email' => 'campaign-arrival@example.com',
            'password' => 'secret123',
            'password2' => 'secret123',
        ])->assertRedirect('/uz/register/verify');

    $user = User::query()->where('email', 'campaign-arrival@example.com')->firstOrFail();

    // The account is unverified: the attribution must already exist, because an account that
    // never opens the verification mail and signs in through a password reset never reaches
    // the verification controller at all.
    expect($user->email_verified_at)->toBeNull()
        ->and(attributionOf($user)->first_source)->toBe('telegram')
        ->and(attributionOf($user)->last_campaign)->toBe('winter');
});

it('does not capture on the cover route, whose session is discarded and whose cookies are a no-op', function (): void {
    $route = collect(Route::getRoutes()->getRoutes())
        ->first(fn ($candidate): bool => $candidate->getName() === 'library.covers.thumb');

    expect($route)->not->toBeNull()
        ->and($route->excludedMiddleware())->toContain(App\Http\Middleware\CaptureCampaignAttribution::class)
        ->and($route->excludedMiddleware())->toContain(Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class);
});

it('publishes the cookie clause with the configured lifetime, not the placeholder', function (): void {
    publishLegalArchive();

    // The rendered number comes from the config key, not from the copy: a lifetime the
    // clause states and the cookie does not keep is the claim-parity defect retro-08 names.
    config(['edugames.attribution.cookie_days' => 45]);

    $this->get('/uz/cookies')
        ->assertOk()
        ->assertSee('45 kun davomida')
        ->assertDontSee('90 kun davomida')
        ->assertDontSee(':attribution_days');

    expect(config('legal.versions.cookies'))->toBe('2026-12-21');
});

it('attributes a google account at the seam that creates it, and leaves a returning one alone', function (): void {
    publishLegalArchive();

    $this->get('/uz?utm_source=telegram&utm_medium=social&utm_campaign=winter')->assertOk();

    $profile = ['sub' => 'google-campaign-arrival', 'email' => 'google-campaign@example.com', 'name' => 'Google Arrival'];
    $consent = new App\Services\Legal\ConsentContext('google_notice', 'uz', '198.51.100.7', 'PestBrowser/2.0');

    $user = app(App\Services\Auth\UserAuthService::class)->findOrCreateGoogleUser($profile, $consent);

    expect(attributionOf($user)->first_source)->toBe('telegram')
        ->and(attributionOf($user)->last_campaign)->toBe('winter');

    // A returning account is found, not created, so the second arrival does not re-attribute it.
    $this->get('/uz?utm_source=instagram&utm_medium=cpc&utm_campaign=spring')->assertOk();

    app(App\Services\Auth\UserAuthService::class)->findOrCreateGoogleUser($profile, $consent);

    expect(UserAttribution::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and(attributionOf($user->fresh())->last_campaign)->toBe('winter');
});
