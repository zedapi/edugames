<?php

use App\Models\ContactMessage;
use App\Models\SupportMessage;
use App\Models\SupportTicket;

/**
 * The encrypted support columns pass a stored `enc:` envelope through unchanged, so a value
 * that only *starts* with the prefix — text a person typed — must still be encrypted, and
 * must read back as typed rather than as the empty string a failed decrypt returns.
 */
it('encrypts typed text that begins with the envelope prefix and reads it back whole', function (string $model, string $attribute): void {
    $typed = 'enc: parolni unutdim, yordam bering';

    $row = new $model;
    $row->{$attribute} = $typed;

    expect($row->getAttributes()[$attribute])->not->toBe($typed)
        ->and($row->{$attribute})->toBe($typed);
})->with([
    'contact message' => [ContactMessage::class, 'message'],
    'support message' => [SupportMessage::class, 'message'],
    'support ticket subject' => [SupportTicket::class, 'subject'],
]);

it('stores an existing envelope as it is instead of wrapping it twice', function (string $model, string $attribute): void {
    $first = new $model;
    $first->{$attribute} = 'Birinchi xabar';
    $envelope = $first->getAttributes()[$attribute];

    $copy = new $model;
    $copy->{$attribute} = $envelope;

    expect($copy->getAttributes()[$attribute])->toBe($envelope)
        ->and($copy->{$attribute})->toBe('Birinchi xabar');
})->with([
    'contact message' => [ContactMessage::class, 'message'],
    'support message' => [SupportMessage::class, 'message'],
    'support ticket subject' => [SupportTicket::class, 'subject'],
]);
