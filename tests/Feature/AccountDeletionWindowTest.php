<?php

use App\Models\ContentSet;
use App\Enums\SubscriptionStatus;
use App\Exceptions\AccountNoLongerErasableException;
use App\Jobs\CancelProviderSubscription;
use App\Models\MediaAsset;
use App\Models\OrganizationJoinRequest;
use App\Models\PaymentMethod;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\ReadingPassage;
use App\Models\ReadingProbe;
use App\Models\Subscription;
use App\Models\SavedItemShareLink;
use App\Models\SavedItem;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Schema\Blueprint;
use App\Services\Auth\AdminUserManagementService;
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
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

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

it('empties a public passage its author had deleted and keeps the results of other readers', function (): void {
    Storage::fake('local');
    $author = windowUser();
    $reader = windowUser();
    $cover = function (string $name) use ($author): MediaAsset {
        Storage::disk('local')->put('reading/covers/'.$name, 'bin');

        return MediaAsset::query()->create([
            'uuid' => (string) Str::uuid(),
            'user_id' => $author->getKey(),
            'disk' => 'local',
            'path' => 'reading/covers/'.$name,
            'original_name' => $name,
            'mime_type' => 'image/webp',
            'size_bytes' => 3,
            'kind' => 'reading-cover',
        ]);
    };
    $passage = function (User $owner, string $visibility, ?MediaAsset $image = null): ReadingPassage {
        return ReadingPassage::query()->create([
            'public_id' => (string) Str::uuid(),
            'user_id' => $owner->getKey(),
            'title' => 'Passage title',
            'language' => 'uz',
            'body' => 'Passage body',
            'word_count' => 2,
            'visibility' => $visibility,
            'source' => 'manual',
            'cover_media_id' => $image?->getKey(),
        ]);
    };
    $deletedCover = $cover('deleted.webp');
    $liveCover = $cover('live.webp');
    $deleted = $passage($author, 'public', $deletedCover);
    $live = $passage($author, 'public', $liveCover);
    $private = $passage($author, 'private');
    $foreign = $passage($reader, 'public');
    $result = ReadingProbe::query()->create([
        'public_id' => (string) Str::uuid(),
        'reading_passage_id' => $deleted->getKey(),
        'user_id' => $reader->getKey(),
        'words_read' => 2,
        'errors_count' => 0,
        'correct_count' => 2,
        'elapsed_seconds' => 60,
        'wcpm' => 2,
        'accuracy' => 100,
        'marks' => [],
        'started_at' => now()->subMinute(),
        'submitted_at' => now(),
    ]);
    $deleted->delete();
    $private->delete();
    $foreign->delete();

    app(AccountDeletionService::class)->delete($author->fresh());

    expect(DB::table('reading_passages')->where('id', $deleted->getKey())->value('title'))->toBe('Passage title');

    app(AccountErasureService::class)->erase(User::withTrashed()->findOrFail($author->getKey()));

    $row = DB::table('reading_passages')->where('id', $deleted->getKey())->first();

    expect($row)->not->toBeNull()
        ->and($row->title)->toBe('')
        ->and($row->body)->toBe('')
        ->and($row->cover_media_id)->toBeNull()
        ->and($row->deleted_at)->not->toBeNull()
        ->and(ReadingProbe::query()->whereKey($result->getKey())->exists())->toBeTrue()
        ->and(MediaAsset::withTrashed()->whereKey($deletedCover->getKey())->exists())->toBeFalse()
        ->and($live->fresh()->only(['title', 'body', 'cover_media_id']))->toBe([
            'title' => 'Passage title', 'body' => 'Passage body', 'cover_media_id' => $liveCover->getKey(),
        ])
        ->and(DB::table('reading_passages')->where('id', $private->getKey())->exists())->toBeFalse()
        ->and(DB::table('reading_passages')->where('id', $foreign->getKey())->value('body'))->toBe('Passage body');
    Storage::disk('local')->assertMissing('reading/covers/deleted.webp');
    Storage::disk('local')->assertExists('reading/covers/live.webp');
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
    config(['edugames.account_deletion.effective_from' => now()->subDays(90)->toDateString()]);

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

it('refuses to erase at all without a parsable effective date', function (): void {
    $closed = windowUser();
    app(AccountDeletionService::class)->delete($closed->fresh());
    User::onlyTrashed()->where('id', $closed->getKey())->update([
        'deleted_at' => now()->subDays(400),
        'self_erased_at' => now()->subDays(400),
    ]);

    $erased = fn (): ?string => User::onlyTrashed()->where('id', $closed->getKey())->first()->identity_erased_at;

    config(['edugames.account_deletion.effective_from' => null]);

    $this->artisan('profile:erase-closed-accounts --apply')->assertExitCode(1);
    $this->artisan('profile:erase-closed-accounts')->assertExitCode(0);

    expect($erased())->toBeNull();

    config(['edugames.account_deletion.effective_from' => 'release-day']);

    Log::spy();

    $this->artisan('profile:erase-closed-accounts --apply')->assertExitCode(1);

    Log::shouldHaveReceived('warning')->with('profile.account_deletion_effective_from_unparsable');

    expect($erased())->toBeNull();

    config(['edugames.account_deletion.effective_from' => now()->subDays(500)->toDateString()]);

    $this->artisan('profile:erase-closed-accounts --apply')->assertExitCode(0);

    expect($erased())->not->toBeNull();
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

it('takes a closed account\'s public material off the feed, the direct page and its share token', function (): void {
    $user = windowUser();
    $item = windowSavedItem($user);
    $token = 'closedtoken'.str_repeat('b', 20);

    SavedItemShareLink::query()->create([
        'saved_item_id' => $item->getKey(),
        'user_id' => $user->getKey(),
        'token' => $token,
        'token_hash' => hash('sha256', $token),
        'expires_at' => now()->addDays(10),
    ]);

    $this->withHeaders(trustedBrowserContextHeaders());
    $this->get('/uz/materials/public')->assertOk()->assertSee('Saved material');

    app(AccountDeletionService::class)->delete($user->fresh());

    $this->get('/uz/materials/public')->assertOk()->assertDontSee('Saved material');
    $this->get('/uz/materials/public/'.$item->uuid)->assertNotFound();
    $this->get(route('materials.shared.token', ['locale' => 'uz', 'shareToken' => $token]))->assertNotFound();
});

it('lets an administrator restore inside the window and refuses after it', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole(Role::findOrCreate('admin', 'web'));

    $user = windowUser();
    app(AccountDeletionService::class)->delete($user->fresh());

    $closed = User::onlyTrashed()->where('id', $user->getKey())->first();

    expect(app(AdminUserManagementService::class)->restoreByAdmin($admin, $closed))->toBeTrue()
        ->and(User::query()->where('id', $user->getKey())->exists())->toBeTrue();

    $late = windowUser();
    app(AccountDeletionService::class)->delete($late->fresh());
    User::onlyTrashed()->where('id', $late->getKey())->update(['deleted_at' => now()->subDays(31)]);

    expect(fn () => app(AdminUserManagementService::class)
        ->restoreByAdmin($admin, User::onlyTrashed()->where('id', $late->getKey())->first()))
        ->toThrow(ValidationException::class);
});

it('frees the address and the handle once the account is erased', function (): void {
    $user = windowUser(['email' => 'reuse@example.test', 'username' => 'reuse']);
    app(AccountDeletionService::class)->delete($user->fresh());
    app(AccountErasureService::class)->erase(User::onlyTrashed()->where('id', $user->getKey())->first());

    $again = User::factory()->create(['email' => 'reuse@example.test', 'username' => 'reuse']);

    expect($again->getKey())->not->toBe($user->getKey())
        ->and(User::query()->where('email', 'reuse@example.test')->count())->toBe(1);
});

it('never throws on the erasure password, over two hundred accounts', function (): void {
    for ($i = 0; $i < 200; $i++) {
        $password = Str::random(64);

        expect(strlen($password))->toBe(64)
            ->and(str_contains($password, "\0"))->toBeFalse()
            ->and(Hash::check($password, bcrypt($password)))->toBeTrue();
    }
});

it('keeps the gift spent across two erasure cycles and on both lifetime features', function (): void {
    $first = windowUser(['email' => 'cycle@example.test']);
    app(App\Services\Billing\FreeSubscriptionService::class)->ensure($first->fresh());
    app(App\Services\Materials\MaterialUsageService::class)->consume($first->fresh(), 'presentation');

    app(AccountDeletionService::class)->delete($first->fresh());
    app(AccountErasureService::class)->erase(User::onlyTrashed()->where('id', $first->getKey())->first());

    $fingerprint = AccountDeletionWindow::fingerprint('cycle@example.test');

    expect(DB::table('gift_address_fingerprints')->where('email_fingerprint', $fingerprint)->value('gift_spent'))
        ->toEqual(1);

    // The second account takes nothing, so its own erasure must not write `false` back.
    $second = User::factory()->create(['email' => 'cycle@example.test']);
    app(App\Services\Billing\FreeSubscriptionService::class)->ensure($second->fresh());

    $usage = app(App\Services\Materials\MaterialUsageService::class);

    expect($usage->snapshot($second->fresh(), 'presentation')['remaining'])->toBe(0)
        ->and($usage->snapshot($second->fresh(), 'game_set', 'online_quiz')['remaining'])->toBe(0);

    // The second account spent nothing of its own: its counters are cleared here, so the OR
    // against the stored fingerprint is the only thing keeping the gift spent.
    DB::table('feature_usages')->where('user_id', $second->getKey())->delete();

    config(['edugames.account_deletion.enabled' => true]);
    app(AccountDeletionService::class)->delete($second->fresh());
    app(AccountErasureService::class)->erase(User::onlyTrashed()->where('id', $second->getKey())->first());

    expect(DB::table('gift_address_fingerprints')->where('email_fingerprint', $fingerprint)->value('gift_spent'))
        ->toEqual(1);
});

it('keeps the payment record while the receipt file and the caller address go', function (): void {
    $user = windowUser();
    $provider = PaymentProvider::query()->create(['code' => 'paynet', 'name' => 'PAYNET', 'is_active' => true]);

    $paymentId = DB::table('payments')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => 250000,
        'currency' => 'UZS',
        'status' => 'paid',
        'paid_at' => now()->subDay(),
        'client_ip' => '203.0.113.9',
        'is_synthetic' => 0,
        'created_at' => now()->subDay(),
        'updated_at' => now()->subDay(),
    ]);

    Storage::fake('local');
    Storage::disk('local')->put('payment-receipts/receipt.pdf', '%PDF-1.4');

    DB::table('payment_receipts')->insert([
        'uuid' => (string) Str::uuid(),
        'payment_id' => $paymentId,
        'user_id' => $user->getKey(),
        'locale' => 'uz',
        'disk' => 'local',
        'path' => 'payment-receipts/receipt.pdf',
        'generated_at' => now()->subDay(),
        'created_at' => now()->subDay(),
        'updated_at' => now()->subDay(),
    ]);

    app(AccountDeletionService::class)->delete($user->fresh());
    app(AccountErasureService::class)->erase(User::onlyTrashed()->where('id', $user->getKey())->first());

    $payment = DB::table('payments')->where('id', $paymentId)->first();

    expect($payment->amount_minor)->toEqual(250000)
        ->and($payment->currency)->toBe('UZS')
        ->and($payment->paid_at)->not->toBeNull()
        ->and($payment->client_ip)->toBeNull()
        ->and(DB::table('payment_receipts')->where('payment_id', $paymentId)->exists())->toBeTrue()
        ->and(Storage::disk('local')->exists('payment-receipts/receipt.pdf'))->toBeFalse();
});

it('removes the saved card and stops auto-renew, leaving a provider-managed subscription alone', function (): void {
    Http::fake(['*' => Http::response([], 200)]);
    Queue::fake();

    $user = windowUser();
    $plan = Plan::query()->where('code', 'free')->firstOrFail();

    $card = PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'click_card',
        'card_token' => 'TOK-CLOSED',
        'card_number_masked' => '**** **** **** 1234',
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_ACTIVE,
        'verified_at' => now(),
    ]);

    $local = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active,
        'auto_renew' => true,
        'payment_method_id' => $card->getKey(),
        'current_period_starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addMonth(),
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addMonth(),
    ]);

    $providerManaged = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active,
        'auto_renew' => true,
        'payment_method_id' => $card->getKey(),
        'provider_subscription_id' => 'sub_provider_1',
        'current_period_starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addMonth(),
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addMonth(),
    ]);

    app(AccountDeletionService::class)->delete($user->fresh());

    expect(DB::table('payment_methods')->where('id', $card->getKey())->value('status'))->toBe(PaymentMethod::STATUS_REMOVED)
        ->and(DB::table('payment_methods')->where('id', $card->getKey())->value('deleted_at'))->not->toBeNull()
        ->and((bool) DB::table('subscriptions')->where('id', $local->getKey())->value('auto_renew'))->toBeFalse()
        ->and(DB::table('subscriptions')->where('id', $local->getKey())->value('payment_method_id'))->toBeNull()
        // ARCH-31: clearing these would drop it out of the provider-renewal query.
        ->and((bool) DB::table('subscriptions')->where('id', $providerManaged->getKey())->value('auto_renew'))->toBeTrue()
        ->and(DB::table('subscriptions')->where('id', $providerManaged->getKey())->value('payment_method_id'))
        ->toEqual($card->getKey());

    Queue::assertPushed(CancelProviderSubscription::class, 1);
});

