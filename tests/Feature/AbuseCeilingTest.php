<?php

use App\Listeners\EnsureFreeSubscription;
use App\Models\EducationTopic;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\PaymentMethod;
use App\Models\Subscription;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Games\GamePlayStatsService;
use App\Services\Materials\EducationCatalogService;
use App\Services\Notifications\BrowserPushDeliveryService;
use App\Services\Notifications\EmailNotificationDeliveryService;
use App\Services\Notifications\NotificationService;
use App\Services\Referrals\ReferralRewardService;
use App\Services\Support\SupportTicketService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/Chess/Support.php';

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    config()->set('broadcasting.default', 'null');
});

function ceilingCardSetUp(object $test, int $cardLimit, int $addressLimit): void
{
    publishLegalArchive();
    $test->seed(PlansSeeder::class);
    Queue::fake();
    config([
        'edugames.payments.click.recurring_enabled' => true,
        'edugames.payments.click.service_id' => '12345',
        'edugames.payments.click.merchant_id' => 'm-1',
        'edugames.payments.click.merchant_user_id' => 'muid',
        'edugames.payments.click.secret_key' => 'secret-key',
        'edugames.payments.click.card_api_url' => 'https://api.click.uz/v2/merchant/',
        'edugames.payments.click.recurring_card_daily_limit' => $cardLimit,
        'edugames.payments.click.recurring_address_daily_limit' => $addressLimit,
    ]);
    Http::fake(['*card_token/request' => Http::response(['card_token' => 'TOK-1', 'phone_number' => '+9989******12', 'error_code' => 0])]);
}

function ceilingCardRequest(object $test, User $user, string $number, string $address = '198.51.100.7')
{
    return $test->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => $address])
        ->postJson(route('checkout.card.request', ['locale' => 'uz']), ['card_number' => $number, 'expire_date' => '12/29']);
}

it('holds the daily card ceiling across accounts and keeps the masked phone', function (): void {
    ceilingCardSetUp($this, 1, 50);

    ceilingCardRequest($this, User::factory()->create(), '8600 1234 1234 1234')
        ->assertOk()
        ->assertJsonPath('phone_masked', '+9989******12');

    ceilingCardRequest($this, User::factory()->create(), '8600 1234 1234 1234', '198.51.100.8')
        ->assertStatus(422)
        ->assertJsonPath('errors.card_number.0.message', __('billing.errors.card_request_limit_reached'));

    Http::assertSentCount(1);

    expect(serialize(cache()->store()->getStore()))
        ->not->toContain('8600123412341234')
        ->not->toContain(sha1('8600123412341234'))
        ->not->toContain(hash('sha256', '8600123412341234'));
});

it('holds the daily address ceiling across accounts and cards', function (): void {
    ceilingCardSetUp($this, 50, 2);

    ceilingCardRequest($this, User::factory()->create(), '8600 1234 1234 0001')->assertOk();
    ceilingCardRequest($this, User::factory()->create(), '8600 1234 1234 0002')->assertOk();
    ceilingCardRequest($this, User::factory()->create(), '8600 1234 1234 0003')->assertStatus(422);
    ceilingCardRequest($this, User::factory()->create(), '8600 1234 1234 0004', '198.51.100.9')->assertOk();

    Http::assertSentCount(3);
});

const CEILING_MARKUP = '<a href="https://elsewhere.example/x">open</a>';

function ceilingSignIn(object $test, User $user): void
{
    $test->actingAs($user);
    request()->setUserResolver(fn (): User => $user);
}

function ceilingStaffAndTicket(object $test): array
{
    $test->seed(RolesAndPermissionsSeeder::class);
    $staff = User::factory()->create(['name' => 'Staff '.CEILING_MARKUP, 'locale' => 'en']);
    $staff->givePermissionTo(config('admin.permissions.support_reply'));

    $ticket = app(SupportTicketService::class)->createTicket(User::factory()->create(), [
        'category' => SupportTicket::CATEGORY_TECHNICAL,
        'subject' => CEILING_MARKUP,
        'message' => 'Help, please.',
        'attachments' => [],
    ]);

    $recipient = NotificationRecipient::query()->with(['notification', 'user'])->where('user_id', $staff->getKey())->firstOrFail();

    return [$staff, $ticket, $recipient];
}

