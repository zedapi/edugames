<?php

use App\Models\Country;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('renders the current country in the searchable profile country picker', function () {
    $user = User::factory()->create();
    $country = Country::query()->firstOrCreate([
        'code' => 'UZ',
    ], [
        'name' => 'Uzbekistan',
    ]);

    Profile::query()->create([
        'user_id' => $user->getKey(),
        'display_name' => $user->name,
        'country_id' => $country->getKey(),
        'locale' => 'uz',
    ]);

    $this->actingAs($user)
        ->get('/uz/profile')
        ->assertOk()
        ->assertSee('Faol seanslar')
        ->assertSee('role="tablist"', false)
        ->assertSee('id="profile-tab-profile"', false)
        ->assertSee('id="profile-tab-security"', false)
        ->assertSee('id="profile-tab-sessions"', false)
        ->assertSee('@keydown.arrow-right.prevent="moveProfileSection(1)"', false)
        ->assertSee('Davlat nomi yoki kodi')
        ->assertSee('Uzbekistan')
        ->assertSee('<input type="hidden" name="country_id" x-bind:value="form.countryId">', false)
        ->assertSee('role="listbox"', false)
        ->assertSee('\u0022country\u0022:{\u0022id\u0022:'.$country->getKey(), false)
        ->assertSee('x-text="selectedCountry().name"', false)
        ->assertSee('@click="selectCountry(country)"', false)
        ->assertDontSee('x-ref="countrySelect"', false)
        ->assertDontSee('value="'.$country->getKey().'" selected', false);
});

it('renders a confirmation modal for profile photo removal', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/uz/profile')
        ->assertOk()
        ->assertSee(__('profile.avatar_delete_confirm_title'))
        ->assertSee(__('profile.avatar_delete_confirm_text'))
        ->assertSee('@click="openAvatarDeleteConfirm"', false)
        ->assertSee('x-show="avatarDeleteConfirmOpen"', false)
        ->assertSee('role="alertdialog"', false)
        ->assertSee('aria-modal="true"', false)
        ->assertSee('x-on:keydown.tab="trapFocus($event)"', false);
});

it('waits for page Alpine factories before starting Alpine', function () {
    $appScript = file_get_contents(resource_path('js/app.js'));
    $profileScript = file_get_contents(resource_path('js/pages/profile-page.js'));

    expect($appScript)
        ->toContain('alpineFactoryNamesInDocument')
        ->toContain('startAlpineWhenPageFactoriesAreReady')
        ->toContain("typeof window[name] !== 'function'");

    expect($profileScript)
        ->toContain('emailRequestThrottleActive()')
        ->toContain('codeVerifyThrottleActive()')
        ->toContain('moveDrag(event)');
});

it('renders realtime client side validation hooks for profile details and email change forms', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/uz/profile')
        ->assertOk()
        ->assertSee('maxlength="120"', false)
        ->assertSee('maxlength="32"', false)
        ->assertSee('maxlength="191"', false)
        ->assertSee('@input="onUsernameInput"', false)
        ->assertSee('@input="onEmailInput"', false)
        ->assertSee('autocomplete="one-time-code"', false)
        ->assertSee(':disabled="!canSaveDetails()"', false)
        ->assertSee(':disabled="!canRequestEmailCode()"', false)
        ->assertSee(':disabled="!canVerifyEmailCode()"', false)
        ->assertSee(__('profile.account_delete_card_title'))
        ->assertSee(__('profile.account_delete_warning_renewal'))
        ->assertSee('@click="openAccountDeleteModal"', false)
        ->assertSee('x-show="accountDeleteModalOpen"', false)
        ->assertSee('@submit.prevent="deleteAccount"', false)
        ->assertSee('confirmAccountDeletionWithGoogle', false)
        ->assertDontSee('account_delete_code_sent_to');
});

it('keeps email change controls visible while a pending email is waiting for verification', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession([
            'profile.email_change' => [
                'email' => 'pending@example.com',
                'expires_at' => now()->addMinutes(15)->timestamp,
            ],
        ])
        ->get('/uz/profile')
        ->assertOk()
        ->assertSee('pending@example.com')
        ->assertSee(__('profile.pending_email_help'))
        ->assertSee('@click="resendEmailCode"', false)
        ->assertSee('@click="openEmailChangeEditor"', false);
});

it('uses the page locale for profile api response messages', function () {
    $user = User::factory()->create([
        'locale' => 'de',
        'name' => 'Old Name',
        'username' => 'old_username',
    ]);

    Profile::query()->create([
        'user_id' => $user->getKey(),
        'display_name' => $user->name,
        'locale' => 'de',
    ]);

    $this->actingAs($user)
        ->withHeaders(trustedBrowserApiHeaders(['X-Locale' => 'uz']))
        ->patchJson('/api/v1/me/profile', [
            'name' => 'Yangi ism',
            'username' => 'yangi_username',
            'country_id' => null,
        ])
        ->assertOk()
        ->assertJsonPath('message', "Shaxsiy ma'lumotlar yangilandi.");
});

it('returns localized profile api validation messages', function () {
    User::factory()->create([
        'username' => 'band_username',
    ]);

    $user = User::factory()->create([
        'locale' => 'en',
        'username' => 'current_username',
    ]);

    $this->actingAs($user)
        ->withHeaders(trustedBrowserApiHeaders(['X-Locale' => 'uz']))
        ->patchJson('/api/v1/me/profile', [
            'name' => 'Yangi ism',
            'username' => 'band_username',
            'country_id' => null,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['username'])
        ->assertJsonPath('errors.username.0.message', trans('validation.unique', [
            'attribute' => trans('auth.username', [], 'uz'),
        ], 'uz'));
});

it('names every login history pager control', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->get('/uz/profile')
        ->assertOk();

    $content = $response->getContent();
    $anchor = (int) strpos($content, 'goToLoginHistoryPage');
    $pager = substr($content, (int) strrpos(substr($content, 0, $anchor), '<nav'));
    $pager = substr($pager, 0, (int) strpos($pager, '</nav>'));

    expect($pager)->toContain(__('pagination.previous', [], 'uz'))
        ->toContain(__('pagination.next', [], 'uz'))
        ->toContain("replacePlaceholder('".__('pagination.page', [], 'uz')."', ':page', item.page)");
});