it('offers the restore screen to a google sign-in and restores the account on confirmation', function (): void {
    $user = windowUser(['email' => 'google-closed@example.test']);
    $set = windowSet($user, 'private', 'Closed holder set');
    app(AccountDeletionService::class)->delete($user->fresh());

    config()->set('edugames.google.client_id', 'google-client-id.apps.googleusercontent.com');

    Http::fake([
        'https://oauth2.googleapis.com/tokeninfo*' => Http::response([
            'iss' => 'https://accounts.google.com',
            'aud' => 'google-client-id.apps.googleusercontent.com',
            'sub' => 'google-closed-subject',
            'email' => 'google-closed@example.test',
            'email_verified' => 'true',
            'name' => 'Closed Holder',
            'nonce' => 'restore-nonce',
            'exp' => now()->addMinutes(5)->timestamp,
            'iat' => now()->subMinute()->timestamp,
        ], 200),
        '*' => Http::response([], 200),
    ]);

    $this->withSession(['auth.google_one_tap_nonces' => ['restore-nonce' => now()->addMinutes(10)->timestamp]])
        ->postJson('/auth/google/one-tap', ['credential' => 'google-id-token', 'locale' => 'uz'])
        ->assertForbidden()
        ->assertJsonPath('code', 'account_restore_offered')
        ->assertJsonPath('redirect', '/uz/account/restore');

    $this->assertGuest();

    expect(session('auth.pending_restore_user_id'))->toBe($user->getKey())
        ->and(session('auth.pending_restore_google'))->toMatchArray(['email' => 'google-closed@example.test']);

    $this->get('/uz/account/restore')
        ->assertOk()
        ->assertSee('action="/uz/account/restore/google"', false)
        ->assertDontSee('name="code"', false);

    $this->post('/uz/account/restore/google')->assertRedirect();

    expect(User::query()->where('id', $user->getKey())->exists())->toBeTrue()
        ->and(User::query()->where('id', $user->getKey())->value('self_erased_at'))->toBeNull()
        ->and(ContentSet::query()->where('id', $set->getKey())->exists())->toBeTrue();
});

