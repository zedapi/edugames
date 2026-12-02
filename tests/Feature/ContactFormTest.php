<?php

use App\Jobs\SendContactMessageAlertJob;
use App\Mail\ContactMessageMail;
use App\Models\ContactMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

it('delivers the contact message to the configured inbox and redirects with a success status', function (): void {
    Mail::fake();
    config(['edugames.contact.inbox' => 'inbox@edugames.test']);

    $response = $this->post('/uz/contact', [
        'name' => 'Malika Karimova',
        'email' => 'sender@example.com',
        'message' => 'Salom, savolim bor edi.',
    ]);

    $response->assertRedirect(route('contact.show', ['locale' => 'uz']));
    $response->assertSessionHas('status', __('contact.form.success'));

    Mail::assertSent(ContactMessageMail::class, function (ContactMessageMail $mail): bool {
        return $mail->hasTo('inbox@edugames.test')
            && $mail->senderEmail === 'sender@example.com'
            && $mail->senderName === 'Malika Karimova';
    });
});

it('stores the message and stamps the e-mail delivery', function (): void {
    Mail::fake();
    config(['edugames.contact.inbox' => 'inbox@edugames.test']);

    $this->post('/uz/contact', [
        'name' => 'Malika Karimova',
        'email' => 'sender@example.com',
        'message' => 'Salom, savolim bor edi.',
    ])->assertRedirect();

    $record = ContactMessage::query()->sole();

    expect($record->name)->toBe('Malika Karimova')
        ->and($record->email)->toBe('sender@example.com')
        ->and($record->message)->toBe('Salom, savolim bor edi.')
        ->and($record->locale)->toBe('uz')
        ->and($record->mail_delivered_at)->not->toBeNull()
        ->and($record->handled_at)->toBeNull();

    // The body a mailbox loss must be recoverable from is never readable in the column.
    expect((string) $record->getRawOriginal('message'))->not->toContain('Salom, savolim bor edi.');
});

it('keeps the stored message when the mail relay refuses it', function (): void {
    config(['edugames.contact.inbox' => 'inbox@edugames.test']);

    $transportSecret = 'Bearer fake-contact-mail-secret';
    $logged = [];
    $log = Log::spy();
    $log->shouldReceive('debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency', 'log', 'write')
        ->andReturnUsing(function (mixed ...$arguments) use (&$logged): void {
            $logged[] = (string) json_encode($arguments, JSON_UNESCAPED_SLASHES);
        });
    $log->shouldReceive('channel')->andReturnSelf();

    Mail::shouldReceive('to')
        ->once()
        ->andThrow(new RuntimeException($transportSecret, 51));

    $this->from('/uz/contact')
        ->post('/uz/contact', [
            'name' => 'Malika Karimova',
            'email' => 'sender@example.com',
            'message' => 'Salom, savolim bor edi.',
        ])
        ->assertSessionHas('error', __('contact.form.failed'));

    $record = ContactMessage::query()->sole();
    $serializedLog = implode("\n", $logged);

    expect($record->message)->toBe('Salom, savolim bor edi.')
        ->and($record->mail_delivered_at)->toBeNull()
        ->and($serializedLog)->toContain('Contact message delivery failed')
        ->and($serializedLog)->toContain((string) $record->id)
        ->and($serializedLog)->toContain(RuntimeException::class)
        ->and($serializedLog)->toContain('51')
        ->and($serializedLog)->not->toContain($transportSecret)
        ->and($serializedLog)->not->toContain('sender@example.com')
        ->and($serializedLog)->not->toContain('Salom, savolim bor edi.');
});

it('pings the operators chat only when one is configured', function (): void {
    Mail::fake();
    Bus::fake();
    config(['edugames.contact.inbox' => 'inbox@edugames.test', 'edugames.contact.telegram_chat_id' => null]);

    $payload = [
        'name' => 'Malika Karimova',
        'email' => 'sender@example.com',
        'message' => 'Salom, savolim bor edi.',
    ];

    $this->post('/uz/contact', $payload)->assertRedirect();
    Bus::assertNotDispatched(SendContactMessageAlertJob::class);

    config(['edugames.contact.telegram_chat_id' => '-1001234567890']);
    $this->post('/uz/contact', $payload)->assertRedirect();
    Bus::assertDispatched(SendContactMessageAlertJob::class);
});

