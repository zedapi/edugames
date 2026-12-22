<?php

use App\Models\ContentSet;
use App\Models\PaymentProvider;
use App\Models\SavedItem;
use App\Models\User;
use App\Services\Auth\AuthCodeService;
use App\Services\Games\GameContentService;
use App\Services\Profile\AccountDeletionService;
use App\Services\Profile\AccountErasureService;
use App\Services\Profile\AccountRestoreService;
use App\Support\AccountDeletionWindow;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);

    config([
        'edugames.account_deletion.enabled' => true,
        'edugames.account_deletion.window_days' => 30,
        'edugames.account_deletion.effective_from' => null,
        'edugames.account_deletion.fingerprint_secret' => 'account-fingerprint-test-secret',
        'edugames.account_deletion.fingerprint_key_version' => 1,
    ]);
});

function windowUser(array $attributes = []): User
{
    return User::factory()->create(array_merge([
        'password' => Hash::make('Correct-horse-1'),
        'email_verified_at' => now(),
    ], $attributes));
}

function windowSet(User $owner, string $visibility, string $title = 'Set'): ContentSet
{
    return ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => $title,
        'type' => GameContentService::SET_TYPE,
        'visibility' => $visibility,
        'status' => $visibility === 'public' ? 'published' : 'draft',
        'language' => 'uz',
        'items_count' => 1,
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]);
}

function windowSavedItem(User $user): SavedItem
{
    return SavedItem::query()->create([
        'user_id' => $user->getKey(),
        'item_type' => 'crossword',
        'visibility' => SavedItem::VISIBILITY_PUBLIC,
        'status' => SavedItem::STATUS_PUBLISHED,
        'tags' => [],
        'title' => 'Saved material',
        'payload' => ['version' => 1, 'data' => []],
        'metadata' => ['topic' => 'Math'],
        'language' => 'uz',
    ]);
}

