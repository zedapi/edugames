<?php

use App\Filament\Pages\Auth\AdminLogin;
use App\Models\User;
use App\Notifications\Auth\AdminPanelSignInCodeNotification;
use App\Services\Auth\AuthRateLimiterService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    Notification::fake();

    app()->rebinding('request', function ($app, Request $request): void {
        $request->setLaravelSession($app['session.store']);
    });

    $this->admin = User::factory()->admin()->create([
        'email' => 'mfa-admin@example.com',
        'password' => Hash::make('correct-password'),
    ]);
});

function sentAdminSignInCode(User $admin): string
{
    $code = null;

    Notification::assertSentTo($admin, AdminPanelSignInCodeNotification::class, function (AdminPanelSignInCodeNotification $notification) use (&$code): bool {
        $code = $notification->code;

        return true;
    });

    return (string) $code;
}

it('holds a correct admin password at the e-mail code step and never signs the panel in', function (): void {
    Livewire::test(AdminLogin::class)
        ->fillForm([
            'login' => $this->admin->email,
            'password' => 'correct-password',
            'remember' => false,
        ])
        ->call('authenticate')
        ->assertHasNoFormErrors()
        ->assertSet('userUndertakingMultiFactorAuthentication', fn (?string $value): bool => filled($value));

    expect(Auth::guard('admin')->check())->toBeFalse();

    Notification::assertSentToTimes($this->admin, AdminPanelSignInCodeNotification::class, 1);

    $this->get('/admin')->assertRedirect('/admin/login');
});

it('signs the panel in once the e-mailed code is entered', function (): void {
    $component = Livewire::test(AdminLogin::class)
        ->fillForm([
            'login' => $this->admin->email,
            'password' => 'correct-password',
            'remember' => false,
        ])
        ->call('authenticate');

    expect(Auth::guard('admin')->check())->toBeFalse();

    $component
        ->set('data.multiFactor.email_code.code', sentAdminSignInCode($this->admin))
        ->call('authenticate')
        ->assertHasNoErrors();

    expect(Auth::guard('admin')->id())->toBe($this->admin->getKey());
});

it('refuses a wrong e-mailed code', function (): void {
    $component = Livewire::test(AdminLogin::class)
        ->fillForm([
            'login' => $this->admin->email,
            'password' => 'correct-password',
            'remember' => false,
        ])
        ->call('authenticate');

    $wrong = sentAdminSignInCode($this->admin) === '000000' ? '111111' : '000000';

    $component
        ->set('data.multiFactor.email_code.code', $wrong)
        ->call('authenticate')
        ->assertHasErrors(['data.multiFactor.email_code.code']);

    expect(Auth::guard('admin')->check())->toBeFalse();
});

it('keeps the account lockout in force at the code step', function (): void {
    $component = Livewire::test(AdminLogin::class)
        ->fillForm([
            'login' => $this->admin->email,
            'password' => 'correct-password',
            'remember' => false,
        ])
        ->call('authenticate');

    $code = sentAdminSignInCode($this->admin);
    $limiter = app(AuthRateLimiterService::class);

    foreach (range(1, 20) as $attempt) {
        $limiter->recordFailedLogin($this->admin->email);
    }

    $component
        ->set('data.multiFactor.email_code.code', $code)
        ->call('authenticate')
        ->assertHasErrors(['data.login']);

    expect(Auth::guard('admin')->check())->toBeFalse();
});

it('leaves the public sign-in without a second factor', function (): void {
    $user = User::factory()->create([
        'email' => 'public-user@example.com',
        'password' => Hash::make('secret-password'),
    ]);

    $this->post('/uz/login', [
        'username' => 'public-user@example.com',
        'password' => 'secret-password',
    ])->assertRedirect('/uz/dashboard');

    $this->assertAuthenticatedAs($user);

    Notification::assertNotSentTo($user, AdminPanelSignInCodeNotification::class);
});

it('mails the admin code in the branded template with the code and its lifetime', function (string $locale): void {
    $mail = (new AdminPanelSignInCodeNotification('482913', 4))
        ->locale($locale)
        ->toMail($this->admin);

    $html = (string) $mail->render();

    expect($mail->subject)->toBe(__('auth.mail.admin_sign_in_code_subject', [], $locale))
        ->and($html)->toContain('482913')
        ->and($html)->toContain(e(__('auth.mail.code_expires', ['minutes' => 4], $locale)));
})->with(['en', 'uz', 'ru', 'de', 'es']);

it('charges every wrong e-mailed code to the account lockout and then refuses the code step', function (): void {
    Log::spy();

    $component = Livewire::test(AdminLogin::class)
        ->fillForm([
            'login' => $this->admin->email,
            'password' => 'correct-password',
            'remember' => false,
        ])
        ->call('authenticate');

    $code = sentAdminSignInCode($this->admin);
    $wrong = $code === '000000' ? '111111' : '000000';
    $limiter = app(AuthRateLimiterService::class);

    foreach (range(1, 20) as $attempt) {
        if ($attempt % 5 === 0) {
            $this->travel(61)->seconds();
        }

        $component
            ->set('data.multiFactor.email_code.code', $wrong)
            ->call('authenticate')
            ->assertHasErrors(['data.multiFactor.email_code.code']);
    }

    expect(RateLimiter::attempts($limiter->accountFailureKey($this->admin->email)))->toBe(20)
        ->and($limiter->accountIsLockedOut($this->admin->email))->toBeTrue();

    $component
        ->set('data.multiFactor.email_code.code', $wrong)
        ->call('authenticate')
        ->assertHasErrors(['data.login']);

    expect(Auth::guard('admin')->check())->toBeFalse();

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $event, array $context): bool => $event === 'admin.mfa.failed'
            && (int) $context['user_id'] === (int) $this->admin->getKey()
            && ! in_array($wrong, $context, true)
            && ! in_array($this->admin->email, $context, true))
        ->times(20);
});

it('names the empty e-mail code field in the panel locale', function (string $locale, string $attribute): void {
    app()->setLocale($locale);

    $component = Livewire::test(AdminLogin::class)
        ->fillForm(['login' => $this->admin->email, 'password' => 'correct-password'])
        ->call('authenticate')
        ->set('data.multiFactor.email_code.code', '')
        ->call('authenticate');

    expect($component->errors()->first('data.multiFactor.email_code.code'))
        ->toBe(__('validation.required', ['attribute' => $attribute], $locale));

    expect(Auth::guard('admin')->check())->toBeFalse();
})->with([
    'uz' => ['uz', 'kod'],
    'en' => ['en', 'code'],
]);