function ceilingPrivate(object $service, string $method, mixed ...$arguments): mixed
{
    return (new ReflectionMethod($service, $method))->invoke($service, ...$arguments);
}

it('shows markup in a ticket subject and a display name as text in a staff notification', function (bool $ticketGone): void {
    [, $ticket, $recipient] = ceilingStaffAndTicket($this);

    if ($ticketGone) {
        $ticket->delete();
    }

    $presented = app(NotificationService::class)->presentRecipient($recipient->fresh(['notification', 'user']));

    expect($presented['messageHtml'])->not->toContain('<a ')->toContain('&lt;a href=')
        ->and((string) $presented['previewHtml'])->not->toContain('<a ')
        ->and((string) $presented['dropdownPreviewHtml'])->not->toContain('<a ')
        ->and($presented['message'])->not->toContain('<a ')
        ->and($presented['messagePlain'])->toContain(CEILING_MARKUP)->not->toContain('&lt;')
        ->and($presented['title'])->not->toContain('&lt;')
        ->and($recipient->notification->message)->not->toContain('<a ');

    $push = ceilingPrivate(app(BrowserPushDeliveryService::class), 'payloadForRecipient', $recipient->fresh(['notification', 'user']));

    expect($push['body'])->not->toContain('&lt;')
        ->and($push['title'])->not->toContain('&lt;');
})->with(['open ticket' => [false], 'ticket gone' => [true]]);

it('escapes replacement values in the mailed body of a keyed notification', function (): void {
    $user = User::factory()->create(['locale' => 'en']);
    $notification = Notification::query()->create([
        'sender_type' => Notification::SENDER_TYPE_SYSTEM,
        'type' => 'info',
        'title' => 'Join request',
        'message' => '',
        'message_key' => 'organization.notifications.join_request',
        'params' => ['actor' => CEILING_MARKUP, 'organization' => 'School & <b>Co</b>'],
        'created_at' => now(),
    ]);
    $recipient = NotificationRecipient::query()->create(['notification_id' => $notification->getKey(), 'user_id' => $user->getKey()]);

    $mail = ceilingPrivate(
        app(EmailNotificationDeliveryService::class),
        'buildMail',
        $recipient->fresh(['notification', 'user']),
        $user,
        App\Enums\EmailNotificationCategory::Promotions,
    );
    $html = $mail->render();

    expect($html)->not->toContain('<a href="https://elsewhere.example/x"')
        ->not->toContain('<b>Co</b>')
        ->toContain('&lt;a href=')
        ->and($mail->bodyText)->toContain('School & <b>Co</b>');
});

it('keeps a new user topic out of the shared catalogue', function (): void {
    $grade = App\Models\EducationGrade::query()->create(['number' => 1, 'code' => 'ceiling-grade', 'name' => '1', 'is_active' => true, 'sort_order' => 1]);
    $subject = App\Models\EducationSubject::query()->create(['grade_id' => $grade->getKey(), 'code' => 'ceiling-subject', 'name' => 'Math', 'slug' => 'ceiling-math', 'is_active' => true, 'sort_order' => 1]);
    $user = User::factory()->create();
    $data = ['name' => 'My own topic', 'grade_id' => $grade->getKey(), 'subject_id' => $subject->getKey()];

    app(EducationCatalogService::class)->createTopic($data, 'uz', $user);
    app(EducationCatalogService::class)->createTopic($data, 'uz', $user);

    expect(EducationTopic::query()->whereNull('user_id')->count())->toBe(0)
        ->and(EducationTopic::query()->where('user_id', $user->getKey())->count())->toBe(1);
});

