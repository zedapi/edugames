<?php

use App\Enums\MailSendResult;
use App\Models\User;
use App\Services\Auth\AuthCodeMailService;
use App\Services\Auth\WelcomeMailService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    activeLocalPaymentProviders();
});

it('sends a guest plan button to the locale checkout carrying that plan', function (): void {
    $html = $this->get('/uz/pricing')->assertOk()->getContent();

    expect($html)
        ->toContain('href="/uz/checkout?plan=plus"')
        ->toContain('href="/uz/checkout?plan=premium"')
        ->toContain('href="/uz/checkout?plan=vip"');
});

it('returns a guest who signs in from a plan button to checkout with that plan selected', function (): void {
    User::factory()->create([
        'email' => 'returning@example.com',
        'password' => Hash::make('secret-password'),
        'email_verified_at' => now(),
    ]);

    $this->get('/uz/checkout?plan=vip')->assertRedirect('/uz/login');

    $this->post('/uz/login', ['username' => 'returning@example.com', 'password' => 'secret-password'])
        ->assertRedirect('/uz/checkout?plan=vip');

    // The checkout page is retired: the intent lands on the surface that holds the dialog, with
    // the plan remembered and the dialog asked to open.
    $this->get('/uz/checkout?plan=vip')
        ->assertRedirect('/uz/pricing?plan=vip&checkout=open')
        ->assertSessionHas('billing.selected_plan_code', 'vip');

    $this->get('/uz/pricing?plan=vip&checkout=open')
        ->assertOk()
        ->assertSee("plan: 'vip'", false)
        ->assertSee('autoOpen: true', false);

    $this->get('/uz/checkout/panel?plan=vip')
        ->assertOk()
        ->assertSee("initialPlan: 'vip'", false);
});

it('returns a guest who registers from a plan button to checkout with that plan selected', function (): void {
    publishLegalArchive();
    $sentCode = null;
    $this->mock(AuthCodeMailService::class)
        ->shouldReceive('sendTo')
        ->once()
        ->andReturnUsing(function (string $email, string $name, string $purpose, string $code) use (&$sentCode): MailSendResult {
            $sentCode = $code;

            return MailSendResult::Sent;
        });

    $this->get('/uz/checkout?plan=plus')->assertRedirect('/uz/login');

    $this->post('/uz/register', [
        'name' => 'New Teacher',
        'username' => 'new_teacher',
        'email' => 'new-teacher@example.com',
        'password' => 'secret123',
        'password2' => 'secret123',
    ])->assertRedirect('/uz/register/verify');

    $this->post('/uz/register/verify', ['code' => $sentCode])
        ->assertRedirect('/uz/checkout?plan=plus');
});

it('ignores an unknown plan code on checkout and keeps the default selection', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/uz/checkout?plan=nonexistent')
        ->assertRedirect('/uz/pricing?checkout=open')
        ->assertSessionMissing('billing.selected_plan_code');

    $this->actingAs($user)
        ->get('/uz/checkout/panel?plan=nonexistent')
        ->assertOk()
        ->assertSessionMissing('billing.selected_plan_code');
});

it('ignores a non-string plan query on checkout instead of failing', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/uz/checkout?plan[]=vip')
        ->assertRedirect('/uz/pricing?checkout=open')
        ->assertSessionMissing('billing.selected_plan_code');

    $this->actingAs($user)
        ->get('/uz/checkout/panel?plan[]=vip')
        ->assertOk()
        ->assertSessionMissing('billing.selected_plan_code');
});

it('returns a guest who continues with Google from a plan button to checkout with that plan selected', function (): void {
    publishLegalArchive();
    $this->mock(WelcomeMailService::class)->shouldReceive('send')->andReturn(MailSendResult::Sent);
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'google-access-token',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
        ]),
        'https://www.googleapis.com/oauth2/v3/userinfo' => Http::response([
            'sub' => 'google-plan-intent-1',
            'email' => 'plan.intent@example.com',
            'email_verified' => true,
            'name' => 'Plan Intent',
        ]),
    ]);

    $this->get('/uz/checkout?plan=premium')->assertRedirect('/uz/login');

    $this->withSession(['auth.google_state' => 'google-state'])
        ->get('/auth/google/callback?state=google-state&code=google-code')
        ->assertRedirect('/uz/checkout?plan=premium');
});
