<?php

use App\Support\EmailAddress;

it('matches an address only when every byte is the same after case and spaces', function (?string $stored, ?string $given, bool $same): void {
    expect(EmailAddress::matches($stored, $given))->toBe($same);
})->with([
    'identical' => ['teacher@gmail.com', 'teacher@gmail.com', true],
    'letter case and spaces' => [' Teacher@Gmail.com ', 'teacher@gmail.com', true],
    'identical non-ASCII' => ['ánna@example.com', 'ánna@example.com', true],
    'accent in the stored domain' => ['teacher@gmáil.com', 'teacher@gmail.com', false],
    'accent in the given domain' => ['teacher@gmail.com', 'teacher@gmáil.com', false],
    'accent in the stored local part' => ['ánna@example.com', 'anna@example.com', false],
    'accent in the given local part' => ['anna@example.com', 'ánna@example.com', false],
    'missing stored address' => [null, 'teacher@gmail.com', false],
]);
