<?php

use App\Models\ContactMessage;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function agedContactMessage(int $days): ContactMessage
{
    $message = ContactMessage::query()->create([
        'uuid' => (string) Str::uuid(),
        'name' => 'Sender',
        'email' => 'sender@example.test',
        'message' => 'Hello',
        'locale' => 'uz',
    ]);
    $message->forceFill(['created_at' => now()->subDays($days)])->save();

    return $message;
}

it('reports without deleting unless applied', function (): void {
    agedContactMessage(366);

    $this->artisan('contact:prune-messages')->assertSuccessful();

    expect(ContactMessage::query()->count())->toBe(1);
});

it('removes a message past the retention period and keeps a younger one', function (): void {
    $kept = agedContactMessage(364);
    agedContactMessage(366);

    $this->artisan('contact:prune-messages --apply')->assertSuccessful();

    expect(ContactMessage::query()->pluck('id')->all())->toBe([$kept->getKey()]);
});

it('keeps the scheduled sweep off until it is enabled', function (): void {
    Artisan::call('inspire');
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_contains((string) $event->command, 'contact:prune-messages'));

    expect((bool) config('edugames.contact.prune_enabled'))->toBeFalse()
        ->and($event->filtersPass(app()))->toBeFalse();

    config(['edugames.contact.prune_enabled' => true]);

    expect($event->filtersPass(app()))->toBeTrue();
});