function windowPreferenceRow(User $user): void
{
    DB::table('user_email_preferences')->insert([
        'user_id' => $user->getKey(),
        'category' => 'product_updates',
        'state' => 'subscribed',
        'source' => 'profile',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('closes the account without emptying it while the window is live', function (): void {
    $user = windowUser();
    $public = windowSet($user, 'public', 'Published set');
    $private = windowSet($user, 'private', 'Draft set');
    $saved = windowSavedItem($user);
    windowPreferenceRow($user);

    app(AccountDeletionService::class)->delete($user->fresh());

    $closed = User::onlyTrashed()->where('id', $user->getKey())->first();

    expect($closed)->not->toBeNull()
        ->and($closed->self_erased_at)->not->toBeNull()
        ->and($closed->identity_erased_at)->toBeNull()
        ->and($closed->remember_token)->toBeNull();

    // Waits for the erasure: the account must still be usable after a restore.
    expect(DB::table('user_email_preferences')->where('user_id', $user->getKey())->exists())->toBeTrue()
        ->and(DB::table('content_sets')->where('id', $public->getKey())->whereNull('deleted_at')->exists())->toBeTrue();

    // Ends with the close: the public page and the draft.
    expect(DB::table('saved_items')->where('id', $saved->getKey())->whereNotNull('deleted_at')->exists())->toBeTrue()
        ->and(DB::table('content_sets')->where('id', $private->getKey())->whereNotNull('deleted_at')->exists())->toBeTrue();
});

it('purges the deferred rows at once while the window is off', function (): void {
    config(['edugames.account_deletion.enabled' => false]);

    $user = windowUser();
    windowPreferenceRow($user);
    $saved = windowSavedItem($user);

    app(AccountDeletionService::class)->delete($user->fresh());

    expect(DB::table('user_email_preferences')->where('user_id', $user->getKey())->exists())->toBeFalse()
        ->and(DB::table('saved_items')->where('id', $saved->getKey())->whereNotNull('deleted_at')->exists())->toBeTrue();
});

it('restores a closed account and only the rows the close trashed', function (): void {
    $user = windowUser();
    $ownDraft = windowSet($user, 'private', 'Deleted by the holder');
    // A minute earlier, because the close marks its own rows by the second it ran in.
    $this->travel(-1)->minutes();
    $ownDraft->delete();
    $this->travelBack();

    $closedDraft = windowSet($user, 'private', 'Trashed by the close');
    $saved = windowSavedItem($user);

    app(AccountDeletionService::class)->delete($user->fresh());

    $closed = User::onlyTrashed()->where('id', $user->getKey())->first();
    $restored = app(AccountRestoreService::class)->restore($closed, AccountRestoreService::VIA_SUPPORT);

    expect($restored)->not->toBeNull()
        ->and($restored->self_erased_at)->toBeNull()
        ->and($restored->trashed())->toBeFalse()
        ->and(DB::table('content_sets')->where('id', $closedDraft->getKey())->whereNull('deleted_at')->exists())->toBeTrue()
        ->and(DB::table('saved_items')->where('id', $saved->getKey())->whereNull('deleted_at')->exists())->toBeTrue()
        // The set the holder had deleted themselves stays deleted.
        ->and(DB::table('content_sets')->where('id', $ownDraft->getKey())->whereNotNull('deleted_at')->exists())->toBeTrue();
});

it('refuses a restore outside the window, after erasure and for an administrator deletion', function (): void {
    $restores = app(AccountRestoreService::class);

    $expired = windowUser();
    app(AccountDeletionService::class)->delete($expired->fresh());
    User::onlyTrashed()->where('id', $expired->getKey())->update(['deleted_at' => now()->subDays(31)]);
    expect($restores->restorable(User::onlyTrashed()->where('id', $expired->getKey())->first()))->toBeFalse();

    $erased = windowUser();
    app(AccountDeletionService::class)->delete($erased->fresh());
    User::onlyTrashed()->where('id', $erased->getKey())->update(['identity_erased_at' => now()]);
    expect($restores->restorable(User::onlyTrashed()->where('id', $erased->getKey())->first()))->toBeFalse();

    $byAdmin = windowUser();
    $byAdmin->delete();
    expect($restores->restorable(User::onlyTrashed()->where('id', $byAdmin->getKey())->first()))->toBeFalse();

    config(['edugames.account_deletion.enabled' => false]);
    $closed = windowUser();
    app(AccountDeletionService::class)->delete($closed->fresh());
    config(['edugames.account_deletion.enabled' => false]);
    expect($restores->restorable(User::onlyTrashed()->where('id', $closed->getKey())->first()))->toBeFalse();
});

it('opens the restore door for the holder\'s own password and for nothing else', function (): void {
    $user = windowUser(['email' => 'closed@example.test']);
    app(AccountDeletionService::class)->delete($user->fresh());

    $this->post('/uz/login', ['username' => 'closed@example.test', 'password' => 'wrong-password'])
        ->assertSessionHasErrors('username');

    expect(DB::table('auth_verification_codes')->where('user_id', $user->getKey())->exists())->toBeFalse();

    $this->post('/uz/login', ['username' => 'closed@example.test', 'password' => 'Correct-horse-1'])
        ->assertRedirect('/uz/account/restore');

    expect(DB::table('auth_verification_codes')
        ->where('user_id', $user->getKey())
        ->where('purpose', AuthCodeService::PURPOSE_ACCOUNT_RESTORE)
        ->exists())->toBeTrue();
});

it('erases the identity, clears the payment traces and remembers the address', function (): void {
    $user = windowUser(['email' => 'erase-me@example.test', 'username' => 'erase-me']);
    windowPreferenceRow($user);

    $provider = PaymentProvider::query()->create(['code' => 'click', 'name' => 'Click', 'is_active' => true]);

    DB::table('payments')->insert([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => 100000,
        'currency' => 'UZS',
        'status' => 'paid',
        'client_ip' => '203.0.113.9',
        'is_synthetic' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    app(AccountDeletionService::class)->delete($user->fresh());

    $closed = User::onlyTrashed()->where('id', $user->getKey())->first();
    app(AccountErasureService::class)->erase($closed);

    $erased = User::onlyTrashed()->where('id', $user->getKey())->first();

    expect($erased->identity_erased_at)->not->toBeNull()
        ->and($erased->name)->toBe('erased')
        ->and($erased->email)->toBe('erased+'.$user->getKey().'@users.invalid')
        ->and($erased->username)->toBeNull()
        ->and($erased->referral_code)->toBeNull()
        ->and(Hash::check('Correct-horse-1', (string) $erased->password))->toBeFalse()
        ->and(DB::table('user_email_preferences')->where('user_id', $user->getKey())->exists())->toBeFalse()
        ->and(DB::table('payments')->where('user_id', $user->getKey())->whereNotNull('client_ip')->exists())->toBeFalse();

    $fingerprint = hash_hmac('sha256', 'erase-me@example.test', 'account-fingerprint-test-secret');

    expect(DB::table('gift_address_fingerprints')->where('email_fingerprint', $fingerprint)->exists())->toBeTrue();
});

it('refuses to erase without a fingerprint secret', function (): void {
    $user = windowUser();
    app(AccountDeletionService::class)->delete($user->fresh());
    config(['edugames.account_deletion.fingerprint_secret' => null]);

    $closed = User::onlyTrashed()->where('id', $user->getKey())->first();

    expect(fn () => app(AccountErasureService::class)->erase($closed))
        ->toThrow(RuntimeException::class);

    expect(User::onlyTrashed()->where('id', $user->getKey())->first()->identity_erased_at)->toBeNull();
});

it('hands a re-registered address its free plan with the one-time allowance already spent', function (): void {
    $spent = AccountDeletionWindow::fingerprint('returning@example.test');

    DB::table('gift_address_fingerprints')->insert([
        'email_fingerprint' => $spent,
        'key_version' => 1,
        'gift_spent' => true,
        'erased_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $returning = User::factory()->create(['email' => 'returning@example.test']);
    $grant = app(App\Services\Billing\FreeSubscriptionService::class)->ensure($returning->fresh());

    expect($grant)->not->toBeNull();

    $usage = app(App\Services\Materials\MaterialUsageService::class)
        ->snapshot($returning->fresh(), 'presentation');

    expect($usage['remaining'])->toBe(0);

    $fresh = User::factory()->create(['email' => 'first-time@example.test']);
    app(App\Services\Billing\FreeSubscriptionService::class)->ensure($fresh->fresh());

    expect(app(App\Services\Materials\MaterialUsageService::class)->snapshot($fresh->fresh(), 'presentation')['remaining'])
        ->toBeGreaterThan(0);
});

it('erases only the accounts past the window, and only with --apply', function (): void {
    $past = windowUser(['email' => 'past@example.test']);
    $recent = windowUser(['email' => 'recent@example.test']);

    app(AccountDeletionService::class)->delete($past->fresh());
    app(AccountDeletionService::class)->delete($recent->fresh());

    User::onlyTrashed()->where('id', $past->getKey())->update([
        'deleted_at' => now()->subDays(31),
        'self_erased_at' => now()->subDays(31),
    ]);

    $this->artisan('profile:erase-closed-accounts')->assertExitCode(0);

    expect(User::onlyTrashed()->where('id', $past->getKey())->first()->identity_erased_at)->toBeNull();

    $this->artisan('profile:erase-closed-accounts --apply')->assertExitCode(0);

    expect(User::onlyTrashed()->where('id', $past->getKey())->first()->identity_erased_at)->not->toBeNull()
        ->and(User::onlyTrashed()->where('id', $recent->getKey())->first()->identity_erased_at)->toBeNull();
});

it('leaves an account closed before the effective date to the owner', function (): void {
    config(['edugames.account_deletion.effective_from' => now()->subDays(10)->toDateString()]);

    $old = windowUser();
    app(AccountDeletionService::class)->delete($old->fresh());
    User::onlyTrashed()->where('id', $old->getKey())->update([
        'deleted_at' => now()->subDays(60),
        'self_erased_at' => now()->subDays(60),
    ]);

    $this->artisan('profile:erase-closed-accounts --apply')->assertExitCode(0);

    expect(User::onlyTrashed()->where('id', $old->getKey())->first()->identity_erased_at)->toBeNull();
});