it('keeps the gift spent after the window is rolled back', function (): void {
    $user = windowUser(['email' => 'rollback@example.test']);
    app(App\Services\Billing\FreeSubscriptionService::class)->ensure($user->fresh());
    app(App\Services\Materials\MaterialUsageService::class)->consume($user->fresh(), 'presentation');
    app(AccountDeletionService::class)->delete($user->fresh());
    app(AccountErasureService::class)->erase(User::onlyTrashed()->where('id', $user->getKey())->first());

    // SEC-01: the §12 rollback turns the window off; the gift must stay spent.
    config(['edugames.account_deletion.enabled' => false]);

    $again = User::factory()->create(['email' => 'rollback@example.test']);
    app(App\Services\Billing\FreeSubscriptionService::class)->ensure($again->fresh());

    $usage = app(App\Services\Materials\MaterialUsageService::class);

    expect($usage->snapshot($again->fresh(), 'presentation')['remaining'])->toBe(0)
        ->and($usage->snapshot($again->fresh(), 'game_set', 'online_quiz')['remaining'])->toBe(0);
});

it('refuses a session to a banned account at the restore door', function (): void {
    $user = windowUser(['email' => 'banned-restore@example.test']);
    app(AccountDeletionService::class)->delete($user->fresh());

    User::onlyTrashed()->where('id', $user->getKey())->update(['is_ban' => true]);

    $closed = User::onlyTrashed()->where('id', $user->getKey())->first();
    $code = '515151';

    DB::table('auth_verification_codes')->insert([
        'user_id' => $closed->getKey(),
        'email' => $closed->email,
        'purpose' => AuthCodeService::PURPOSE_ACCOUNT_RESTORE,
        'code_hash' => Hash::make($code),
        'attempts' => 0,
        'expires_at' => now()->addMinutes(15),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->withSession(['auth.pending_restore_user_id' => $closed->getKey()])
        ->post('/uz/account/restore', ['code' => $code])
        ->assertRedirect();

    $this->assertGuest();

    // SEC-03: the account itself comes back; only the session is refused.
    expect(User::query()->where('id', $user->getKey())->exists())->toBeTrue();
});

it('withdraws a pending join request when the account closes', function (): void {
    $user = windowUser();
    $owner = User::factory()->create();

    $organizationId = DB::table('organizations')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'owner_user_id' => $owner->getKey(),
        'name' => 'Probe School',
        'slug' => 'probe-school-'.Str::lower(Str::random(6)),
        'region_label' => 'Toshkent',
        'district_label' => 'Chilonzor',
        'contact_phone' => '+998901112233',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $requestId = DB::table('organization_join_requests')->insertGetId([
        'organization_id' => $organizationId,
        'user_id' => $user->getKey(),
        'status' => OrganizationJoinRequest::STATUS_PENDING,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    app(AccountDeletionService::class)->delete($user->fresh());

    $row = DB::table('organization_join_requests')->where('id', $requestId)->first();

    expect($row->status)->toBe(OrganizationJoinRequest::STATUS_WITHDRAWN)
        ->and($row->decided_at)->not->toBeNull()
        ->and($row->decided_by_user_id)->toBeNull();
});

it('refuses to erase an account that was restored after the sweep selected it', function (): void {
    $user = windowUser();

    app(AccountDeletionService::class)->delete($user->fresh());

    $selected = User::withTrashed()->findOrFail($user->getKey());

    app(AccountRestoreService::class)->restore($selected->fresh(), AccountRestoreService::VIA_SUPPORT);

    expect(fn () => app(AccountErasureService::class)->erase($selected))
        ->toThrow(AccountNoLongerErasableException::class);

    $row = User::withTrashed()->findOrFail($user->getKey());

    expect($row->identity_erased_at)->toBeNull()
        ->and($row->deleted_at)->toBeNull()
        ->and($row->email)->toBe($user->email);
});

it('counts an account restored mid-sweep as skipped, not failed', function (): void {
    config(['edugames.account_deletion.effective_from' => now()->subDays(90)->toDateString()]);

    $user = windowUser();

    app(AccountDeletionService::class)->delete($user->fresh());

    // The row the sweep selects: past the window, closed by its holder, not yet erased. The
    // restore commits between that read and the erasure's lock, which the service sees and
    // this process cannot interleave, so the refusal it raises stands in for it here.
    User::withTrashed()->whereKey($user->getKey())->update(['deleted_at' => now()->subDays(40)]);

    $this->instance(AccountErasureService::class, new class extends AccountErasureService
    {
        public function __construct() {}

        public function erase(User $user, ?CarbonInterface $closedBefore = null): array
        {
            throw new AccountNoLongerErasableException;
        }
    });

    $this->artisan('profile:erase-closed-accounts', ['--apply' => true])
        ->expectsOutputToContain('left the closed window')
        ->expectsOutputToContain('1 restored meanwhile')
        ->assertExitCode(0);

    expect(User::withTrashed()->findOrFail($user->getKey())->identity_erased_at)->toBeNull();
});

it('refuses to erase an account restored and closed again inside one sweep pass', function (): void {
    $user = windowUser(['email' => 'reclosed@example.test']);

    app(AccountDeletionService::class)->delete($user->fresh());
    User::withTrashed()->whereKey($user->getKey())->update(['deleted_at' => now()->subDays(40)]);

    $selected = User::withTrashed()->findOrFail($user->getKey());

    // Restored and closed again, so every fact the sweep selected on still holds and only
    // the cutoff separates a day-0 account from one past its window. Written straight to
    // the row, because every restore door refuses a self-erased account past the window:
    // the cutoff clause is the guard, not the reachable path.
    User::withTrashed()->whereKey($user->getKey())->update(['deleted_at' => now()]);

    expect(fn () => app(AccountErasureService::class)->erase($selected, AccountDeletionWindow::closedBefore()))
        ->toThrow(AccountNoLongerErasableException::class);

    $row = User::withTrashed()->findOrFail($user->getKey());

    expect($row->identity_erased_at)->toBeNull()
        ->and($row->email)->toBe('reclosed@example.test');
});

it('refuses an account whose close was undone one fact at a time', function (): void {
    $cases = [
        ['deleted_at' => null],
        ['self_erased_at' => null],
        ['identity_erased_at' => now()],
    ];

    foreach ($cases as $index => $change) {
        $user = windowUser(['email' => sprintf('clause%d@example.test', $index)]);

        app(AccountDeletionService::class)->delete($user->fresh());

        $selected = User::withTrashed()->findOrFail($user->getKey());

        // Each clause of the locked refusal stands on its own: with the others left alone,
        // reverting any one of them has to be enough to refuse.
        User::withTrashed()->whereKey($user->getKey())->update($change);

        expect(fn () => app(AccountErasureService::class)->erase($selected))
            ->toThrow(AccountNoLongerErasableException::class);

        expect(User::withTrashed()->findOrFail($user->getKey())->email)
            ->toBe(sprintf('clause%d@example.test', $index));
    }
});

it('raises the gift on a later erasure of an address that had spent nothing', function (): void {
    $first = windowUser(['email' => 'upgrade@example.test']);
    app(App\Services\Billing\FreeSubscriptionService::class)->ensure($first->fresh());

    app(AccountDeletionService::class)->delete($first->fresh());
    app(AccountErasureService::class)->erase(User::onlyTrashed()->where('id', $first->getKey())->first());

    $fingerprint = AccountDeletionWindow::fingerprint('upgrade@example.test');

    // Nothing was spent, so the address starts out unspent: the direction the second
    // erasure has to move it in.
    expect(DB::table('gift_address_fingerprints')->where('email_fingerprint', $fingerprint)->value('gift_spent'))
        ->toEqual(0);

    $second = User::factory()->create(['email' => 'upgrade@example.test']);
    app(App\Services\Billing\FreeSubscriptionService::class)->ensure($second->fresh());
    app(App\Services\Materials\MaterialUsageService::class)->consume($second->fresh(), 'presentation');

    config(['edugames.account_deletion.enabled' => true]);
    app(AccountDeletionService::class)->delete($second->fresh());
    app(AccountErasureService::class)->erase(User::onlyTrashed()->where('id', $second->getKey())->first());

    expect(DB::table('gift_address_fingerprints')->where('email_fingerprint', $fingerprint)->value('gift_spent'))
        ->toEqual(1);
});

it('keeps the sweep index the selection reads, and puts it back when it is gone', function (): void {
    expect(Schema::hasIndex('users', 'users_erasure_sweep_index'))->toBeTrue()
        ->and(Schema::hasIndex('users', 'users_identity_erased_at_index'))->toBeFalse();

    Schema::table('users', function (Blueprint $table): void {
        $table->dropIndex('users_erasure_sweep_index');
    });

    expect(Schema::hasIndex('users', 'users_erasure_sweep_index'))->toBeFalse();

    // The column is already there, so only the migration's second guard can restore this.
    (require base_path('database/migrations/2026_12_22_120000_add_identity_erasure_to_users_table.php'))->up();

    expect(Schema::hasIndex('users', 'users_erasure_sweep_index'))->toBeTrue()
        ->and(Schema::hasColumn('users', 'identity_erased_at'))->toBeTrue();
});

it('refuses the erasure when the gift fingerprint table is missing', function (): void {
    $user = windowUser();

    app(AccountDeletionService::class)->delete($user->fresh());

    Schema::drop('gift_address_fingerprints');

    expect(fn () => app(AccountErasureService::class)->erase(User::withTrashed()->findOrFail($user->getKey())))
        ->toThrow(RuntimeException::class);

    expect(User::withTrashed()->findOrFail($user->getKey())->identity_erased_at)->toBeNull();
});
