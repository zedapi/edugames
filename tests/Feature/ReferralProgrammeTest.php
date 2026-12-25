<?php

use App\Models\AppSetting;
use App\Models\FeatureCredit;
use App\Models\Plan;
use App\Models\Referral;
use App\Models\ReferralReward;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Admin\AdminSettingsService;
use App\Services\Materials\MaterialUsageService;
use App\Services\Referrals\ReferralService;
use Database\Seeders\PlansSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Billing\RowLockQueryLog;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    config()->set('edugames.referral.enabled', true);
    config()->set('edugames.referral.credits', [
        'worksheet' => 1,
        'math_crossword' => 1,
        'crossword' => 1,
        'topic' => 1,
    ]);
    config()->set('edugames.referral.plus_interval', 5);
    config()->set('edugames.referral.plus_days', 30);
    config()->set('edugames.referral.invitee_credits', 0);
    config()->set('edugames.referral.max_qualified_per_day', 10);
    config()->set('edugames.referral.max_qualified_total', 100);
});

function referrerWithCode(): User
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    app(ReferralService::class)->codeFor($user);

    return $user->fresh();
}

function invite(User $referrer, ?string $email = null, bool $verified = true): User
{
    $invitee = User::factory()->create([
        'email' => $email ?? fake()->unique()->safeEmail(),
        'email_verified_at' => null,
    ]);

    app(ReferralService::class)->record($referrer, $invitee, now());

    if ($verified) {
        $invitee->forceFill(['email_verified_at' => now()])->save();
    }

    return $invitee->fresh();
}

function freePlanFor(User $user): Subscription
{
    $plan = Plan::query()->where('code', 'free')->firstOrFail();
    $now = now();

    return Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'test',
        'starts_at' => $now,
        'ends_at' => $now->copy()->addMonth(),
        'current_period_starts_at' => $now,
        'current_period_ends_at' => $now->copy()->addMonth(),
    ]);
}

it('1: mints a well-formed code and keeps returning the same one', function (): void {
    $user = User::factory()->create();
    $service = app(ReferralService::class);

    $first = $service->codeFor($user);

    expect($first)->toMatch('/^[A-HJ-NP-Z2-9]{8}$/')
        ->and($service->codeFor($user->fresh()))->toBe($first);
});

it('2: resolves its own code, lower-cased or punctuated, and refuses a malformed one', function (): void {
    $referrer = referrerWithCode();
    $service = app(ReferralService::class);
    $code = (string) $referrer->referral_code;

    // A mail client that lower-cases the link still works: §5 normalises before validating.
    expect($service->resolve($code)?->getKey())->toBe($referrer->getKey())
        ->and($service->resolve(strtolower($code))?->getKey())->toBe($referrer->getKey())
        ->and($service->resolve(implode('-', str_split($code, 4)))?->getKey())->toBe($referrer->getKey())
        ->and($service->resolve('ABC'))->toBeNull()
        ->and($service->resolve('ZZZZZZZZ'))->toBeNull()
        // The ambiguous glyphs D-1 excludes are refused before any query, so a plain
        // [A-Z0-9]{8} would make this case unwritable.
        ->and($service->isWellFormed('ABCDEFIO'))->toBeFalse()
        ->and($service->isWellFormed('ABCDEF01'))->toBeFalse();
});

it('3: captures the touch and redirects to the localized register page, query intact', function (): void {
    $referrer = referrerWithCode();

    $response = $this->get('/r/'.$referrer->referral_code.'?utm_source=telegram');

    $response->assertRedirect('/en/register?utm_source=telegram')
        ->assertSessionHas('referral.touch.r', $referrer->getKey());

    expect(collect($response->headers->getCookies())->map(fn ($cookie) => $cookie->getName()))
        ->toContain(config('edugames.referral.cookie'));
});

it('3a: captures a ?ref= arrival even from a client isCountableSurface would exclude', function (): void {
    $referrer = referrerWithCode();

    // Gated on the referral flag alone: reusing the attribution middleware's surface test would
    // drop an invite followed from a client it reads as a bot. An empty user agent is the
    // cheapest such client - isBotAgent() returns true for it outright.
    $this->withServerVariables(['HTTP_USER_AGENT' => ''])
        ->get('/en?ref='.$referrer->referral_code)
        ->assertSessionHas('referral.touch.r', $referrer->getKey());
});

it('4: redirects rather than 404s on an unknown code, so codes cannot be probed', function (): void {
    $this->get('/r/ZZZZZZZZ')->assertRedirect('/en/register');
    $this->get('/r/'.str_repeat('A', 8))->assertRedirect('/en/register');
});

it('4a: the short link answers noindex, so a crawler cannot consume codes', function (): void {
    config()->set('edugames.seo.index', true);

    $this->get('/r/ZZZZZZZZ')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
});