it('counts one play per person, set and minute', function (): void {
    $spy = $this->spy(DailyAnalyticsService::class);
    $spy->allows('tryRecordGamePlay')->andReturnTrue();
    $stats = app(GamePlayStatsService::class);

    ceilingSignIn($this, User::factory()->create());
    expect($stats->tryRecordDemoPlay('biology', 'tug_of_war'))->toBeTrue()
        ->and($stats->tryRecordDemoPlay('biology', 'tug_of_war'))->toBeTrue();
    $spy->shouldHaveReceived('tryRecordGamePlay')->once();

    $stats->tryRecordDemoPlay('math', 'tug_of_war');
    ceilingSignIn($this, User::factory()->create());
    $stats->tryRecordDemoPlay('biology', 'tug_of_war');
    $spy->shouldHaveReceived('tryRecordGamePlay')->times(3);

    $this->travel(61)->seconds();
    $stats->tryRecordDemoPlay('biology', 'tug_of_war');
    $spy->shouldHaveReceived('tryRecordGamePlay')->times(4);
});

it('counts one play of a content set per person and minute across its games', function (): void {
    $spy = $this->spy(DailyAnalyticsService::class);
    $spy->allows('tryRecordGamePlay')->andReturnTrue();
    $set = (new App\Models\ContentSet)->forceFill(['id' => 4242]);
    ceilingSignIn($this, User::factory()->create());

    app(GamePlayStatsService::class)->tryRecordPlay($set, 'tug_of_war');
    app(GamePlayStatsService::class)->tryRecordPlay($set, 'tug_of_war');
    app(GamePlayStatsService::class)->recordPlay($set, 'match_pairs');

    $spy->shouldHaveReceived('tryRecordGamePlay')->once();
    $spy->shouldNotHaveReceived('recordGamePlay');
});

it('frees the minute when a play could not be recorded', function (): void {
    $spy = $this->spy(DailyAnalyticsService::class);
    $spy->allows('tryRecordGamePlay')->andReturn(false, true);
    ceilingSignIn($this, User::factory()->create());
    $stats = app(GamePlayStatsService::class);

    expect($stats->tryRecordDemoPlay('biology', 'tug_of_war'))->toBeFalse()
        ->and($stats->tryRecordDemoPlay('biology', 'tug_of_war'))->toBeTrue();
    $spy->shouldHaveReceived('tryRecordGamePlay')->twice();
});

it('counts one chess bot game per person and minute', function (): void {
    chessEnable();
    $spy = $this->spy(DailyAnalyticsService::class);
    $this->actingAs(chessUser(11, 'ceiling.player'));

    foreach (range(1, 3) as $ignored) {
        $this->postJson('/api/chess/bot-games', ['level' => 2, 'color' => 'white'])
            ->assertNoContent();
    }

    $spy->shouldHaveReceived('recordGamePlay')->once();
});

it('refuses a list in a free-game text field as invalid input', function (string $path, string $field): void {
    $this->withHeader('User-Agent', 'Pest Test Browser')->get('/uz/games/flags')->assertOk();

    $this->withHeaders(trustedBrowserApiHeaders(['X-CSRF-TOKEN' => (string) session()->token()]))
        ->postJson('/uz/api/free-games/flags/'.$path, [$field => ['x']])
        ->assertStatus(422)
        ->assertJsonValidationErrors($field);
})->with([
    'round start' => ['rounds', 'username'],
    'progress' => ['progress', 'round_token'],
    'ranking' => ['rankings', 'result_token'],
    'play counter' => ['analytics', 'play_token'],
]);

it('logs the class and SQLSTATE of a failed query without its message', function (): void {
    try {
        DB::select('select * from no_such_table where email = ?', ['private@example.com']);
    } catch (Throwable $exception) {
    }

    $this->mock(FreeSubscriptionService::class)->shouldReceive('ensure')->andThrow($exception);
    Log::spy();

    app(EnsureFreeSubscription::class)->handle(new Login('web', User::factory()->create(), false));

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context['exception'] === $exception::class
        && $context['sqlstate'] === 'HY000'
        && ! str_contains(json_encode($context), 'private@example.com'));
});

