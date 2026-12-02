<?php

use App\Enums\MailSendResult;
use App\Jobs\SendSignInAlertMailJob;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\Auth\DeviceSessionService;
use App\Services\Auth\KnownDeviceSignInService;
use App\Services\Auth\SignInAlertMailService;
use App\Services\Mail\BrevoTransactionalMailService;
use App\Support\MailType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

const SIGN_IN_ALERT_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/143.0 Safari/537.36';

function signInAlertRequest(User $user, string $sessionId, string $ipAddress, ?string $deviceToken = null): Request
{
    $request = Request::create('/uz/login', 'POST');
    $session = new Store('sign-in-alert-test', new ArraySessionHandler(120));
    $session->setId(substr(hash('sha256', $sessionId), 0, 40));
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(fn (): User => $user);
    $request->headers->set('User-Agent', SIGN_IN_ALERT_AGENT);
    $request->server->set('REMOTE_ADDR', $ipAddress);

    if ($deviceToken !== null) {
        $request->cookies->set((string) config('edugames.auth.known_device_cookie.name'), $deviceToken);
    }

    return $request;
}

function signInAlertSession(User $user, string $sessionId): UserDevice
{
    return UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => substr(hash('sha256', $sessionId), 0, 40),
        'device_name' => app(DeviceSessionService::class)->deviceNameForUserAgent(SIGN_IN_ALERT_AGENT),
        'user_agent_hash' => hash('sha256', SIGN_IN_ALERT_AGENT),
        'signed_in_at' => now(),
        'last_used_at' => now(),
    ]);
}

it('emails the owner on an unrecognised device sign-in and stays quiet on a trusted repeat', function (): void {
    Queue::fake()->except([SendSignInAlertMailJob::class]);
    $sent = [];

    app()->instance(BrevoTransactionalMailService::class, new class($sent) extends BrevoTransactionalMailService
    {
        public function __construct(private array &$captured) {}

        public function send(
            string $toEmail,
            string $toName,
            string $subject,
            string $htmlView,
            string $textView,
            array $data = [],
            string $mailType = MailType::TRANSACTIONAL,
            ?int $expiresAt = null,
        ): MailSendResult {
            $this->captured[] = ['email' => $toEmail, 'subject' => $subject, 'view' => $htmlView, 'data' => $data];

            return MailSendResult::Sent;
        }
    });

    $user = User::factory()->create(['locale' => 'en', 'email_verified_at' => now()]);
    $token = str_repeat('H', 43);

    app(KnownDeviceSignInService::class)->review(
        signInAlertRequest($user, 'mail-first-session', '203.0.113.30', $token),
        $user,
        signInAlertSession($user, 'mail-first-session'),
        authMethod: 'password',
    );

    expect($sent)->toHaveCount(1)
        ->and($sent[0]['email'])->toBe(strtolower($user->email))
        ->and($sent[0]['view'])->toBe('emails.auth.sign-in-alert')
        ->and($sent[0]['subject'])->toBe(__('auth.mail.sign_in_alert.new_device_subject', [], 'en'))
        ->and(collect($sent[0]['data']['rows'])->pluck('label')->all())
        ->toContain(__('auth.mail.sign_in_alert.location_label', [], 'en'))
        ->and(collect($sent[0]['data']['rows'])->pluck('value')->all())
        ->toContain(__('profile.location_unavailable', [], 'en').' (203.0.113.x)')
        ->and(json_encode($sent[0], JSON_UNESCAPED_UNICODE))->not->toContain('203.0.113.30');

    app(KnownDeviceSignInService::class)->review(
        signInAlertRequest($user, 'mail-second-session', '203.0.113.30', $token),
        $user,
        signInAlertSession($user, 'mail-second-session'),
        authMethod: 'password',
    );

    expect($sent)->toHaveCount(1);

    app(KnownDeviceSignInService::class)->review(
        signInAlertRequest($user, 'mail-third-session', '198.51.100.44', $token),
        $user,
        signInAlertSession($user, 'mail-third-session'),
        authMethod: 'password',
    );

    expect($sent)->toHaveCount(2)
        ->and($sent[1]['subject'])->toBe(__('auth.mail.sign_in_alert.new_location_subject', [], 'en'));
});

it('does not email an account whose address is not verified', function (): void {
    $user = User::factory()->create(['email_verified_at' => null]);

    expect(app(SignInAlertMailService::class)->send($user, [
        'device' => 'Chrome 143 on Windows',
        'location' => '203.0.113.30',
        'time' => '29.07.2026 10:00',
    ], true))->toBe(MailSendResult::Failed);
});

it('keeps the sign-in alert mail copy aligned across every supported locale', function (): void {
    $keys = [
        'badge', 'browser_label', 'location_label', 'time_label', 'recognized', 'security_notice', 'cta',
        'new_device_subject', 'new_device_preheader', 'new_device_headline', 'new_device_intro',
        'new_location_subject', 'new_location_preheader', 'new_location_headline', 'new_location_intro',
    ];

    foreach (['en', 'uz', 'ru', 'de', 'es'] as $locale) {
        foreach ($keys as $key) {
            $line = __('auth.mail.sign_in_alert.'.$key, [], $locale);

            expect($line)->not->toBe('auth.mail.sign_in_alert.'.$key)
                ->and(trim($line))->not->toBe('');
        }
    }
});

/**
 * `2026-09-25-qa.md` QA-05: the alert is sent from the queue, never inside the sign-in request,
 * so a mail provider that hangs cannot hold the response past `max_execution_time` and turn an
 * authenticated sign-in into a 500.
 */
it('queues the sign-in alert instead of calling the mail provider inside the request', function (): void {
    Queue::fake();
    $sent = [];

    app()->instance(BrevoTransactionalMailService::class, new class($sent) extends BrevoTransactionalMailService
    {
        public function __construct(private array &$captured) {}

        public function send(
            string $toEmail,
            string $toName,
            string $subject,
            string $htmlView,
            string $textView,
            array $data = [],
            string $mailType = MailType::TRANSACTIONAL,
            ?int $expiresAt = null,
        ): MailSendResult {
            $this->captured[] = $toEmail;

            return MailSendResult::Sent;
        }
    });

    $user = User::factory()->create(['locale' => 'en', 'email_verified_at' => now()]);

    app(KnownDeviceSignInService::class)->review(
        signInAlertRequest($user, 'queued-session', '203.0.113.31', str_repeat('Q', 43)),
        $user,
        signInAlertSession($user, 'queued-session'),
        authMethod: 'password',
    );

    expect($sent)->toBe([]);
    Queue::assertPushed(SendSignInAlertMailJob::class, 1);
});
