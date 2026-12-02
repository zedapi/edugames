<?php

use App\Filament\Resources\Users\Pages\CreateUser;
use App\Models\LegalDocumentVersion;
use App\Models\User;
use App\Models\UserConsent;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    publishLegalArchive();
    LegalDocumentVersion::query()->where('document', 'privacy')->delete();
});

it('answers a Google sign-up with registration unavailable and creates no account while privacy is unpublished', function (): void {
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'google-access-token',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
        ]),
        'https://www.googleapis.com/oauth2/v3/userinfo' => Http::response([
            'sub' => 'google-unpublished-privacy',
            'email' => 'google-unpublished@example.com',
            'email_verified' => true,
            'name' => 'Google Applicant',
        ]),
    ]);

    $this->withSession(['auth.google_state' => 'google-state', 'auth.google_action' => 'register'])
        ->withCookie('locale', 'uz')
        ->get('/auth/google/callback?state=google-state&code=google-code')
        ->assertRedirect('/uz/register')
        ->assertSessionHasErrors(['google' => __('auth.messages.registration_unavailable')]);

    expect(User::withTrashed()->where('email', 'google-unpublished@example.com')->exists())->toBeFalse()
        ->and(UserConsent::query()->count())->toBe(0);
});

it('leaves no account behind when the panel create page meets an unpublished privacy version', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->create();
    $admin->assignRole(config('admin.roles.superadmin'));
    $role = Role::query()->where('name', config('admin.roles.user'))->firstOrFail();

    $attempt = fn () => Livewire::actingAs($admin, 'admin')
        ->test(CreateUser::class)
        ->fillForm([
            'name' => 'Panel Applicant',
            'username' => 'panel_applicant',
            'email' => 'panel-unpublished@example.com',
            'locale' => 'uz',
            'password' => 'secret123',
            'roles' => $role->getKey(),
        ])
        ->call('create');

    expect($attempt)->toThrow(App\Exceptions\LegalArchiveUnavailableException::class);

    expect(User::withTrashed()->where('email', 'panel-unpublished@example.com')->exists())->toBeFalse()
        ->and(UserConsent::query()->count())->toBe(0);
});