it('5: records a pending referral and qualifies it when the address is verified', function (): void {
    $referrer = referrerWithCode();
    $invitee = invite($referrer);

    $referral = Referral::query()->where('invitee_user_id', $invitee->getKey())->firstOrFail();

    expect($referral->status)->toBe(Referral::STATUS_QUALIFIED)
        ->and($referral->qualified_at)->not->toBeNull()
        ->and($referral->credit_amounts)->toHaveKey('worksheet');
});

it('6: stays pending while the invitee is unverified', function (): void {
    $referrer = referrerWithCode();
    $invitee = invite($referrer, verified: false);

    $referral = Referral::query()->where('invitee_user_id', $invitee->getKey())->firstOrFail();

    expect($referral->status)->toBe(Referral::STATUS_PENDING)
        ->and(ReferralReward::query()->where('user_id', $referrer->getKey())->count())->toBe(0);
});

it('7: grants one credit of each feature per qualified invite', function (): void {
    $referrer = referrerWithCode();
    invite($referrer);

    $credits = FeatureCredit::query()->where('user_id', $referrer->getKey())->pluck('credits', 'feature_key');

    expect($credits->all())->toEqualCanonicalizing([
        'worksheet' => 1,
        'math_crossword' => 1,
        'crossword' => 1,
        'topic' => 1,
    ]);
});

it('8: never grants the same referral twice, however often settle runs', function (): void {
    $referrer = referrerWithCode();
    $invitee = invite($referrer);

    app(App\Services\Referrals\ReferralRewardService::class)->settle($referrer->fresh());
    app(App\Services\Referrals\ReferralRewardService::class)->settle($referrer->fresh());
    app(ReferralService::class)->qualify($invitee->fresh());

    expect(FeatureCredit::query()->where('user_id', $referrer->getKey())->where('feature_key', 'worksheet')->value('credits'))
        ->toBe(1)
        ->and(ReferralReward::query()->where('user_id', $referrer->getKey())->where('reason', ReferralReward::REASON_CREDITS)->count())
        ->toBe(1);
});

it('9: raises the metered ceiling by the credits held', function (): void {
    $referrer = referrerWithCode();
    freePlanFor($referrer);
    $usage = app(MaterialUsageService::class);

    $before = $usage->snapshot($referrer->fresh(), 'crossword');
    invite($referrer);
    $after = $usage->snapshot($referrer->fresh(), 'crossword');

    expect($after['remaining'])->toBe($before['remaining'] + 1)
        ->and($after['credits'])->toBe(1)
        ->and($after['limit'])->toBe($before['limit']);
});

it('9a: a credit does not open a feature the plan does not carry', function (): void {
    $user = User::factory()->create();
    freePlanFor($user);
    FeatureCredit::query()->create(['user_id' => $user->getKey(), 'feature_key' => 'presentation_pro', 'credits' => 50, 'consumed' => 0]);

    $snapshot = app(MaterialUsageService::class)->snapshot($user->fresh(), 'presentation_pro');

    expect($snapshot['allowed'])->toBeFalse()
        ->and($snapshot['remaining'])->toBe(0)
        ->and($snapshot['credits'])->toBe(0)
        ->and(fn () => app(MaterialUsageService::class)->consume($user->fresh(), 'presentation_pro'))
        ->toThrow(App\Exceptions\MaterialLimitException::class);
});

it('9b: spends the plan allowance before a credit', function (): void {
    $referrer = referrerWithCode();
    freePlanFor($referrer);
    invite($referrer);

    $usage = app(MaterialUsageService::class);
    $limit = (int) $usage->snapshot($referrer->fresh(), 'crossword')['limit'];

    $usage->consume($referrer->fresh(), 'crossword');

    expect($usage->creditsRemaining($referrer->fresh(), 'crossword'))->toBe(1);

    for ($i = 1; $i < $limit; $i++) {
        $usage->consume($referrer->fresh(), 'crossword');
    }

    expect($usage->creditsRemaining($referrer->fresh(), 'crossword'))->toBe(1);

    $usage->consume($referrer->fresh(), 'crossword');

    expect($usage->creditsRemaining($referrer->fresh(), 'crossword'))->toBe(0);
});

it('9c: refuses once both the plan allowance and the credits are gone', function (): void {
    $referrer = referrerWithCode();
    freePlanFor($referrer);
    invite($referrer);

    $usage = app(MaterialUsageService::class);
    $limit = (int) $usage->snapshot($referrer->fresh(), 'crossword')['limit'];

    for ($i = 0; $i <= $limit; $i++) {
        $usage->consume($referrer->fresh(), 'crossword');
    }

    expect(fn () => $usage->consume($referrer->fresh(), 'crossword'))
        ->toThrow(App\Exceptions\MaterialLimitException::class);
});

