<?php

use App\Mail\Search\SearchRebuildFailedMail;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

it('ships the nightly drift rebuild enabled and keeps its gate', function (): void {
    // The command refuses the one-off retired-subject prune without its expectation
    // flag, so the schedule can carry the drift safety net from the first deploy.
    expect(config('search.scheduled_rebuild_enabled'))->toBeTrue();
    Artisan::call('inspire');
    $event = collect(app(Schedule::class)->events())->first(fn ($item): bool => str_contains((string) $item->command, 'search:rebuild'));
    expect($event)->not->toBeNull();

    config(['search.scheduled_rebuild_enabled' => false]);
    expect($event->filtersPass(app()))->toBeFalse();
    config(['search.scheduled_rebuild_enabled' => true]);
    expect($event->filtersPass(app()))->toBeTrue();
});

it('sends an operations alert only when the scheduled rebuild fails', function (): void {
    Mail::fake();
    Log::spy();
    config(['search.rebuild_alert_email' => 'operator@example.test']);
    Artisan::call('inspire');
    $event = collect(app(Schedule::class)->events())->first(fn ($item): bool => str_contains((string) $item->command, 'search:rebuild'));
    expect($event)->not->toBeNull();

    $event->exitCode = 0;
    $event->callAfterCallbacks(app());
    Mail::assertNothingSent();
    $event->exitCode = 1;
    $event->callAfterCallbacks(app());
    Mail::assertSent(SearchRebuildFailedMail::class, fn (SearchRebuildFailedMail $mail): bool => $mail->hasTo('operator@example.test'));
    Log::shouldHaveReceived('error')->with('search.rebuild_failed')->once();
});

it('records that an operations alert address is not configured', function (): void {
    Mail::fake();
    Log::spy();
    config(['search.rebuild_alert_email' => null]);

    app(\App\Services\Search\SearchRebuildFailureNotifier::class)->notify();

    Mail::assertNothingSent();
    Log::shouldHaveReceived('error')->with('search.rebuild_alert_unconfigured')->once();
});

it('records a mail transport failure without exposing the exception text', function (): void {
    Log::spy();
    config(['search.rebuild_alert_email' => 'operator@example.test']);
    $pending = Mockery::mock(\Illuminate\Mail\PendingMail::class);
    $pending->shouldReceive('send')->once()->andThrow(new RuntimeException('provider-secret-text'));
    Mail::shouldReceive('to')->once()->with('operator@example.test')->andReturn($pending);

    app(\App\Services\Search\SearchRebuildFailureNotifier::class)->notify();

    Log::shouldHaveReceived('error')->with('search.rebuild_alert_failed', ['exception' => RuntimeException::class])->once();
});

it('renders the alert text in Uzbek and English', function (): void {
    app()->setLocale('uz');
    expect((new SearchRebuildFailedMail)->envelope()->subject)->toBe('Qidiruv indeksini yangilash bajarilmadi')
        ->and(view('emails.search.rebuild-failed')->render())->toContain('Sababini server jurnalidan tekshiring.');
    app()->setLocale('en');
    expect((new SearchRebuildFailedMail)->envelope()->subject)->toBe('Search index rebuild failed')
        ->and(view('emails.search.rebuild-failed')->render())->toContain('Check the server log for the cause.');
});
