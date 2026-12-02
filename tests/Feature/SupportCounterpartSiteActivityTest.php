<?php

use App\Models\SupportMessage;
use App\Models\SupportParticipant;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Support\SupportTicketService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('broadcasting.default', 'null');
    $this->seed(RolesAndPermissionsSeeder::class);
    Carbon::setTestNow(Carbon::parse('2026-10-18 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function siteActivityTicket(User $owner): SupportTicket
{
    return app(SupportTicketService::class)->createTicket($owner, [
        'category' => SupportTicket::CATEGORY_OTHER,
        'subject' => 'Pulni qaytarish',
        'message' => 'Iltimos, to\'lovni qaytaring.',
        'attachments' => [],
    ])->refresh();
}

function siteActivitySession(User $user, Carbon $at): void
{
    DB::table('sessions')->insert([
        'id' => Str::random(40),
        'user_id' => $user->getKey(),
        'ip_address' => '127.0.0.1',
        'user_agent' => 'test',
        'payload' => '',
        'last_activity' => $at->getTimestamp(),
    ]);
}

function siteActivityPageFragment(string $key, ?string $value): string
{
    $flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT;

    return substr((string) json_encode(substr((string) json_encode([$key => $value], $flags), 1, -1), $flags), 1, -1);
}

function siteActivityFormat(Carbon $at): string
{
    return $at->copy()->timezone(config('app.timezone'))->format('d.m.Y H:i');
}

it('shows staff the owner\'s newest site session when the owner never opened the chat', function () {
    config()->set('session.driver', 'database');
    $staff = User::factory()->admin()->create();
    $owner = User::factory()->create(['last_login_at' => now()->subDays(3)]);
    $stranger = User::factory()->create();
    siteActivitySession($owner, now()->subDays(2));
    siteActivitySession($owner, now()->subHours(5));
    siteActivitySession($stranger, now()->subMinutes(2));
    $ticket = siteActivityTicket($owner);

    DB::enableQueryLog();
    $counterpart = app(SupportTicketService::class)->presentCounterpart($ticket, $staff);
    $sessionQueries = collect(DB::getQueryLog())
        ->filter(fn (array $query): bool => str_contains($query['query'], '"sessions"'))
        ->count();
    DB::disableQueryLog();

    expect(SupportParticipant::query()->where('ticket_id', $ticket->getKey())->where('user_id', $owner->getKey())->value('last_seen_at'))->toBeNull()
        ->and($counterpart['lastSeenAt'])->toBeNull()
        ->and($counterpart['presenceVisible'])->toBeTrue()
        ->and($counterpart['siteLastActiveAtFull'])->toBe(siteActivityFormat(now()->subHours(5)))
        ->and($sessionQueries)->toBe(1);
});

it('shows staff the owner\'s newest session when the owner has never signed in through the login form', function () {
    config()->set('session.driver', 'database');
    $staff = User::factory()->admin()->create();
    $owner = User::factory()->create(['last_login_at' => null]);
    siteActivitySession($owner, now()->subMinutes(40));
    $ticket = siteActivityTicket($owner);

    $counterpart = app(SupportTicketService::class)->presentCounterpart($ticket, $staff);

    expect($counterpart['siteLastActiveAtFull'])->toBe(siteActivityFormat(now()->subMinutes(40)));
});

it('shows staff the owner\'s last sign-in when it is newer than every session', function () {
    config()->set('session.driver', 'database');
    $staff = User::factory()->admin()->create();
    $owner = User::factory()->create(['last_login_at' => now()->subHours(1)]);
    siteActivitySession($owner, now()->subDays(1));
    $ticket = siteActivityTicket($owner);

    $counterpart = app(SupportTicketService::class)->presentCounterpart($ticket, $staff);

    expect($counterpart['siteLastActiveAtFull'])->toBe(siteActivityFormat(now()->subHours(1)));
});

it('ignores the sessions table when sessions are not stored in the database', function () {
    config()->set('session.driver', 'array');
    $staff = User::factory()->admin()->create();
    $owner = User::factory()->create(['last_login_at' => now()->subDays(4)]);
    siteActivitySession($owner, now()->subMinutes(10));
    $ticket = siteActivityTicket($owner);

    $counterpart = app(SupportTicketService::class)->presentCounterpart($ticket, $staff);

    expect($counterpart['siteLastActiveAtFull'])->toBe(siteActivityFormat(now()->subDays(4)));
});

it('keeps chat presence and gives no site activity once the owner has been seen in the chat', function () {
    config()->set('session.driver', 'database');
    $staff = User::factory()->admin()->create();
    $owner = User::factory()->create(['last_login_at' => now()->subMinutes(5)]);
    siteActivitySession($owner, now()->subMinutes(1));
    $ticket = siteActivityTicket($owner);
    $seenAt = now()->subHours(2);
    SupportParticipant::query()
        ->where('ticket_id', $ticket->getKey())
        ->where('user_id', $owner->getKey())
        ->update(['last_seen_at' => $seenAt]);

    $counterpart = app(SupportTicketService::class)->presentCounterpart($ticket->refresh(), $staff);

    expect($counterpart['lastSeenAtFull'])->toBe(siteActivityFormat($seenAt))
        ->and($counterpart['online'])->toBeFalse()
        ->and($counterpart['siteLastActiveAtFull'])->toBeNull();
});

it('gives no site activity when neither a session nor a sign-in exists', function () {
    config()->set('session.driver', 'database');
    $staff = User::factory()->admin()->create();
    $owner = User::factory()->create(['last_login_at' => null]);
    $ticket = siteActivityTicket($owner);

    $counterpart = app(SupportTicketService::class)->presentCounterpart($ticket, $staff);

    expect($counterpart['lastSeenAt'])->toBeNull()
        ->and($counterpart['siteLastActiveAtFull'])->toBeNull();
});

it('never shows the ticket owner a staff member\'s site activity', function () {
    config()->set('session.driver', 'database');
    $staff = User::factory()->admin()->create(['last_login_at' => now()->subMinutes(3)]);
    $owner = User::factory()->create(['last_login_at' => now()->subDays(1)]);
    siteActivitySession($staff, now()->subMinutes(1));
    $ticket = siteActivityTicket($owner);
    SupportParticipant::query()->create([
        'ticket_id' => $ticket->getKey(),
        'user_id' => $staff->getKey(),
        'role' => SupportMessage::ROLE_ADMIN,
    ]);

    $service = app(SupportTicketService::class);
    $viaParticipant = $service->presentCounterpart($ticket->refresh(), $owner);
    $ticket->forceFill(['assigned_admin_id' => $staff->getKey()])->save();
    $viaAssignment = $service->presentCounterpart($ticket->refresh(), $owner);

    expect($viaParticipant['ref'])->toBe($service->participantRef($ticket, $staff->getKey()))
        ->and($viaParticipant['presenceVisible'])->toBeFalse()
        ->and($viaParticipant['siteLastActiveAtFull'] ?? null)->toBeNull()
        ->and($viaAssignment['siteLastActiveAtFull'] ?? null)->toBeNull();
});

it('hands the staff ticket page the site activity and its own label in every locale', function (string $locale, string $expectedLabel) {
    $staff = User::factory()->admin()->create();
    $owner = User::factory()->create(['last_login_at' => now()->subHours(6)]);
    $ticket = siteActivityTicket($owner);
    app()->setLocale($locale);
    $label = __('support.site_last_active');

    expect($label)->toBe($expectedLabel)
        ->and($label)->not->toBe(__('support.last_seen'));

    $this->actingAs($staff)
        ->get('/'.$locale.'/support/'.$ticket->public_id)
        ->assertOk()
        ->assertSee(siteActivityPageFragment('siteLastActive', $label), false)
        ->assertSee(siteActivityPageFragment('siteLastActiveAtFull', siteActivityFormat(now()->subHours(6))), false)
        ->assertSee(':class="counterpartShowsSiteActivity() ? \'min-w-0\' : \'max-w-[11rem] truncate sm:max-w-none\'"', false);
})->with([
    ['en', 'Last active on the site: :time'],
    ['uz', 'Saytda oxirgi faollik: :time'],
    ['ru', 'Последняя активность на сайте: :time'],
    ['de', 'Zuletzt auf der Website aktiv: :time'],
    ['es', 'Última actividad en el sitio: :time'],
]);

it('loads the staff ticket page without site activity when the owner\'s account is deleted', function () {
    config()->set('session.driver', 'database');
    $staff = User::factory()->admin()->create();
    $owner = User::factory()->create(['last_login_at' => now()->subHours(2)]);
    siteActivitySession($owner, now()->subHours(1));
    $ticket = siteActivityTicket($owner);
    $owner->delete();

    expect(User::withTrashed()->find($owner->getKey())?->trashed())->toBeTrue();

    $this->actingAs($staff)
        ->get('/en/support/'.$ticket->public_id)
        ->assertOk()
        ->assertSee(siteActivityPageFragment('siteLastActiveAtFull', null), false);
});
