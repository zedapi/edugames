<?php

use App\Enums\MailSendResult;
use App\Models\Plan;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    publishLegalArchive();
});

it('tells a guest sent from the pricing page which plan the sign-in continues with', function (): void {
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();

    $this->get('/uz/checkout?plan=premium')->assertRedirect('/uz/login');

    $html = $this->get('/uz/login')->assertOk()->getContent();

    expect($html)->toContain(e(__('auth.checkout_intent_plan', ['plan' => $premium->name])))
        ->and($html)->toContain(e(__('auth.create_free_account')));
});

it('shows a generic checkout banner and never reflects an unknown plan value', function (): void {
    $value = '<script>alert(1)</script>';

    $this->get('/uz/checkout?plan='.urlencode($value))->assertRedirect('/uz/login');

    $html = $this->get('/uz/login')->assertOk()->getContent();

    expect($html)->toContain(e(__('auth.checkout_intent_generic')))
        ->and($html)->not->toContain('alert(1)');
});

it('shows no checkout banner on a plain sign-in', function (): void {
    $html = $this->get('/uz/login')->assertOk()->getContent();

    expect($html)->not->toContain(e(__('auth.checkout_intent_generic')))
        ->and($html)->not->toContain(e(__('auth.create_free_account')));
});

it('returns a guest who registers from the checkout prompt to the plan after verifying', function (): void {
    $sent = [];
    $this->mock(App\Services\Auth\AuthCodeMailService::class)
        ->shouldReceive('sendTo')
        ->andReturnUsing(function (string $email, string $name, string $purpose, string $code) use (&$sent): MailSendResult {
            $sent[$email] = $code;

            return MailSendResult::Sent;
        });

    $this->get('/uz/checkout?plan=premium')->assertRedirect('/uz/login');

    $this->post('/uz/register', [
        'name' => 'Plan Buyer',
        'username' => 'plan_buyer',
        'email' => 'buyer@example.com',
        'password' => 'secret123',
        'password2' => 'secret123',
    ])->assertRedirect('/uz/register/verify');

    $this->post('/uz/register/verify', ['code' => $sent['buyer@example.com']])
        ->assertRedirect('/uz/checkout?plan=premium');

    $this->assertAuthenticatedAs(User::query()->where('email', 'buyer@example.com')->sole());
});
