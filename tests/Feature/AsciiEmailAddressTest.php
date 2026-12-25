<?php

use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\AuthVerificationCode;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    publishLegalArchive();
});

dataset('address format refusals', [
    'en' => ['en', 'Invalid email format.'],
    'uz' => ['uz', "Noto'g'ri email format."],
    'ru' => ['ru', 'Неверный формат email.'],
    'de' => ['de', 'Ungültiges E-Mail-Format.'],
    'es' => ['es', 'Formato de email no válido.'],
]);

function registrationWith(string $email): array
{
    return [
        'name' => 'Anna Teacher',
        'username' => 'anna_teacher',
        'email' => $email,
        'password' => 'secret123',
        'password2' => 'secret123',
        'legal_accept' => '1',
    ];
}

function emailErrors(): array
{
    return session('errors')?->get('email') ?? [];
}

function superadminPanel(): User
{
    test()->seed(RolesAndPermissionsSeeder::class);
    config()->set('broadcasting.default', 'null');
    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));
    Filament::setCurrentPanel(config('admin.panel.id'));
    test()->actingAs($superadmin, 'admin');

    return $superadmin;
}

it('refuses a non-ASCII address at registration', function (string $locale, string $message): void {
    $this->from("/{$locale}/register")->post("/{$locale}/register", registrationWith('ánna@example.com'))
        ->assertRedirect("/{$locale}/register");

    expect(emailErrors())->toBe([$message])
        ->and(User::query()->count())->toBe(0);
})->with('address format refusals');

it('registers an address on a punycode domain', function (): void {
    $this->post('/uz/register', registrationWith('anna@xn--exmple-qta.com'))
        ->assertRedirect('/uz/register/verify')
        ->assertSessionHasNoErrors();

    expect(User::query()->where('email', 'anna@xn--exmple-qta.com')->exists())->toBeTrue();
});

it('refuses a non-ASCII address when a pending registration changes it', function (string $locale, string $message): void {
    $user = User::factory()->create(['email' => 'anna@example.com', 'email_verified_at' => null]);

    $this->withSession(['auth.pending_verification_user_id' => $user->getKey()])
        ->from("/{$locale}/register/verify")
        ->post("/{$locale}/register/verify/email", ['email' => 'anna@exámple.com'])
        ->assertRedirect("/{$locale}/register/verify");

    expect(emailErrors())->toBe([$message])
        ->and(session('auth.pending_email_candidate'))->toBeNull()
        ->and(AuthVerificationCode::query()->count())->toBe(0);
})->with('address format refusals');

it('refuses a non-ASCII address in the profile e-mail change', function (string $locale, string $message): void {
    $user = User::factory()->create([
        'email' => 'anna@example.com',
        'created_at' => now()->subDays(30),
        'email_verified_at' => now()->subDays(30),
    ]);

    actingAsRecently($this, $user)
        ->withHeaders(trustedBrowserApiHeaders(['X-Locale' => $locale]))
        ->postJson('/api/v1/me/profile/email-change', ['email' => 'anna@exámple.com'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonCount(1, 'errors.email')
        ->assertJsonPath('errors.email.0.message', $message);

    expect(AuthVerificationCode::query()->count())->toBe(0);
})->with('address format refusals');

it('gives a non-ASCII password reset address one answer for a known and an unknown account', function (string $locale, string $message): void {
    Queue::fake();
    User::factory()->create(['email' => 'ánna@example.com']);
    $answers = [];

    foreach (['ánna@example.com', 'bóris@example.com'] as $email) {
        $response = $this->from("/{$locale}/forgot-password")->post("/{$locale}/forgot-password", ['email' => $email]);
        $answers[] = [$response->getStatusCode(), $response->headers->get('Location'), emailErrors(), session('status')];
    }

    expect($answers[0])->toBe($answers[1])
        ->and($answers[0][2])->toBe([$message])
        ->and(session('auth.password_reset_user_id'))->toBeNull()
        ->and(session('auth.password_reset_decoy'))->toBeNull()
        ->and(session('auth.password_reset_address'))->toBeNull();
    Queue::assertNothingPushed();
})->with('address format refusals');

it('gives a malformed non-ASCII password reset address a single message', function (): void {
    $this->from('/uz/forgot-password')->post('/uz/forgot-password', ['email' => 'ánna.example.com']);

    expect(emailErrors())->toBe(["Noto'g'ri email format."]);
});

it('gives a malformed non-ASCII profile address a single message', function (): void {
    actingAsRecently($this, User::factory()->create())
        ->withHeaders(trustedBrowserApiHeaders(['X-Locale' => 'uz']))
        ->postJson('/api/v1/me/profile/email-change', ['email' => 'ánna.example.com'])
        ->assertUnprocessable()
        ->assertJsonCount(1, 'errors.email')
        ->assertJsonPath('errors.email.0.message', "Noto'g'ri email format.");
});

it('keeps an administrator reset link working for a non-ASCII address on file', function (): void {
    $user = User::factory()->create(['email' => 'ánna@example.com']);

    $this->post('/uz/forgot-password/reset', [
        'email' => 'ánna@example.com',
        'token' => Password::broker()->createToken($user),
        'password' => 'newsecret123',
        'password2' => 'newsecret123',
    ])->assertSessionHasNoErrors();

    expect(Password::broker()->getUser(['email' => 'ánna@example.com'])->password)->not->toBe($user->password);
});

it('refuses a non-ASCII address for a new panel user', function (string $locale, string $message): void {
    superadminPanel();
    app()->setLocale($locale);

    $form = Livewire::test(CreateUser::class)->fillForm([
        'name' => 'Anna Teacher',
        'username' => 'anna_teacher',
        'email' => 'ánna@example.com',
        'locale' => 'uz',
        'password' => 'secret123',
        'roles' => Role::query()->where('name', config('admin.roles.user'))->firstOrFail()->getKey(),
    ])->call('create')->assertHasFormErrors(['email']);

    expect($form->errors()->get('data.email'))->toBe([$message])
        ->and(User::query()->where('username', 'anna_teacher')->exists())->toBeFalse();
})->with([
    'en' => ['en', 'Invalid email format.'],
    'uz' => ['uz', "Noto'g'ri email format."],
]);

it('saves a panel record whose non-ASCII address is unchanged', function (): void {
    superadminPanel();
    $target = User::factory()->create(['name' => 'Before', 'email' => 'ánna@example.com']);
    $target->assignRole(config('admin.roles.user'));

    Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])
        ->fillForm(['name' => 'After'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($target->fresh()->name)->toBe('After')
        ->and($target->fresh()->email)->toBe('ánna@example.com');
});

it('refuses to change a panel record to another non-ASCII address', function (): void {
    superadminPanel();
    $target = User::factory()->create(['email' => 'ánna@example.com']);
    $target->assignRole(config('admin.roles.user'));

    Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])
        ->fillForm(['email' => 'anná@example.com'])
        ->call('save')
        ->assertHasFormErrors(['email']);

    expect($target->fresh()->email)->toBe('ánna@example.com');
});