it('9d: a credit survives a billing-period reset', function (): void {
    $referrer = referrerWithCode();
    $subscription = freePlanFor($referrer);
    invite($referrer);

    $usage = app(MaterialUsageService::class);
    $limit = (int) $usage->snapshot($referrer->fresh(), 'crossword')['limit'];

    for ($i = 0; $i < $limit; $i++) {
        $usage->consume($referrer->fresh(), 'crossword');
    }

    $subscription->forceFill([
        'current_period_starts_at' => now()->addMonth(),
        'current_period_ends_at' => now()->addMonths(2),
        'ends_at' => now()->addMonths(2),
    ])->save();

    expect($usage->creditsRemaining($referrer->fresh(), 'crossword'))->toBe(1)
        ->and($usage->snapshot($referrer->fresh(), 'crossword')['credits'])->toBe(1);
});

it('10: refuses a self-referral by the same mailbox alias', function (): void {
    $referrer = User::factory()->create(['email' => 'teacher@gmail.com', 'email_verified_at' => now()]);
    app(ReferralService::class)->codeFor($referrer);

    $invitee = invite($referrer->fresh(), 'teach.er+1@gmail.com');
    $referral = Referral::query()->where('invitee_user_id', $invitee->getKey())->firstOrFail();

    expect($referral->status)->toBe(Referral::STATUS_REJECTED)
        ->and($referral->rejected_reason)->toBe(Referral::REASON_SELF)
        ->and(FeatureCredit::query()->where('user_id', $referrer->getKey())->count())->toBe(0);
});

it('11: refuses a second invite from the same mailbox alias', function (): void {
    $referrer = referrerWithCode();
    invite($referrer, 'colleague@gmail.com');
    $second = invite($referrer, 'colle.ague+2@gmail.com');

    $referral = Referral::query()->where('invitee_user_id', $second->getKey())->firstOrFail();

    expect($referral->status)->toBe(Referral::STATUS_REJECTED)
        ->and($referral->rejected_reason)->toBe(Referral::REASON_SELF);
});

it('11a: reads both Gmail domains as one mailbox', function (): void {
    $service = app(ReferralService::class);
    $referrer = referrerWithCode();
    invite($referrer, 'colleague@gmail.com');
    $second = invite($referrer, 'colle.ague@googlemail.com');

    expect(Referral::query()->where('invitee_user_id', $second->getKey())->value('rejected_reason'))
        ->toBe(Referral::REASON_SELF)
        ->and($service->sameMailbox('teacher@googlemail.com', 'teacher@gmail.com'))->toBeTrue()
        ->and($service->sameMailbox('teacher@example.com', 'teacher@gmail.com'))->toBeFalse();
});

it('12: an account can be referred only once, by one person', function (): void {
    $first = referrerWithCode();
    $second = referrerWithCode();
    $invitee = invite($first);

    $again = app(ReferralService::class)->record($second, $invitee->fresh(), now());

    expect($again)->toBeNull()
        ->and(Referral::query()->where('invitee_user_id', $invitee->getKey())->count())->toBe(1);
});

it('13: refuses a registration that arrives after the window closes', function (): void {
    $referrer = referrerWithCode();
    config()->set('edugames.referral.window_days', 30);

    $invitee = User::factory()->create(['email_verified_at' => null]);
    $referral = app(ReferralService::class)->record($referrer, $invitee, now());
    $referral->forceFill(['created_at' => now()->subDays(45)])->save();
    $invitee->forceFill(['email_verified_at' => now()])->save();

    expect($referral->fresh()->status)->toBe(Referral::STATUS_REJECTED)
        ->and($referral->fresh()->rejected_reason)->toBe(Referral::REASON_EXPIRED);
});

it('14: grants 30 days of PLUS on the fifth invite and not before', function (): void {
    $referrer = referrerWithCode();

    for ($i = 0; $i < 4; $i++) {
        invite($referrer);
    }

    expect(ReferralReward::query()->where('user_id', $referrer->getKey())
        ->where('reason', ReferralReward::REASON_PLUS_MILESTONE)->count())->toBe(0);

    invite($referrer);

    $milestones = ReferralReward::query()->where('user_id', $referrer->getKey())
        ->where('reason', ReferralReward::REASON_PLUS_MILESTONE)->get();

    expect($milestones)->toHaveCount(1)
        ->and((int) $milestones->first()->days)->toBe(30);
});

it('15: repeats the milestone at every interval, extending one subscription', function (): void {
    $referrer = referrerWithCode();

    for ($i = 0; $i < 10; $i++) {
        invite($referrer);
    }

    $rows = Subscription::query()
        ->where('user_id', $referrer->getKey())
        ->where('source', 'referral')
        ->get();

    expect(ReferralReward::query()->where('user_id', $referrer->getKey())
        ->where('reason', ReferralReward::REASON_PLUS_MILESTONE)->count())->toBe(2)
        ->and($rows)->toHaveCount(1);

    $row = $rows->first();
    $span = (int) round($row->current_period_starts_at->diffInDays($row->current_period_ends_at));

    expect($span)->toBe(60);
});

