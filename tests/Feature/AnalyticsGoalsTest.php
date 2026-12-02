<?php

use App\Models\AuthVerificationCode;
use App\Models\User;
use App\Services\Auth\AuthCodeService;
use App\Support\AnalyticsGoals;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function analyticsGoalsOf(string $html): array
{
    expect($html)->toContain('window.__EDUGAMES_ANALYTICS_CONFIG__');

    preg_match('/\bgoals:\s*(\[[^\]]*\])/', $html, $matches);

    return $matches === [] ? [] : json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
}

it('reaches the registration goal on the page the verified user lands on', function (): void {
    $user = User::factory()->unverified()->create([
        'email' => 'goal-verify@example.com',
        'username' => 'goal_verify',
    ]);

    AuthVerificationCode::query()->create([
        'user_id' => $user->getKey(),
        'email' => $user->email,
        'purpose' => AuthCodeService::PURPOSE_EMAIL_VERIFICATION,
        'code_hash' => Hash::make('123456'),
        'expires_at' => now()->addMinutes(10),
    ]);

    $this->withSession(['auth.pending_verification_user_id' => $user->getKey()])
        ->post('/uz/register/verify', ['code' => '123456'])
        ->assertRedirect('/uz/dashboard');

    $landing = $this->get('/uz/dashboard')->assertOk()->getContent();
    $next = $this->get('/uz/dashboard')->assertOk()->getContent();

    expect(analyticsGoalsOf($landing))->toBe([AnalyticsGoals::REGISTER_COMPLETE])
        ->and(analyticsGoalsOf($next))->toBe([]);
});

it('refuses a goal name the allowlist does not carry', function (): void {
    $html = $this->withSession(['analytics.goals' => ['free_text_goal', AnalyticsGoals::CHECKOUT_PAID]])
        ->get('/uz')
        ->assertOk()
        ->getContent();

    expect(analyticsGoalsOf($html))->toBe([AnalyticsGoals::CHECKOUT_PAID]);
});
