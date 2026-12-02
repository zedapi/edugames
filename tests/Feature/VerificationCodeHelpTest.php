<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('tells a user waiting for a sign-up code what to check and how to sign in with Google', function (string $locale): void {
    $user = User::factory()->unverified()->create(['email' => 'code-help-'.$locale.'@example.com']);

    app()->setLocale($locale);

    $this->withSession(['auth.pending_verification_user_id' => $user->getKey()])
        ->get('/'.$locale.'/register/verify')
        ->assertOk()
        ->assertSeeText(__('auth.code_help_title'))
        ->assertSeeText(__('auth.code_help_inbox_full_link'))
        ->assertSeeText(__('auth.code_help_google_link'))
        ->assertSee('https://support.google.com/mail/?p=OverQuotaTemp&amp;hl='.$locale.'" target="_blank" rel="noopener noreferrer"', false)
        ->assertSee('href="/'.$locale.'/login"', false);
})->with(['uz', 'en', 'ru', 'de', 'es']);

it('serves the same reset code page whether or not the e-mail belongs to an account', function (): void {
    $this->freezeTime();
    $known = User::factory()->create();

    $this->post('/uz/forgot-password', ['email' => $known->email])->assertRedirect('/uz/forgot-password/verify');
    $knownPage = $this->get('/uz/forgot-password/verify')->assertOk()->assertSeeText(__('auth.code_help_title'));

    $this->flushSession();
    $this->post('/uz/forgot-password', ['email' => 'nobody@example.test'])->assertRedirect('/uz/forgot-password/verify');
    $decoyPage = $this->get('/uz/forgot-password/verify')->assertOk()->assertSeeText(__('auth.code_help_title'));

    $normalize = fn (string $html): string => (string) preg_replace(
        ['/<!-- Livewire Styles -->.*?<\/style>\s*/s', '/<!-- Livewire Scripts -->\s*/', '/<script src="[^"]*livewire[^"]*"[^>]*><\/script>\s*/', '/nonce="[^"]*"/', '/(name="_token" value|name="csrf-token" content)="[^"]*"/', '/theme-menu-[0-9a-f-]{36}/'],
        ['', '', '', 'nonce=""', '$1=""', 'theme-menu-'],
        $html,
    );

    expect($normalize((string) $knownPage->getContent()))->toBe($normalize((string) $decoyPage->getContent()))
        ->and((string) $knownPage->getContent())->not->toContain($known->email);
});