it('16: a settings change never re-prices a credit already granted', function (): void {
    $referrer = referrerWithCode();
    invite($referrer);

    config()->set('edugames.referral.credits.worksheet', 9);
    app(App\Services\Referrals\ReferralRewardService::class)->settle($referrer->fresh());

    expect(FeatureCredit::query()->where('user_id', $referrer->getKey())
        ->where('feature_key', 'worksheet')->value('credits'))->toBe(1);
});

it('16a: settle pays the rate stored at qualification, not the rate live when it runs', function (): void {
    $referrer = referrerWithCode();
    $invitee = User::factory()->create(['email_verified_at' => null]);
    $referral = app(ReferralService::class)->record($referrer, $invitee, now());

    // Qualified at rate 1, but never settled: the grant is still owed.
    $referral->forceFill([
        'status' => Referral::STATUS_QUALIFIED,
        'credit_amounts' => ['worksheet' => 1],
        'qualified_at' => now(),
    ])->save();

    config()->set('edugames.referral.credits.worksheet', 9);
    app(App\Services\Referrals\ReferralRewardService::class)->settle($referrer->fresh());

    expect(FeatureCredit::query()->where('user_id', $referrer->getKey())
        ->where('feature_key', 'worksheet')->value('credits'))->toBe(1);
});

it('17: a new rate applies only to invites qualified after it', function (): void {
    $referrer = referrerWithCode();
    invite($referrer);

    config()->set('edugames.referral.credits.worksheet', 3);
    invite($referrer);

    expect(FeatureCredit::query()->where('user_id', $referrer->getKey())
        ->where('feature_key', 'worksheet')->value('credits'))->toBe(4);
});

it('18: stops granting at the lifetime cap', function (): void {
    $referrer = referrerWithCode();
    config()->set('edugames.referral.max_qualified_total', 2);

    invite($referrer);
    invite($referrer);
    $third = invite($referrer);

    $referral = Referral::query()->where('invitee_user_id', $third->getKey())->firstOrFail();

    expect($referral->status)->toBe(Referral::STATUS_REJECTED)
        ->and($referral->rejected_reason)->toBe(Referral::REASON_CAPPED);
});

it('19: stops granting at the daily cap', function (): void {
    $referrer = referrerWithCode();
    config()->set('edugames.referral.max_qualified_per_day', 1);

    invite($referrer);
    $second = invite($referrer);

    expect(Referral::query()->where('invitee_user_id', $second->getKey())->value('rejected_reason'))
        ->toBe(Referral::REASON_CAPPED);
});

it('19a: counts the caps and stores the outcome under the referrer lock, then settles', function (): void {
    $referrer = referrerWithCode();
    $invitee = invite($referrer, verified: false);
    $outside = DB::transactionLevel();
    $levels = [];
    DB::listen(function (QueryExecuted $query) use (&$levels): void {
        $levels[] = [$query->sql, DB::transactionLevel()];
    });

    $statements = RowLockQueryLog::capture(
        fn () => $invitee->forceFill(['email_verified_at' => now()])->save(),
    );

    $position = function (string $pattern) use ($statements): int {
        $found = array_keys(array_filter($statements, fn (string $sql): bool => preg_match($pattern, $sql) === 1));
        expect($found)->not->toBeEmpty($pattern);

        return $found[0];
    };

    $lock = $position('#^select \* from "users".*/\* for update \*/$#');
    $count = $position('#^select count\(\*\) as aggregate from "referrals"#');
    $save = $position('#^update "referrals" set "status"#');
    $reward = $position('#^insert into "referral_rewards"#');
    $level = fn (int $at): int => $levels[$at][1];

    expect($lock)->toBeLessThan($count)
        ->and($count)->toBeLessThan($save)
        ->and($save)->toBeLessThan($reward)
        ->and($level($lock))->toBe($outside + 1)
        ->and($level($count))->toBe($outside + 1)
        ->and($level($save))->toBe($outside + 1)
        ->and(collect(array_slice($levels, $save + 1, $reward - $save - 1))
            ->contains(fn (array $entry): bool => str_ends_with($entry[0], RowLockQueryLog::MARKER)
                && str_starts_with($entry[0], 'select * from "users"')))->toBeTrue();
});

it('19b: leaves a referral another request has already decided', function (): void {
    $referrer = referrerWithCode();
    $invitee = invite($referrer, verified: false);
    $decided = false;
    DB::listen(function (QueryExecuted $query) use (&$decided, $invitee): void {
        if (! $decided && preg_match('#^select \* from "referrals" where "invitee_user_id"#', $query->sql) === 1) {
            $decided = true;
            DB::table('referrals')->where('invitee_user_id', $invitee->getKey())
                ->update(['status' => 'rejected', 'rejected_reason' => 'capped']);
        }
    });

    $invitee->forceFill(['email_verified_at' => now()])->save();

    $referral = Referral::query()->where('invitee_user_id', $invitee->getKey())->sole();

    expect($decided)->toBeTrue()
        ->and($referral->status)->toBe('rejected')
        ->and($referral->rejected_reason)->toBe('capped')
        ->and(ReferralReward::query()->count())->toBe(0);
});

