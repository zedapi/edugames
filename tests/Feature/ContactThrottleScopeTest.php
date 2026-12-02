<?php

use App\Models\ContactMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

it('keeps the contact limiter apart from the other unnamed throttle buckets on the host', function (): void {
    Mail::fake();
    config(['edugames.contact.inbox' => 'inbox@edugames.test']);

    // Six hits on a sibling route with a plain `throttle:N,M`: under a shared
    // `domain|ip` bucket they would exhaust the contact form's own six.
    foreach (range(1, 6) as $ignored) {
        expect($this->get('/auth/google/redirect')->status())->not->toBe(429);
    }

    $this->post('/uz/contact', [
        'name' => 'Malika Karimova',
        'email' => 'sender@example.com',
        'message' => 'Salom, savolim bor edi.',
    ])->assertRedirect(route('contact.show', ['locale' => 'uz']));

    expect(ContactMessage::query()->count())->toBe(1);
});