it('starts a referral block from now when the previous one has lapsed', function (): void {
    $this->seed(PlansSeeder::class);
    config([
        'edugames.referral.enabled' => true,
        'edugames.referral.credits' => [],
        'edugames.referral.plus_interval' => 1,
        'edugames.referral.plus_days' => 30,
    ]);
    $referrer = User::factory()->create();
    $plan = App\Models\Plan::query()->where('code', 'plus')->firstOrFail();
    Subscription::query()->create([
        'user_id' => $referrer->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'referral',
        'starts_at' => now()->subDays(100),
        'ends_at' => now()->subDays(70),
        'current_period_starts_at' => now()->subDays(100),
        'current_period_ends_at' => now()->subDays(70),
    ]);
    App\Models\Referral::query()->create([
        'referrer_user_id' => $referrer->getKey(),
        'code' => 'CEILING1',
        'invitee_user_id' => User::factory()->create()->getKey(),
        'status' => App\Models\Referral::STATUS_QUALIFIED,
        'qualified_at' => now(),
    ]);

    app(ReferralRewardService::class)->settle($referrer);

    $latest = Subscription::query()->where('user_id', $referrer->getKey())->where('source', 'referral')->orderByDesc('current_period_ends_at')->firstOrFail();

    expect($latest->current_period_ends_at->greaterThan(now()->addDays(29)))->toBeTrue();
});

it('frees the minute of an unbound guest when a play could not be recorded', function (): void {
    $spy = $this->spy(DailyAnalyticsService::class);
    $spy->allows('tryRecordGamePlay')->andReturn(false, true);
    request()->setLaravelSession(app('session.store'));
    $stats = app(GamePlayStatsService::class);
    $record = fn (): bool => $stats->tryRecordDemoPlay('passage', 'speed-reading', unboundGuest: 'a-gateway');

    expect($record())->toBeFalse()
        ->and($record())->toBeTrue();
    $spy->shouldHaveReceived('tryRecordGamePlay')->twice();
});

it('reports a failed analytics day without the exception message', function (): void {
    Illuminate\Support\Facades\Exceptions::fake();
    $service = Mockery::mock(DailyAnalyticsService::class)->makePartial();
    $service->shouldReceive('flush')->andThrow(new LogicException('binding private@example.com'));

    $service->flushRecent(days: 1);

    Illuminate\Support\Facades\Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'analytics.flush_day_failed: LogicException');
    Illuminate\Support\Facades\Exceptions::assertNotReported(LogicException::class);
});

it('keeps the daily allowances unspent on a request refused before them', function (string $refusal): void {
    ceilingCardSetUp($this, 1, 1);
    $user = User::factory()->create();
    $number = '8600 1234 1234 0001';

    if ($refusal === 'card limit') {
        config(['edugames.payments.click.recurring_card_limit' => 1]);
        PaymentMethod::query()->create([
            'user_id' => $user->getKey(),
            'provider' => 'click_card',
            'card_token' => 'TOK-SAVED',
            'card_number_masked' => '860099******9999',
            'card_type' => 'uzcard',
            'status' => PaymentMethod::STATUS_ACTIVE,
            'verified_at' => now(),
        ]);
    }

    ceilingCardRequest($this, $user, $refusal === 'scheme' ? '4111 1111 1111 1111' : $number)->assertStatus(422);
    ceilingCardRequest($this, User::factory()->create(), $number)->assertOk();
})->with(['scheme', 'card limit']);

it('keeps the address allowance unspent on a request refused by the card ceiling', function (): void {
    ceilingCardSetUp($this, 1, 2);

    ceilingCardRequest($this, User::factory()->create(), '8600 1234 1234 0001')->assertOk();
    ceilingCardRequest($this, User::factory()->create(), '8600 1234 1234 0001')->assertStatus(422);
    ceilingCardRequest($this, User::factory()->create(), '8600 1234 1234 0002')->assertOk();
});