it('20: a ban voids a qualified referral without clawing back what was granted', function (): void {
    $referrer = referrerWithCode();
    $invitee = invite($referrer);

    $invitee->forceFill(['is_ban' => true])->save();

    expect(Referral::query()->where('invitee_user_id', $invitee->getKey())->value('status'))
        ->toBe(Referral::STATUS_VOIDED)
        ->and(FeatureCredit::query()->where('user_id', $referrer->getKey())
            ->where('feature_key', 'worksheet')->value('credits'))->toBe(1);
});

it('21: the whole programme is inert while the flag is off', function (): void {
    config()->set('edugames.referral.enabled', false);
    $referrer = referrerWithCode();

    $invitee = User::factory()->create(['email_verified_at' => null]);
    app(ReferralService::class)->recordFromRequest(request(), $invitee);
    $invitee->forceFill(['email_verified_at' => now()])->save();

    expect(Referral::query()->count())->toBe(0)
        ->and(ReferralReward::query()->count())->toBe(0)
        ->and(FeatureCredit::query()->count())->toBe(0);
});

it('22: the invite page is 404 while the flag is off and renders when on', function (): void {
    $referrer = referrerWithCode();

    config()->set('edugames.referral.enabled', false);
    $this->actingAs($referrer)->get('/uz/dashboard/invite')->assertNotFound();

    config()->set('edugames.referral.enabled', true);
    $this->actingAs($referrer)->get('/uz/dashboard/invite')
        ->assertOk()
        ->assertSee($referrer->referral_code);
});

it('23: the invite page requires a session', function (): void {
    $this->get('/uz/dashboard/invite')->assertRedirect();
});

it('24: deleting an invitee keeps the referral and clears only their own credits', function (): void {
    $referrer = referrerWithCode();
    $invitee = invite($referrer);
    FeatureCredit::query()->create(['user_id' => $invitee->getKey(), 'feature_key' => 'worksheet', 'credits' => 4, 'consumed' => 0]);

    app(App\Services\Profile\AccountDeletionService::class)->delete($invitee->fresh());

    expect(Referral::query()->where('invitee_user_id', $invitee->getKey())->count())->toBe(1)
        ->and(FeatureCredit::query()->where('user_id', $invitee->getKey())->count())->toBe(0)
        ->and(FeatureCredit::query()->where('user_id', $referrer->getKey())->count())->toBe(4);
});

it('25: an admin edit preserves the referral source on a granted subscription', function (): void {
    $referrer = referrerWithCode();

    for ($i = 0; $i < 5; $i++) {
        invite($referrer);
    }

    $granted = Subscription::query()->where('user_id', $referrer->getKey())->where('source', 'referral')->firstOrFail();

    expect($granted->source)->toBe('referral');

    $method = new ReflectionMethod(App\Services\Billing\AdminSubscriptionManagementService::class, 'normalizeSource');

    expect($method->invoke(app(App\Services\Billing\AdminSubscriptionManagementService::class), 'referral'))
        ->toBe('referral');
});

it('25a: the admin resource is closed to an actor without referrals.manage', function (): void {
    $without = User::factory()->create();
    $without->syncRoles([]);
    $without->syncPermissions([
        (string) config('admin.permissions.admin_access'),
        (string) config('admin.permissions.users_view'),
    ]);

    $this->actingAs($without->fresh());

    expect(App\Filament\Resources\Referrals\ReferralResource::canViewAny())->toBeFalse();

    $with = User::factory()->create();
    $with->syncRoles([]);
    $with->syncPermissions([
        (string) config('admin.permissions.admin_access'),
        (string) config('admin.permissions.referrals_manage'),
    ]);

    $this->actingAs($with->fresh());

    expect(App\Filament\Resources\Referrals\ReferralResource::canViewAny())->toBeTrue()
        ->and(App\Filament\Resources\Referrals\ReferralResource::canCreate())->toBeFalse()
        ->and(App\Filament\Resources\Referrals\ReferralResource::canDeleteAny())->toBeFalse();
});

it('25b: the nav entry appears only while the flag is on, and only in the account group', function (): void {
    $user = referrerWithCode();
    $this->actingAs($user);

    $invite = static fn (array $items): ?array => collect($items)
        ->first(fn (array $item): bool => str_contains((string) $item['path'], '/dashboard/invite'));

    config()->set('edugames.referral.enabled', false);
    expect($invite(App\Helpers\MenuHelper::getAccountItems()))->toBeNull();

    config()->set('edugames.referral.enabled', true);
    $entry = $invite(App\Helpers\MenuHelper::getAccountItems());

    // The owner moved it out of the daily-work group on 2026-12-20; it belongs with the
    // account's own settings, and `users` is already the organization console's glyph there.
    expect($invite(App\Helpers\MenuHelper::getMainNavItems()))->toBeNull()
        ->and($entry)->not->toBeNull()
        ->and($entry['icon'])->toBe('gift')
        ->and($entry['name'])->not->toBe('navigation.invite');
});

