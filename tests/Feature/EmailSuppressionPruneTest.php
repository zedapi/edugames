<?php

use App\Models\EmailSuppression;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

function seedSuppression(string $address, int $daysAgo): EmailSuppression
{
    return EmailSuppression::query()->create([
        'email_hash' => EmailSuppression::hash($address),
        'reason' => EmailSuppression::REASON_BOUNCE,
        'suppressed_at' => now()->subDays($daysAgo),
    ]);
}

it('removes only the entries past the retention window, across more than one chunk', function (): void {
    config(['edugames.notifications.email.suppression_retention_days' => 30]);

    $aged = collect(range(1, 5))->map(fn (int $i): EmailSuppression => seedSuppression("aged-$i@example.test", 40));
    $fresh = collect(range(1, 3))->map(fn (int $i): EmailSuppression => seedSuppression("fresh-$i@example.test", 5));

    $this->artisan('notifications:prune-email-suppressions', ['--chunk' => 2])->assertSuccessful();

    expect(EmailSuppression::query()->count())->toBe(3);

    $aged->each(fn (EmailSuppression $row) => expect(EmailSuppression::query()->whereKey($row->getKey())->exists())->toBeFalse());
    $fresh->each(fn (EmailSuppression $row) => expect(EmailSuppression::query()->whereKey($row->getKey())->exists())->toBeTrue());
});

it('keeps an entry recorded exactly at the retention floor', function (): void {
    config(['edugames.notifications.email.suppression_retention_days' => 10]);

    seedSuppression('floor@example.test', 5);

    $this->artisan('notifications:prune-email-suppressions')->assertSuccessful();

    expect(EmailSuppression::query()->count())->toBe(1);
});

it('serves the retention sweep from its own index', function (): void {
    expect(Schema::hasIndex('email_suppressions', 'email_suppression_retention_idx'))->toBeTrue();
});