it('keeps the sender name, address and message out of the telegram ping', function (): void {
    Mail::fake();
    config([
        'edugames.contact.inbox' => 'inbox@edugames.test',
        'edugames.contact.telegram_chat_id' => '-1001234567890',
        'edugames.notifications.telegram.bot_token' => 'test-token',
    ]);
    Illuminate\Support\Facades\Http::fake([
        'api.telegram.org/*' => Illuminate\Support\Facades\Http::response(['ok' => true], 200),
    ]);

    $this->post('/uz/contact', [
        'name' => 'Malika Karimova',
        'email' => 'sender@example.com',
        'message' => 'Salom, savolim bor edi.',
    ])->assertRedirect();

    $record = ContactMessage::query()->sole();
    app(SendContactMessageAlertJob::class, ['contactMessageId' => $record->id])
        ->handle(app(App\Services\Notifications\TelegramBotApiClient::class));

    Illuminate\Support\Facades\Http::assertSent(function (Illuminate\Http\Client\Request $request) use ($record): bool {
        $text = (string) ($request->data()['text'] ?? '');

        return str_contains($text, '#'.$record->id)
            && ! str_contains($text, 'Malika Karimova')
            && ! str_contains($text, 'sender@example.com')
            && ! str_contains($text, 'Salom, savolim bor edi.');
    });
});

it('tells the visitor when the contact message could not be delivered', function (): void {
    config(['edugames.contact.inbox' => 'inbox@edugames.test']);

    Mail::shouldReceive('to')
        ->once()
        ->andThrow(new RuntimeException('smtp unavailable'));

    $this->from('/uz/contact')
        ->post('/uz/contact', [
            'name' => 'Malika Karimova',
            'email' => 'sender@example.com',
            'message' => 'Salom, savolim bor edi.',
        ])
        ->assertRedirect('/uz/contact')
        ->assertSessionHas('error', __('contact.form.failed'));
});

it('refuses the submission when no inbox is configured instead of claiming success', function (): void {
    Mail::fake();
    config(['edugames.contact.inbox' => null, 'mail.from.address' => null]);

    $this->from('/uz/contact')
        ->post('/uz/contact', [
            'name' => 'Malika Karimova',
            'email' => 'sender@example.com',
            'message' => 'Salom, savolim bor edi.',
        ])
        ->assertRedirect('/uz/contact')
        ->assertSessionHas('error', __('contact.form.failed'))
        ->assertSessionMissing('status');

    Mail::assertNothingSent();
    expect(ContactMessage::query()->count())->toBe(0);
});

it('treats a filled honeypot field as success without sending any mail', function (): void {
    Mail::fake();
    config(['edugames.contact.inbox' => 'inbox@edugames.test']);

    $response = $this->from('/uz/contact')->post('/uz/contact', [
        'name' => 'Spam Bot',
        'email' => 'bot@example.com',
        'message' => 'buy cheap stuff',
        'website' => 'http://spam.example',
    ]);

    $response->assertRedirect();
    $response->assertSessionHas('status', __('contact.form.success'));

    // assertNothingSent, not assertNothingQueued: the controller calls sendNow(), which a
    // fake records as sent, so the queued assertion passes even when the honeypot leaks.
    Mail::assertNothingSent();
    expect(ContactMessage::query()->count())->toBe(0);
});

it('rejects contact submissions with missing required fields', function (): void {
    Mail::fake();
    config(['edugames.contact.inbox' => 'inbox@edugames.test']);

    $response = $this->from('/uz/contact')->post('/uz/contact', [
        'name' => '',
        'email' => 'not-an-email',
        'message' => 'x',
    ]);

    $response->assertSessionHasErrors(['name', 'email', 'message']);
    Mail::assertNothingSent();
    expect(ContactMessage::query()->count())->toBe(0);
});

it('rate limits contact submissions after six attempts per minute', function (): void {
    Mail::fake();
    config(['edugames.contact.inbox' => 'inbox@edugames.test']);

    $payload = [
        'name' => 'Repeat Sender',
        'email' => 'repeat@example.com',
        'message' => 'A valid repeated message.',
    ];

    for ($attempt = 1; $attempt <= 6; $attempt++) {
        $this->post('/uz/contact', $payload)->assertRedirect();
    }

    $this->post('/uz/contact', $payload)->assertStatus(429);
});

it('marks the alert job failed and logs an error when telegram rejects the ping', function (): void {
    config([
        'edugames.contact.telegram_chat_id' => '-1001234567890',
        'edugames.notifications.telegram.bot_token' => 'test-token',
    ]);
    Http::fake([
        'api.telegram.org/*' => Http::response(['ok' => false, 'error_code' => 400], 400),
    ]);
    Log::spy();
    Event::fake([JobFailed::class]);

    SendContactMessageAlertJob::dispatchSync(41);

    // A rejected reply is permanent: the job must surface it as a failure the worker
    // records, not complete silently, and must not re-send it through $tries.
    Log::shouldHaveReceived('error')
        ->once()
        ->with('contact_message.telegram_alert.rejected', ['contact_message_id' => 41, 'status' => 400]);
    Event::assertDispatched(JobFailed::class, fn (JobFailed $event): bool => $event->exception->getMessage() === 'contact_alert_rejected');
    Http::assertSentCount(1);
});