it('25d: the sidebar label is short enough not to clip in any locale', function (): void {
    // The first shipped label was `Hamkasblarni taklif qilish`, which the rail cut mid-word.
    foreach (['en', 'uz', 'ru', 'de', 'es'] as $locale) {
        app()->setLocale($locale);
        $label = __('navigation.invite');

        expect($label)->not->toBe('navigation.invite')
            ->and(mb_strlen($label))->toBeLessThanOrEqual(14);
    }
});

it('25e: the share controls render with palette classes the build actually emits', function (): void {
    // The first shipped copy button carried `bg-primary-600`; this project's palette is
    // `brand-*`, so Tailwind emitted no rule and the button was white on white - present in
    // the DOM, invisible on screen, and reported by the owner as a missing feature.
    $page = resource_path('views/pages/referrals/invite.blade.php');
    $markup = (string) file_get_contents($page);

    expect($markup)->not->toContain('primary-');

    $css = collect(glob(public_path('build/assets/*.css')))
        ->map(fn (string $file): string => (string) file_get_contents($file))
        ->implode('');

    if ($css === '') {
        $this->markTestSkipped('no built CSS in this checkout');
    }

    foreach (['bg-brand-500', 'bg-brand-600'] as $class) {
        expect($css)->toContain('.'.$class);
    }
});

it('25f: the page offers the copy, Telegram and QR controls the owner asked for', function (): void {
    $user = referrerWithCode();

    $this->actingAs($user)
        ->get('/uz/dashboard/invite')
        ->assertOk()
        ->assertSee(__('referral.copy'))
        ->assertSee('t.me/share/url', false)
        ->assertSee('referral-qr', false)
        ->assertSee(__('referral.qr_show'));
});

it('25g: the invites list prints a real date, localized', function (): void {
    // `translatedFormat('d MMMM yyyy')` fed ICU tokens to a date() formatter and
    // rendered `20 DecemberDecemberDecember 26262626` on every row. 8267 green tests
    // never saw it, because none asserted the rendered date text.
    $referrer = referrerWithCode();
    $invitee = invite($referrer);

    Referral::query()->where('invitee_user_id', $invitee->getKey())
        ->update(['created_at' => '2026-12-20 09:00:00']);

    $this->actingAs($referrer)
        ->get('/en/dashboard/invite')
        ->assertOk()
        ->assertSee('20 December 2026')
        ->assertDontSee('DecemberDecember');

    // uz must resolve through DateLocale to uz_Latn; plain `uz` gives Cyrillic.
    $this->actingAs($referrer)
        ->get('/uz/dashboard/invite')
        ->assertOk()
        ->assertSee('20 Dekabr 2026')
        ->assertDontSee('\u0434\u0435\u043a\u0430\u0431\u0440', false);
});

it('25h: the page states the caps it enforces, from config', function (): void {
    config()->set('edugames.referral.max_qualified_per_day', 7);
    config()->set('edugames.referral.max_qualified_total', 55);

    $this->actingAs(referrerWithCode())
        ->get('/en/dashboard/invite')
        ->assertOk()
        ->assertSee('Up to 7 invites count each day, and 55 in total.');
});

it('25i: the confirmed count is the whole set, not the 50 rows on screen', function (): void {
    $referrer = referrerWithCode();

    $rows = User::factory()->count(54)->create()->map(fn (User $u): array => [
        'referrer_user_id' => $referrer->getKey(),
        'invitee_user_id' => $u->getKey(),
        'code' => $referrer->referral_code,
        'status' => Referral::STATUS_QUALIFIED,
        'qualified_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ])->all();

    Referral::query()->insert($rows);

    $response = $this->actingAs($referrer)->get('/en/dashboard/invite')->assertOk();

    expect($response->viewData('qualifiedCount'))->toBe(54)
        ->and($response->viewData('referrals')->count())->toBe(50);
});

it('26: every locale carries the invite copy with no missing key', function (): void {
    foreach (['en', 'uz', 'ru', 'de', 'es'] as $locale) {
        app()->setLocale($locale);

        foreach (['title', 'subtitle', 'your_link', 'how_1', 'how_4', 'window_note', 'credits_title'] as $key) {
            expect(__('referral.'.$key))->not->toBe('referral.'.$key);
        }

        expect(__('referral.how_4', ['interval' => 5, 'days' => 30]))->toContain('5')
            ->and(__('referral.window_note', ['days' => 30]))->toContain('30');
    }
});

it('27: a voided qualified invite does not fund a second PLUS block', function (): void {
    $referrer = referrerWithCode();

    for ($i = 0; $i < 5; $i++) {
        invite($referrer);
    }

    $voided = Referral::query()->where('referrer_user_id', $referrer->getKey())
        ->where('status', Referral::STATUS_QUALIFIED)->orderBy('id')->firstOrFail();

    // Written exactly as the Filament void action writes it.
    $voided->forceFill([
        'status' => Referral::STATUS_VOIDED,
        'rejected_reason' => Referral::REASON_CAPPED,
        'voided_at' => now(),
    ])->save();

    invite($referrer);

    expect(ReferralReward::query()->where('user_id', $referrer->getKey())
        ->where('reason', ReferralReward::REASON_PLUS_MILESTONE)->count())->toBe(1);
});

it('27a: a ban and un-ban cycle does not fund a second PLUS block', function (): void {
    $referrer = referrerWithCode();
    $invitees = [];

    for ($i = 0; $i < 5; $i++) {
        $invitees[] = invite($referrer);
    }

    $invitees[0]->forceFill(['is_ban' => true])->save();

    // The un-ban re-qualifies, and `qualified_at` is written then: the row the referrer earned
    // the block on moves to the end of the order a minute later.
    $this->travel(1)->minutes();

    $invitees[0]->fresh()->forceFill(['is_ban' => false])->save();

    expect(Referral::query()->where('invitee_user_id', $invitees[0]->getKey())->value('status'))
        ->toBe(Referral::STATUS_QUALIFIED)
        ->and(ReferralReward::query()->where('user_id', $referrer->getKey())
            ->where('reason', ReferralReward::REASON_PLUS_MILESTONE)->count())->toBe(1);
});

it('27b: a void still leaves the next five confirmed invites earning their block', function (): void {
    $referrer = referrerWithCode();

    for ($i = 0; $i < 5; $i++) {
        invite($referrer);
    }

    Referral::query()->where('referrer_user_id', $referrer->getKey())
        ->where('status', Referral::STATUS_QUALIFIED)->orderBy('id')->firstOrFail()
        ->forceFill([
            'status' => Referral::STATUS_VOIDED,
            'rejected_reason' => Referral::REASON_CAPPED,
            'voided_at' => now(),
        ])->save();

    for ($i = 0; $i < 6; $i++) {
        invite($referrer);
    }

    expect(ReferralReward::query()->where('user_id', $referrer->getKey())
        ->where('reason', ReferralReward::REASON_PLUS_MILESTONE)->count())->toBe(2);
});

it('28: a rollback in a later period gives back the plan unit, not a credit', function (): void {
    $referrer = referrerWithCode();
    $subscription = freePlanFor($referrer);
    invite($referrer);

    $usage = app(MaterialUsageService::class);
    $limit = (int) $usage->snapshot($referrer->fresh(), 'crossword')['limit'];

    for ($i = 0; $i <= $limit; $i++) {
        $usage->consume($referrer->fresh(), 'crossword');
    }

    expect($usage->creditsRemaining($referrer->fresh(), 'crossword'))->toBe(0);

    // The next period, as a renewal writes it: the allowance resets, the credit does not.
    $this->travel(32)->days();

    $subscription->forceFill([
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->copy()->addMonth(),
        'ends_at' => now()->copy()->addMonth(),
    ])->save();

    for ($i = 0; $i < $limit; $i++) {
        $usage->consume($referrer->fresh(), 'crossword');
    }

    expect((int) $usage->snapshot($referrer->fresh(), 'crossword')['used'])->toBe($limit);

    $usage->rollback($referrer->fresh(), 'crossword');

    // The credit was spent in the previous period, so `consumed` stays raised for ever; the unit
    // this period's rollback reverses is a plan unit.
    expect((int) $usage->snapshot($referrer->fresh(), 'crossword')['used'])->toBe($limit - 1)
        ->and($usage->creditsRemaining($referrer->fresh(), 'crossword'))->toBe(0);
});

it('28a: a rollback of a credit consume gives the credit back, not a plan unit', function (): void {
    $referrer = referrerWithCode();
    freePlanFor($referrer);
    invite($referrer);

    $usage = app(MaterialUsageService::class);
    $limit = (int) $usage->snapshot($referrer->fresh(), 'crossword')['limit'];

    for ($i = 0; $i <= $limit; $i++) {
        $usage->consume($referrer->fresh(), 'crossword');
    }

    $usage->rollback($referrer->fresh(), 'crossword');

    expect($usage->creditsRemaining($referrer->fresh(), 'crossword'))->toBe(1)
        ->and((int) $usage->snapshot($referrer->fresh(), 'crossword')['used'])->toBe($limit);
});

it('29: game sets earn no credit, so no credit-funded set can freeze an older one', function (): void {
    $shipped = require base_path('config/edugames.php');

    expect($shipped['referral']['credits'])->not->toHaveKey('game_set');

    config()->set('edugames.referral.credits', $shipped['referral']['credits']);

    $referrer = referrerWithCode();
    freePlanFor($referrer);

    $usage = app(MaterialUsageService::class);
    $before = $usage->snapshot($referrer->fresh(), 'game_set');

    invite($referrer);

    $after = $usage->snapshot($referrer->fresh(), 'game_set');

    expect((int) $after['credits'])->toBe(0)
        ->and($after['remaining'])->toBe($before['remaining'])
        ->and($usage->creditsRemaining($referrer->fresh(), 'worksheet'))->toBe(1);
});

it('29a: step three of the invite page names the surfaces a credit actually reaches', function (): void {
    $shipped = require base_path('config/edugames.php');
    config()->set('edugames.referral.credits', $shipped['referral']['credits']);

    $referrer = referrerWithCode();

    $this->actingAs($referrer)->get('/en/dashboard/invite')
        ->assertOk()
        ->assertSee('Worksheets, Mathematical crosswords, Crosswords, Topics')
        ->assertDontSee('Game sets');
});

it('30: with the flag off nothing new is granted and what was granted keeps working', function (): void {
    $referrer = referrerWithCode();
    freePlanFor($referrer);
    $invitee = invite($referrer);

    $usage = app(MaterialUsageService::class);
    $before = $usage->snapshot($referrer->fresh(), 'crossword');

    config()->set('edugames.referral.enabled', false);

    $after = $usage->snapshot($referrer->fresh(), 'crossword');

    // Owner decision O-484: off stops new grants; it does not take back a granted credit.
    expect((int) $after['credits'])->toBe(1)
        ->and($after['remaining'])->toBe($before['remaining']);

    $second = User::factory()->create(['email_verified_at' => null]);
    app(ReferralService::class)->recordFromRequest(request(), $second);
    $second->forceFill(['email_verified_at' => now()])->save();

    // And no write path runs while it is off, the ban sync included.
    $invitee->forceFill(['is_ban' => true])->save();

    expect(Referral::query()->count())->toBe(1)
        ->and(Referral::query()->where('invitee_user_id', $invitee->getKey())->value('status'))
        ->toBe(Referral::STATUS_QUALIFIED)
        ->and(FeatureCredit::query()->where('user_id', $referrer->getKey())
            ->where('feature_key', 'crossword')->value('credits'))->toBe(1);
});

it('31: no settings row can put game_set back on the credit list', function (): void {
    $shipped = require base_path('config/edugames.php');
    config()->set('edugames.referral.credits', $shipped['referral']['credits']);

    AppSetting::query()->create([
        'group' => 'referral',
        'key' => 'credits_game_set',
        'type' => 'int',
        'value' => 3,
    ]);

    Cache::forget('admin.settings.runtime_overrides.v4');
    app(AdminSettingsService::class)->applyRuntimeOverrides();

    expect(config('edugames.referral.credits'))->not->toHaveKey('game_set');

    $referrer = referrerWithCode();
    freePlanFor($referrer);

    $usage = app(MaterialUsageService::class);
    $before = $usage->snapshot($referrer->fresh(), 'game_set');

    invite($referrer);

    $after = $usage->snapshot($referrer->fresh(), 'game_set');

    expect((int) $after['credits'])->toBe(0)
        ->and($after['remaining'])->toBe($before['remaining'])
        ->and($usage->creditsRemaining($referrer->fresh(), 'worksheet'))->toBe(1);
});

it('32: un-banning an invitee that never verified qualifies nothing', function (): void {
    $referrer = referrerWithCode();
    freePlanFor($referrer);
    $invitee = invite($referrer, verified: false);

    expect(Referral::query()->where('invitee_user_id', $invitee->getKey())->value('status'))
        ->toBe(Referral::STATUS_PENDING);

    $service = app(ReferralService::class);

    $service->syncBanState($invitee->fresh(), true);

    expect(Referral::query()->where('invitee_user_id', $invitee->getKey())->value('status'))
        ->toBe(Referral::STATUS_VOIDED);

    $service->syncBanState($invitee->fresh(), false);

    expect(Referral::query()->where('invitee_user_id', $invitee->getKey())->value('status'))
        ->toBe(Referral::STATUS_PENDING)
        ->and(Referral::query()->where('invitee_user_id', $invitee->getKey())->value('qualified_at'))
        ->toBeNull()
        ->and(FeatureCredit::query()->where('user_id', $referrer->getKey())->count())->toBe(0)
        ->and(ReferralReward::query()->where('referrer_user_id', $referrer->getKey())->count())->toBe(0);

    $invitee->forceFill(['email_verified_at' => now()])->save();
    $service->qualify($invitee->fresh());

    expect(Referral::query()->where('invitee_user_id', $invitee->getKey())->value('status'))
        ->toBe(Referral::STATUS_QUALIFIED)
        ->and(app(MaterialUsageService::class)->creditsRemaining($referrer->fresh(), 'worksheet'))->toBe(1);
});
