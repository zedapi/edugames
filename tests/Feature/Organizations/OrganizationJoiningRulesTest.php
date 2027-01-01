<?php

use App\Enums\OrganizationRole;
use App\Enums\SubscriptionStatus;
use App\Filament\Resources\Organizations\Pages\EditOrganization;
use App\Filament\Resources\Organizations\Pages\ListOrganizations;
use App\Jobs\SendOrganizationInviteEmailJob;
use App\Jobs\SendOrganizationLeadAlertJob;
use App\Mail\Organizations\OrganizationEventMail;
use App\Mail\Organizations\OrganizationInviteMail;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\OrganizationAuditLog;
use App\Models\OrganizationInvite;
use App\Models\OrganizationJoinRequest;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Auth\AdminUserManagementService;
use App\Services\Auth\AuthCodeService;
use App\Services\Notifications\TelegramBotApiClient;
use App\Services\Organizations\InviteService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationQuoteService;
use App\Services\Organizations\OrganizationService;
use App\Services\Organizations\SeatService;
use App\Services\Profile\AccountDeletionService;
use App\Support\RecentAuthentication;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(now()->setDate(2026, 12, 29)->setTime(10, 0));
    app(PlansSeeder::class)->run();
    config()->set('organizations.enabled', true);
    Queue::fake();
    Mail::fake();
});

function joiningApiHeaders(): array
{
    return ['User-Agent' => 'Pest Test Browser', 'X-Requested-With' => 'XMLHttpRequest', 'Origin' => config('app.url'), 'Referer' => config('app.url').'/uz/dashboard'];
}

/**
 * @return array{0: User, 1: Organization, 2: OrganizationSubscription}
 */
function joiningSchool(int $seats = 6, array $attributes = []): array
{
    $owner = User::factory()->create();
    $school = OrganizationTestSupport::organization($owner, ['join_code' => strtoupper(Illuminate\Support\Str::random(8)), ...$attributes]);

    return [$owner, $school, OrganizationTestSupport::licence($school, $seats)];
}

function invitationFor(Organization $school, User $actor, string $email, OrganizationRole $role = OrganizationRole::Teacher): array
{
    return app(InviteService::class)->issue($school, [$email], $role, $actor)[0];
}

function askToJoin($test, User $teacher, Organization $school)
{
    return $test->actingAs($teacher)->from('/uz/dashboard')->post('/uz/organizations/join', ['join_code' => $school->join_code]);
}

function decide($test, User $head, OrganizationJoinRequest $request, array $data)
{
    return $test->actingAs($head)->from('/uz/dashboard/organization/members')
        ->post('/uz/dashboard/organization/join-requests/'.$request->id.'/decide', $data);
}

function sentTo(User $user, string $key): int
{
    return Notification::query()
        ->where('message_key', 'organization.notifications.'.$key)
        ->whereHas('recipients', fn ($recipients) => $recipients->where('user_id', $user->id))
        ->count();
}

function recentLogin(): array
{
    return [RecentAuthentication::SESSION_KEY => now()->timestamp];
}

it('opens the school where the person works before an unpaid one of their own', function (): void {
    [, $school] = joiningSchool();
    $teacher = User::factory()->create();
    OrganizationTestSupport::organization($teacher);
    app(SeatService::class)->activate(OrganizationTestSupport::member($school, $teacher));

    expect(OrganizationMember::query()->forConsole($teacher->id)->first()->organization_id)->toBe($school->id)
        ->and($this->actingAs($teacher)->get('/uz/dashboard/organization')->assertOk()->viewData('organization')->id)->toBe($school->id);
});

it('acts in the school the form names and refuses a page that names none when there are two', function (): void {
    [$owner, $first] = joiningSchool();
    $second = OrganizationTestSupport::organization($owner);
    OrganizationTestSupport::licence($second, 3);
    [$stranger, $foreign] = joiningSchool();

    $send = fn (array $extra) => $this->actingAs($owner)->from('/uz/dashboard/organization/members')
        ->post('/uz/dashboard/organization/invites', ['emails' => ['new@school.test'], ...$extra]);

    $send([])->assertSessionHasErrors('seats');
    $send(['organization' => $foreign->uuid])->assertForbidden();
    $send(['organization' => 'no-such-school'])->assertNotFound();
    $send(['organization' => ['x']])->assertNotFound();
    $this->withSession(recentLogin())->actingAs($owner)->post('/uz/dashboard/organization/join-code/rotate', ['organization' => $foreign->uuid])->assertForbidden();
    expect(OrganizationInvite::query()->count())->toBe(0)
        ->and($foreign->fresh()->join_code)->toBe($foreign->join_code);

    $send(['organization' => $second->uuid])->assertSessionHasNoErrors();
    expect(OrganizationInvite::query()->sole()->organization_id)->toBe($second->id);

    $join = OrganizationJoinRequest::query()->create(['organization_id' => $first->id, 'user_id' => $stranger->id, 'status' => 'pending']);
    decide($this, $owner, $join, ['decision' => 'approve', 'organization' => $second->uuid])->assertNotFound();
    $this->actingAs($owner)->delete('/uz/dashboard/organization/invites/'.OrganizationInvite::query()->sole()->id, ['organization' => $first->uuid])->assertNotFound();
    expect($join->refresh()->status)->toBe('pending')->and(OrganizationInvite::query()->sole()->status)->toBe('pending');
});

it('lets a page that names no school act when the person manages exactly one', function (): void {
    [$owner, $school] = joiningSchool();
    [, $workplace] = joiningSchool();
    OrganizationTestSupport::member($workplace, $owner);

    $this->actingAs($owner)->post('/uz/dashboard/organization/invites', ['emails' => ['new@school.test']])->assertSessionHasNoErrors();
    expect(OrganizationInvite::query()->sole()->organization_id)->toBe($school->id);

    $code = $school->join_code;
    $this->withSession(recentLogin())->actingAs($owner)->post('/uz/dashboard/organization/join-code/rotate')->assertRedirect();
    expect($school->refresh()->join_code)->not->toBe($code);
});

it('names the school in every form of the console', function (): void {
    [$owner, $school] = joiningSchool();
    invitationFor($school, $owner, 'open@school.test');
    OrganizationJoinRequest::query()->create(['organization_id' => $school->id, 'user_id' => User::factory()->create()->id, 'status' => 'pending']);
    $field = '<input type="hidden" name="organization" value="'.$school->uuid.'"';

    $members = $this->actingAs($owner)->get('/uz/dashboard/organization/members')->assertOk()->getContent();
    $overview = $this->actingAs($owner)->get('/uz/dashboard/organization')->assertOk()->getContent();

    expect(substr_count($members, $field))->toBe(4)->and(substr_count($overview, $field))->toBe(1);
});

it('leaves only the membership the page names, and guesses none when there are two', function (): void {
    [, $first] = joiningSchool();
    [, $second] = joiningSchool();
    $teacher = User::factory()->create();
    $seat = app(SeatService::class)->activate(OrganizationTestSupport::member($first, $teacher));
    OrganizationTestSupport::member($second, $teacher);

    $this->withSession(recentLogin())->actingAs($teacher)->post('/uz/organizations/leave')->assertNotFound();
    expect($seat->refresh()->hasLiveSeat())->toBeTrue();

    $this->withSession(recentLogin())->actingAs($teacher)->post('/uz/organizations/leave', ['member' => $seat->id])->assertSessionHasNoErrors();
    expect($seat->refresh()->seat_released_reason)->toBe('member_left');
});

it('always asks the head, whatever the school row says', function (): void {
    [$owner, $school] = joiningSchool(6, ['join_requires_approval' => false]);
    $teacher = User::factory()->create();

    askToJoin($this, $teacher, $school)->assertSessionHas('status', __('organization.flash.join_request_sent', [], 'uz'));

    expect($school->members()->where('user_id', $teacher->id)->exists())->toBeFalse()
        ->and($school->joinRequests()->sole()->status)->toBe('pending')
        ->and(sentTo($owner, 'join_request'))->toBe(1);
});

it('changes nothing and sends nothing on a second press while the request is open', function (): void {
    [$owner, $school] = joiningSchool();
    $teacher = User::factory()->create();
    askToJoin($this, $teacher, $school);
    $before = $school->joinRequests()->sole()->getAttributes();
    $this->travel(2)->minutes();

    askToJoin($this, $teacher, $school)->assertSessionHasNoErrors();

    expect($school->joinRequests()->sole()->getAttributes())->toBe($before)->and(sentTo($owner, 'join_request'))->toBe(1);
});

it('lets the same person ask the same school again a day after a refusal, and a new code does not shorten it', function (): void {
    [$owner, $school] = joiningSchool();
    $teacher = User::factory()->create();
    askToJoin($this, $teacher, $school);
    decide($this, $owner, $school->joinRequests()->sole(), ['decision' => 'refuse'])->assertSessionHasNoErrors();

    app(OrganizationService::class)->rotateJoinCode($school->refresh());
    $this->travel(23)->hours();
    askToJoin($this, $teacher, $school->refresh())->assertSessionHasErrors('join_code');
    expect($school->joinRequests()->sole()->status)->toBe('rejected')->and(sentTo($owner, 'join_request'))->toBe(1);

    [, $other] = joiningSchool();
    askToJoin($this, $teacher, $other)->assertSessionHasNoErrors();

    $this->travel(61)->minutes();
    askToJoin($this, $teacher, $school)->assertSessionHasNoErrors();
    expect($school->joinRequests()->sole()->status)->toBe('pending')->and(sentTo($owner, 'join_request'))->toBe(2);
});

it('takes only approve or refuse as a decision, and the old word of an open page', function (): void {
    [$owner, $school] = joiningSchool();
    $teacher = User::factory()->create();
    askToJoin($this, $teacher, $school);
    $request = $school->joinRequests()->sole();

    foreach ([[], ['decision' => ''], ['decision' => 'yes'], ['decision' => 'APPROVE'], ['decision' => ['approve']]] as $data) {
        decide($this, $owner, $request, $data)->assertSessionHasErrors('decision');
        expect($request->refresh()->status)->toBe('pending');
    }

    decide($this, $owner, $request, ['decision' => 'reject'])->assertSessionHasNoErrors();
    expect($request->refresh()->status)->toBe('rejected');
});

it('does not decide a newer request with the button of an old page', function (string $decision): void {
    [$owner, $school] = joiningSchool();
    $teacher = User::factory()->create();
    askToJoin($this, $teacher, $school);
    $request = $school->joinRequests()->sole();
    $old = $request->updated_at->getTimestamp();
    decide($this, $owner, $request, ['decision' => 'refuse', 'version' => $old])->assertSessionHasNoErrors();
    $this->travel(25)->hours();
    askToJoin($this, $teacher, $school);

    decide($this, $owner, $request, ['decision' => $decision, 'version' => $old])->assertSessionHasErrors('decision');
    decide($this, $owner, $request, ['decision' => $decision])->assertSessionHasErrors('decision');
    expect($request->refresh()->status)->toBe('pending');

    decide($this, $owner, $request, ['decision' => $decision, 'version' => $request->updated_at->getTimestamp()])->assertSessionHasNoErrors();
    expect($request->refresh()->status)->not->toBe('pending');
})->with(['approve', 'refuse']);

it('closes the open request without a letter when the person joins by invitation', function (): void {
    [$owner, $school, $licence] = joiningSchool();
    $teacher = User::factory()->create();
    askToJoin($this, $teacher, $school);
    $entry = invitationFor($school, $owner, $teacher->email);

    $this->actingAs($teacher)->post('/uz/organizations/join/'.$entry['token'])->assertSessionHasNoErrors();

    expect($licence->refresh()->seats_used)->toBe(1)
        ->and($school->joinRequests()->sole()->status)->toBe('withdrawn')
        ->and(sentTo($teacher, 'join_refused'))->toBe(0)
        ->and(sentTo($teacher, 'seat_activated'))->toBe(1);
});

it('tells the person whose request is refused, on the site and by mail', function (): void {
    [$owner, $school] = joiningSchool();
    $teacher = User::factory()->create();
    askToJoin($this, $teacher, $school);

    decide($this, $owner, $school->joinRequests()->sole(), ['decision' => 'refuse']);

    $note = Notification::query()->where('message_key', 'organization.notifications.join_refused')->sole();
    expect(sentTo($teacher, 'join_refused'))->toBe(1)
        ->and(__('organization.notifications.join_refused_title', [], 'uz'))->toBe("Qo'shilish so'rovi tasdiqlanmadi")
        ->and(__('organization.notifications.join_refused', ['organization' => 'X'], 'uz'))->toContain("X so'rovingizni tasdiqlamadi. Tarifingiz o'zgarmadi.")
        ->and($note->message)->toContain($school->name);
    Mail::assertQueued(OrganizationEventMail::class, fn (OrganizationEventMail $mail): bool => $mail->eventKey === 'join_refused' && $mail->hasTo($teacher->email));
});

it('says when a waiting seat opens and says active once on that day', function (): void {
    [$owner, $school] = joiningSchool();
    $teacher = User::factory()->create();
    Subscription::query()->create([
        'user_id' => $teacher->id, 'plan_id' => Plan::query()->where('code', 'vip')->value('id'),
        'status' => SubscriptionStatus::Active->value, 'source' => 'payment',
        'current_period_starts_at' => now()->subDays(10), 'current_period_ends_at' => now()->addDays(20),
        'starts_at' => now()->subDays(10), 'ends_at' => now()->addDays(20),
    ]);
    askToJoin($this, $teacher, $school);
    decide($this, $owner, $school->joinRequests()->sole(), ['decision' => 'approve'])->assertSessionHasNoErrors();

    $note = Notification::query()->where('message_key', 'organization.notifications.seat_reserved')->sole();
    expect(sentTo($teacher, 'seat_reserved'))->toBe(1)
        ->and(sentTo($teacher, 'seat_activated'))->toBe(0)
        ->and($note->params['date'])->toBe(now()->addDays(20)->format('d.m.Y'))
        ->and(__('organization.notifications.seat_reserved_title', [], 'uz'))->toBe("O'rningiz band qilindi")
        ->and(__('organization.notifications.seat_reserved', ['date' => '18.01.2027'], 'uz'))
        ->toContain("Shaxsiy tarifingiz 18.01.2027 da tugagach, maktab o'rni o'zi ochiladi.");

    $this->travel(21)->days();
    app(SeatService::class)->promoteExpiredReservations();
    app(SeatService::class)->promoteExpiredReservations();
    expect(sentTo($teacher, 'seat_activated'))->toBe(1)->and(sentTo($teacher, 'seat_reserved'))->toBe(1);
});

it('gives the end of a term, a refund and a removal each their own words', function (string $reason, string $key): void {
    [, $school] = joiningSchool();
    $teacher = User::factory()->create();
    $member = app(SeatService::class)->activate(OrganizationTestSupport::member($school, $teacher));

    app(SeatService::class)->release($member, $reason);

    foreach (['licence_ended', 'licence_refunded', 'seat_removed'] as $candidate) {
        expect(sentTo($teacher, $candidate))->toBe($candidate === $key ? 1 : 0);
    }
    Mail::assertQueued(OrganizationEventMail::class, fn (OrganizationEventMail $mail): bool => $mail->eventKey === $key);
})->with([
    'end' => ['licence_expired', 'licence_ended'],
    'refund' => ['licence_reversed', 'licence_refunded'],
    'removal' => ['admin_removed', 'seat_removed'],
]);

it('uses the words of the specification for the end of a licence', function (): void {
    expect(__('organization.notifications.licence_ended_title', [], 'uz'))->toBe('Maktab litsenziyasi tugadi')
        ->and(__('organization.notifications.licence_ended', ['organization' => '12-maktab'], 'uz'))
        ->toContain("12-maktab litsenziyasi tugagani uchun o'rningiz yopildi. O'yinlaringiz saqlanadi.");
});

it('keeps the line breaks of the text in the mail and still escapes it', function (): void {
    $html = (new OrganizationEventMail(User::factory()->create(), 'seat_removed', [
        'name' => '<b>Aziza</b>', 'actor' => 'Head', 'organization' => 'School', 'thanks' => 'Thanks',
    ], '/dashboard'))->render();

    expect($html)->toContain('&lt;b&gt;Aziza&lt;/b&gt;<br />')->not->toContain('<b>Aziza</b>');
});

it('withdraws the promotion invitation when the person is removed or leaves', function (string $reason): void {
    [$owner, $school] = joiningSchool();
    $teacher = User::factory()->create();
    $member = app(SeatService::class)->activate(OrganizationTestSupport::member($school, $teacher));
    $entry = invitationFor($school, $owner, $teacher->email, OrganizationRole::Admin);
    $other = invitationFor($school, $owner, 'other@school.test');

    app(SeatService::class)->release($member, $reason);

    expect($entry['invite']->refresh()->status)->toBe('revoked')->and($other['invite']->refresh()->status)->toBe('pending');
    $this->actingAs($teacher)->post('/uz/organizations/join/'.$entry['token'])->assertNotFound();
})->with(['admin_removed', 'member_left']);

it('withdraws what an administrator promised once the right to promise is gone', function (string $act): void {
    [$owner, $school] = joiningSchool();
    $admin = User::factory()->create();
    $member = app(SeatService::class)->activate(OrganizationTestSupport::member($school, $admin, ['role' => 'admin']));
    $byAdmin = invitationFor($school, $admin, 'a@school.test');
    $byOwner = invitationFor($school, $owner, 'b@school.test');

    match ($act) {
        'demoted' => $this->withSession(recentLogin())->actingAs($owner)
            ->patch('/uz/dashboard/organization/members/'.$member->id, ['role' => 'teacher'])->assertSessionHasNoErrors(),
        'demoted by api' => $this->withSession(recentLogin())->actingAs($owner)
            ->patchJson('/api/v1/organizations/'.$school->uuid.'/members/'.$member->id, ['role' => 'teacher'], joiningApiHeaders())->assertOk(),
        'removed' => $this->withSession(recentLogin())->actingAs($owner)
            ->delete('/uz/dashboard/organization/members/'.$member->id)->assertSessionHasNoErrors(),
        'left' => $this->withSession(recentLogin())->actingAs($admin)
            ->post('/uz/organizations/leave', ['member' => $member->id])->assertSessionHasNoErrors(),
        'account deleted' => app(AccountDeletionService::class)->delete($admin),
    };

    expect($byAdmin['invite']->refresh()->status)->toBe('revoked')->and($byOwner['invite']->refresh()->status)->toBe('pending');
})->with(['demoted', 'demoted by api', 'removed', 'left', 'account deleted']);

it('checks anew on acceptance that the side of the inviter may still give the role', function (OrganizationRole $role): void {
    [, $school] = joiningSchool();
    $former = User::factory()->create();
    OrganizationTestSupport::member($school, $former, ['role' => $role === OrganizationRole::Admin ? 'admin' : 'teacher']);
    $teacher = User::factory()->create();
    $entry = invitationFor($school, $former, $teacher->email, $role);

    $this->actingAs($teacher)->get('/uz/organizations/join/'.$entry['token'])->assertNotFound();
    $this->actingAs($teacher)->post('/uz/organizations/join/'.$entry['token'])->assertNotFound();
    expect($school->members()->where('user_id', $teacher->id)->exists())->toBeFalse();
})->with([OrganizationRole::Teacher, OrganizationRole::Admin]);

it('withdraws the administrator invitations when the school gets a new owner and records the change once', function (): void {
    [$owner, $school] = joiningSchool();
    $admin = invitationFor($school, $owner, 'a@school.test', OrganizationRole::Admin);
    $teacher = invitationFor($school, $owner, 'b@school.test');
    $next = User::factory()->create();
    $school->forceFill(['owner_user_id' => $next->id])->save();

    app(OrganizationService::class)->syncOwnerMembership($school, $owner->id);

    expect($admin['invite']->refresh()->status)->toBe('revoked')
        ->and($teacher['invite']->refresh()->status)->toBe('pending')
        ->and($school->members()->where('user_id', $owner->id)->sole()->role)->toBe(OrganizationRole::Admin)
        ->and($school->members()->where('user_id', $next->id)->sole()->role)->toBe(OrganizationRole::Owner)
        ->and(OrganizationAuditLog::query()->where('action', 'organization.owner_transferred')->count())->toBe(1);
});

it('withdraws the invitations of an address its owner gives up', function (): void {
    [$owner, $school] = joiningSchool();
    $teacher = User::factory()->create(['email' => 'old@school.test', 'email_verified_at' => now()->subDays(90)]);
    $entry = invitationFor($school, $owner, 'old@school.test');
    $other = invitationFor($school, $owner, 'other@school.test');
    $this->partialMock(AuthCodeService::class, fn ($mock) => $mock->shouldReceive('consume')->once()->andReturnTrue());

    $this->actingAs($teacher)
        ->withSession([...recentLogin(), 'profile.email_change' => ['email' => 'new@school.test', 'expires_at' => now()->addMinutes(10)->timestamp]])
        ->postJson(route('api.me.profile.email-change.verify'), ['code' => '123456'], joiningApiHeaders())->assertOk();

    expect($teacher->refresh()->email)->toBe('new@school.test')
        ->and($entry['invite']->refresh()->status)->toBe('revoked')
        ->and($other['invite']->refresh()->status)->toBe('pending');
});

it('withdraws the invitations of an address the staff replace, and leaves an unproven one alone', function (bool $verified, string $left): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    [$owner, $school] = joiningSchool();
    $staff = User::factory()->create();
    $staff->assignRole(config('admin.roles.superadmin'));
    $teacher = User::factory()->create(['email' => 'old@school.test', 'email_verified_at' => $verified ? now() : null]);
    $entry = invitationFor($school, $owner, 'old@school.test');

    app(AdminUserManagementService::class)->updateAccountDetails($staff, $teacher, ['email' => 'new@school.test']);

    expect($teacher->refresh()->email)->toBe('new@school.test')
        ->and($entry['invite']->refresh()->status)->toBe($left);
})->with([[true, 'revoked'], [false, 'pending']]);

it('withdraws the invitations of a deleted account in every school', function (): void {
    [$owner, $school] = joiningSchool();
    $teacher = User::factory()->create();
    $entry = invitationFor($school, $owner, $teacher->email);

    app(AccountDeletionService::class)->delete($teacher);

    expect($entry['invite']->refresh()->status)->toBe('revoked');
});

it('withdraws the other invitations of a deleted account when one fails and names its school only', function (): void {
    $teacher = User::factory()->create();
    [$stuck, $next, $last] = collect(range(1, 3))->map(function () use ($teacher): OrganizationInvite {
        [$owner, $school] = joiningSchool();

        return invitationFor($school, $owner, $teacher->email)['invite'];
    })->all();
    OrganizationInvite::saving(function (OrganizationInvite $invite) use ($stuck, $teacher): void {
        throw_if($invite->is($stuck), new RuntimeException($teacher->email));
    });
    $logged = Log::spy();

    app(AccountDeletionService::class)->delete($teacher);

    expect(User::query()->whereKey($teacher->id)->exists())->toBeFalse()
        ->and($stuck->refresh()->status)->toBe('pending')
        ->and($next->refresh()->status)->toBe('revoked')
        ->and($last->refresh()->status)->toBe('revoked');
    $logged->shouldHaveReceived('warning')->with('profile.account_close_invite_withdrawal_failed', [
        'organization_ids' => [$stuck->organization_id],
        'exception' => RuntimeException::class,
    ])->once();
});

it('does not bring back a person who was removed, left or closed the account after the end', function (string $act): void {
    [$owner, $school, $licence] = joiningSchool();
    $teacher = User::factory()->create();
    $member = app(SeatService::class)->activate(OrganizationTestSupport::member($school, $teacher));
    $stays = app(SeatService::class)->activate(OrganizationTestSupport::member($school));
    $this->travel(370)->days();
    $licences = app(OrganizationLicenceService::class);
    $licences->expire($licence);

    match ($act) {
        'removed on the page' => $this->withSession(recentLogin())->actingAs($owner)
            ->delete('/uz/dashboard/organization/members/'.$member->id)->assertSessionHasNoErrors(),
        'removed by api' => $this->withSession(recentLogin())->actingAs($owner)
            ->deleteJson('/api/v1/organizations/'.$school->uuid.'/members/'.$member->id, [], joiningApiHeaders())->assertOk(),
        'left' => $this->withSession(recentLogin())->actingAs($teacher)
            ->post('/uz/organizations/leave', ['member' => $member->id])->assertSessionHasNoErrors(),
        'deleted' => app(AccountDeletionService::class)->delete($teacher),
    };

    $licences->activate($licence->fresh(), app(OrganizationQuoteService::class)->quote(OrganizationTestSupport::teamPlan(), 6));

    expect($member->refresh()->hasLiveSeat())->toBeFalse()
        ->and($member->seat_released_reason)->toBe(str_starts_with($act, 'removed') ? 'admin_removed' : 'member_left')
        ->and($stays->refresh()->hasLiveSeat())->toBeTrue();
})->with(['removed on the page', 'removed by api', 'left', 'deleted']);

it('offers the removal of a teacher whose seat ended with the licence', function (): void {
    [$owner, $school] = joiningSchool();
    $member = OrganizationTestSupport::member($school, null, ['seat_released_reason' => 'licence_expired', 'seat_released_at' => now()]);

    $html = html_entity_decode($this->actingAs($owner)->get('/uz/dashboard/organization/members')->assertOk()->getContent(), ENT_QUOTES);
    expect(str_contains(str_replace('\\/', '/', $html), 'openRemove(\'/uz/dashboard/organization/members/'.$member->id."'"))->toBeTrue();
});

it('renews for the others when a person cannot come back, and writes down who and why', function (): void {
    [$owner, $school, $licence] = joiningSchool(3);
    $licence->forceFill(['status' => 'expired', 'active_organization_id' => null, 'current_period_ends_at' => now()->subDay()])->save();
    $ended = fn (User $user, int $hours): OrganizationMember => OrganizationTestSupport::member($school, $user, [
        'seat_released_reason' => 'licence_expired', 'seat_released_at' => now()->subHours($hours),
    ]);
    $gone = User::factory()->create();
    $lost = $ended($gone, 50);
    $gone->delete();
    $elsewhere = User::factory()->create();
    [, $other] = joiningSchool();
    app(SeatService::class)->activate(OrganizationTestSupport::member($other, $elsewhere));
    $taken = $ended($elsewhere, 40);
    $late = $ended(User::factory()->create(), 10);
    $early = $ended(User::factory()->create(), 30);
    $middle = $ended(User::factory()->create(), 20);
    $head = $school->members()->where('user_id', $owner->id)->sole();
    $head->forceFill(['seat_released_reason' => 'licence_expired', 'seat_released_at' => now()->subHour()])->save();

    app(OrganizationLicenceService::class)->activate($licence, app(OrganizationQuoteService::class)->quote(OrganizationTestSupport::teamPlan(), 3));

    expect($licence->refresh()->isUsable())->toBeTrue()
        ->and($licence->seats_used)->toBe(3)
        ->and($head->refresh()->hasLiveSeat())->toBeTrue()
        ->and($early->refresh()->hasLiveSeat())->toBeTrue()
        ->and($middle->refresh()->hasLiveSeat())->toBeTrue()
        ->and($late->refresh()->hasLiveSeat())->toBeFalse();

    $reasons = OrganizationAuditLog::query()->where('action', 'seat.restore_skipped')->get()
        ->mapWithKeys(fn (OrganizationAuditLog $row): array => [$row->context['member_id'] => $row->context['reason']])->all();
    expect($reasons)->toEqual([$lost->id => 'account_missing', $taken->id => 'already_seated', $late->id => 'no_free_seat']);
});

it('gives the one place to the owner though their seat ended last', function (): void {
    [$owner, $school, $licence] = joiningSchool(1);
    $teacher = OrganizationTestSupport::member($school, null, ['seat_released_reason' => 'licence_expired', 'seat_released_at' => now()->subHours(9)]);
    $head = $school->members()->where('user_id', $owner->id)->sole();
    $head->forceFill(['seat_released_reason' => 'licence_expired', 'seat_released_at' => now()->subHour()])->save();

    app(OrganizationLicenceService::class)->restoreExpiredSeats($licence);

    expect($head->refresh()->hasLiveSeat())->toBeTrue()->and($teacher->refresh()->hasLiveSeat())->toBeFalse();
});

it('goes on with the next person after an unexpected failure', function (): void {
    [, $school, $licence] = joiningSchool(4);
    $rows = collect([3, 2])->map(fn (int $hours): OrganizationMember => OrganizationTestSupport::member($school, null, [
        'seat_released_reason' => 'licence_expired', 'seat_released_at' => now()->subHours($hours),
    ]));
    OrganizationMember::updating(function (OrganizationMember $member) use ($rows): void {
        throw_if($member->id === $rows[0]->id, new RuntimeException('broken row'));
    });

    expect(app(OrganizationLicenceService::class)->restoreExpiredSeats($licence))->toBe(1)
        ->and($rows[0]->refresh()->hasLiveSeat())->toBeFalse()
        ->and($rows[1]->refresh()->hasLiveSeat())->toBeTrue()
        ->and(OrganizationAuditLog::query()->where('action', 'seat.restore_skipped')->sole()->context)
        ->toBe(['member_id' => $rows[0]->id, 'reason' => 'failed']);
});

it('counts wrong and dead codes for the address and never a valid one', function (): void {
    [, $school] = joiningSchool();
    [, $dead] = joiningSchool(6, ['join_code_expires_at' => now()->subDay()]);

    foreach (range(1, 7) as $try) {
        askToJoin($this, User::factory()->create(), $school)->assertSessionHasNoErrors();
    }
    foreach (['WRONG234', $dead->join_code, 'WRONG235', 'WRONG236', 'WRONG237'] as $code) {
        $this->actingAs(User::factory()->create())->from('/uz/dashboard')->post('/uz/organizations/join', ['join_code' => $code])
            ->assertSessionHasErrors('join_code');
    }

    $refused = trans_choice('organization.errors.join_too_many_attempts', 1, [], 'uz');
    $this->actingAs(User::factory()->create())->from('/uz/dashboard')->post('/uz/organizations/join', ['join_code' => 'WRONG238'])
        ->assertRedirect('/uz/dashboard')
        ->assertSessionHasErrors(['join_code' => $refused]);
    $this->get('/uz/dashboard')->assertOk()->assertSee($refused);

    foreach (['', '/'.str_repeat('x', 48)] as $path) {
        $this->actingAs(User::factory()->create())->postJson('/uz/organizations/join'.$path, ['join_code' => 'WRONG238'])
            ->assertStatus(429)
            ->assertHeader('Retry-After', 60)
            ->assertJsonPath('code', 'too_many_attempts');
    }

    $limited = $this->actingAs(User::factory()->create())->post('/uz/organizations/join/'.str_repeat('x', 48));
    $limited->assertNotFound()->assertSee('<html', false);
    expect($limited->headers->has('Retry-After'))->toBeFalse();
    askToJoin($this, User::factory()->create(), $school)->assertSessionHasNoErrors();
    $this->travel(61)->seconds();
    $this->actingAs(User::factory()->create())->post('/uz/organizations/join/'.str_repeat('x', 48))->assertNotFound();
});

it('counts dead invitations of a browser towards the same limit', function (): void {
    foreach (range(1, 5) as $try) {
        $this->actingAs(User::factory()->create())->post('/uz/organizations/join/'.str_repeat('x', 48))->assertNotFound();
    }

    $this->actingAs(User::factory()->create())->from('/uz/dashboard')->post('/uz/organizations/join', ['join_code' => 'WRONG234'])
        ->assertSessionHasErrors(['join_code' => trans_choice('organization.errors.join_too_many_attempts', 1, [], 'uz')]);
});

it('says one minute in the words of the language, for a wrong code and a dead one alike', function (string $locale, string $refused): void {
    [, $dead] = joiningSchool(6, ['join_code_expires_at' => now()->subDay()]);
    $try = fn (string $code) => $this->actingAs(User::factory()->create())->from('/'.$locale.'/dashboard')
        ->post('/'.$locale.'/organizations/join', ['join_code' => $code]);

    foreach (range(1, 5) as $wrong) {
        $try('WRONG23'.$wrong)->assertSessionHasErrors('join_code');
    }

    $try('WRONG238')->assertSessionHasErrors(['join_code' => $refused]);
    $try($dead->join_code)->assertSessionHasErrors(['join_code' => $refused]);
})->with([
    'en' => ['en', 'Too many attempts. Please try again in 1 minute.'],
    'uz' => ['uz', "Juda ko'p urinish bo'ldi. 1 daqiqadan keyin qayta urinib ko'ring."],
    'ru' => ['ru', 'Слишком много попыток. Повторите через 1 минуту.'],
    'de' => ['de', 'Zu viele Versuche. Bitte versuchen Sie es in 1 Minute erneut.'],
    'es' => ['es', 'Demasiados intentos. Vuelva a intentarlo en 1 minuto.'],
]);

it('counts longer waits in the plural of the language', function (string $locale, int $minutes, string $words): void {
    expect(trans_choice('organization.errors.join_too_many_attempts', $minutes, [], $locale))->toContain(' '.$words);
})->with([
    ['en', 60, '60 minutes.'],
    ['uz', 60, '60 daqiqadan'],
    ['ru', 2, '2 минуты.'],
    ['ru', 21, '21 минуту.'],
    ['ru', 60, '60 минут.'],
    ['de', 60, '60 Minuten'],
    ['es', 60, '60 minutos.'],
]);

it('asks for one second at the very second the wrong codes are forgotten', function (): void {
    $this->travelTo(now()->setTime(10, 0, 0, 500_000));

    foreach (range(1, 5) as $try) {
        $this->actingAs(User::factory()->create())->postJson('/uz/organizations/join', ['join_code' => 'WRONG234']);
    }

    $this->travelTo(now()->setTime(10, 1, 0, 400_000));
    $this->actingAs(User::factory()->create())->postJson('/uz/organizations/join', ['join_code' => 'WRONG234'])
        ->assertStatus(429)
        ->assertHeader('Retry-After', 1);
    $this->actingAs(User::factory()->create())->from('/uz/dashboard')->post('/uz/organizations/join', ['join_code' => 'WRONG234'])
        ->assertSessionHasErrors(['join_code' => trans_choice('organization.errors.join_too_many_attempts', 1, [], 'uz')]);

    $this->travelTo(now()->setTime(10, 1, 0, 500_000));
    $this->actingAs(User::factory()->create())->from('/uz/dashboard')->post('/uz/organizations/join', ['join_code' => 'WRONG234'])
        ->assertSessionHasErrors(['join_code' => __('organization.errors.join_code_invalid', [], 'uz')]);
});

it('keeps one person to twenty tries an hour from any address', function (): void {
    [$head, $school] = joiningSchool();
    $teacher = User::factory()->create();

    foreach (range(1, 20) as $try) {
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.'.$try]);
        $this->actingAs($teacher)->from('/uz/dashboard')->post('/uz/organizations/join', ['join_code' => 'WRONG234'])
            ->assertSessionHasErrors(['join_code' => __('organization.errors.join_code_invalid', [], 'uz')]);
    }

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.1']);
    $refused = trans_choice('organization.errors.join_too_many_attempts', 60, [], 'uz');
    $invitation = invitationFor($school, $head, $teacher->email)['token'];

    foreach (['/uz/dashboard' => '/uz/organizations/join', '/uz/organizations/join/'.$invitation => '/uz/organizations/join/'.$invitation] as $page => $form) {
        $this->actingAs($teacher)->from($page)->post($form, ['join_code' => $school->join_code])
            ->assertRedirect($page)
            ->assertSessionHasErrors(['join_code' => $refused]);
        $this->get($page)->assertOk()->assertSee($refused);
    }

    $this->actingAs($teacher)->from('/uz/dashboard')->postJson('/uz/organizations/join', ['join_code' => $school->join_code])
        ->assertStatus(429)
        ->assertHeader('Retry-After', 3600)
        ->assertJsonPath('code', 'too_many_attempts');
    expect($school->members()->where('user_id', $teacher->id)->exists())->toBeFalse();
});

it('reads a closed school as no access everywhere', function (): void {
    [$owner, $school] = joiningSchool();
    $teacher = User::factory()->create();
    app(SeatService::class)->activate(OrganizationTestSupport::member($school, $teacher));
    $entry = invitationFor($school, $owner, 'new@school.test');
    $invited = User::factory()->create(['email' => 'new@school.test']);
    $school->forceFill(['status' => 'closed'])->save();
    $member = $school->members()->where('user_id', $teacher->id)->sole();
    $owner = $owner->fresh();

    expect($school->isClosed())->toBeTrue()
        ->and($school->isSuspended())->toBeTrue()
        ->and($owner->holdsOrganizationConsoleSeat())->toBeFalse()
        ->and($teacher->fresh()->holdsOrganizationConsoleSeat())->toBeFalse()
        ->and(OrganizationMember::query()->forConsole($owner->id)->exists())->toBeFalse()
        ->and($owner->can('view', $school))->toBeFalse()
        ->and($owner->can('manage', $school))->toBeFalse()
        ->and($owner->can('manageBilling', $school))->toBeFalse()
        ->and($owner->can('transferOwnership', $school))->toBeFalse()
        ->and($owner->can('manage', $member))->toBeFalse()
        ->and($owner->can('changeRole', $member))->toBeFalse()
        ->and($owner->can('delete', $member))->toBeFalse()
        ->and(app(AccountDeletionService::class)->ownsOrganization($owner->id))->toBeFalse();

    foreach (['', '/members', '/usage', '/usage/export', '/billing'] as $page) {
        $this->actingAs($owner)->get('/uz/dashboard/organization'.$page)->assertNotFound();
    }

    $this->actingAs($owner)->get('/uz/checkout/team')->assertOk()
        ->assertSee('id="org-name"', false)
        ->assertDontSee($school->name)
        ->assertDontSee(__('organization.errors.organization_closed', [], 'uz'));

    askToJoin($this, $invited, $school)->assertSessionHasErrors('join_code');
    $this->actingAs($invited)->get('/uz/organizations/join/'.$entry['token'])->assertNotFound();
    $this->actingAs($invited)->post('/uz/organizations/join/'.$entry['token'])->assertNotFound();
    $this->actingAs($owner)->postJson('/api/v1/organizations/'.$school->uuid.'/invites', ['emails' => ['x@school.test']], joiningApiHeaders())->assertForbidden();
    expect(fn () => app(SeatService::class)->activate(OrganizationTestSupport::member($school), ignoreCooldown: true))
        ->toThrow(App\Exceptions\Organizations\SeatConflictException::class);

    (new SendOrganizationInviteEmailJob($entry['invite']->id, $entry['token']))->handle(app(App\Services\Mail\EmailDomainGuard::class));
    Mail::assertNotSent(OrganizationInviteMail::class);

    $before = Notification::query()->count();
    app(App\Services\Organizations\OrganizationNotificationService::class)->licenceExpiring($owner, $school, 7);
    expect(Notification::query()->count())->toBe($before);

    $this->seed(RolesAndPermissionsSeeder::class);
    $staff = User::factory()->create();
    $staff->assignRole(config('admin.roles.superadmin'));
    $this->actingAs($staff->fresh(), 'admin');
    Filament::setCurrentPanel('admin');
    Livewire::test(ListOrganizations::class)
        ->assertActionHidden(TestAction::make('grantLicence')->table($school))
        ->assertActionHidden(TestAction::make('toggleSuspension')->table($school));
    Livewire::test(EditOrganization::class, ['record' => $school->getRouteKey()])->assertFormFieldHidden('status');

    app(AccountDeletionService::class)->delete($owner);
    expect(User::query()->whereKey($owner->id)->exists())->toBeFalse();
});

it('keeps the secret of an invitation out of the queue text and of JSON', function (): void {
    [$owner, $school] = joiningSchool();
    $entry = invitationFor($school, $owner, 'a@school.test');

    expect(new SendOrganizationInviteEmailJob($entry['invite']->id, $entry['token']))->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($entry['invite']->toJson())->not->toContain('token_hash')->not->toContain(hash('sha256', $entry['token']));
});

it('alerts the staff about an enquiry with its number and a link only', function (): void {
    config()->set('edugames.contact.telegram_chat_id', '-100200300');
    $lead = app(App\Services\Organizations\OrganizationLeadService::class)->capture([
        'organization_name' => 'Secret School', 'organization_type' => 'school', 'contact_name' => 'Aziza Rahimova',
        'contact_job_title' => 'Head', 'contact_email' => 'aziza@school.test', 'contact_phone' => '+998901112233',
        'teacher_count' => 20, 'consent' => true, 'region' => 'Tashkent', 'district' => 'Yunusobod',
        'region_label' => 'Tashkent', 'district_label' => 'Yunusobod',
    ]);
    Queue::assertPushed(SendOrganizationLeadAlertJob::class, 1);

    $sent = null;
    $client = Mockery::mock(TelegramBotApiClient::class);
    $client->shouldReceive('sendMessage')->once()->andReturnUsing(function (string $chat, string $text) use (&$sent): bool {
        $sent = [$chat, $text];

        return true;
    });
    (new SendOrganizationLeadAlertJob($lead->id))->handle($client);

    expect($sent[0])->toBe('-100200300')
        ->and($sent[1])->toContain('#'.$lead->id)->toContain('organization-leads/'.$lead->id)
        ->and($sent[1])->not->toContain('Aziza')->not->toContain('+998')->not->toContain('Secret School')->not->toContain('@');
});

it('has a sentence in five languages for every kind of action in the code', function (): void {
    $actions = [];
    foreach (Illuminate\Support\Facades\File::allFiles(app_path()) as $file) {
        $source = $file->getContents();
        if (! str_contains($source, 'OrganizationAudit')) {
            continue;
        }
        preg_match_all('/audit(?:Log)?s?->record\((.*?)\);/s', $source, $calls);
        preg_match_all("/const [A-Z_]*ACTION[A-Z_]* = '([a-z_]+\\.[a-z_]+)'/", $source, $constants);
        preg_match_all("/'((?:organization|licence|seat|member|invite|invoice|abuse)\\.[a-z_]+)'/", implode("\n", $calls[1]), $literals);
        $actions = [...$actions, ...$constants[1], ...$literals[1]];
    }
    $actions = array_unique([...$actions, 'organization.deleted']);

    expect($actions)->toContain('member.role_promoted')->toContain('member.role_revoked')->toContain('organization.owner_transferred')
        ->toContain('invoice.licence_activation_deferred')->toContain('seat.restore_skipped');

    foreach ($actions as $action) {
        foreach (['uz', 'en', 'ru', 'de', 'es'] as $locale) {
            $key = 'organization.audit.'.str_replace('.', '_', $action);
            expect(trans()->hasForLocale($key, $locale))->toBeTrue($action.' has no sentence in '.$locale);
        }
    }
});

it('records a change of role from the teachers page and its twin once', function (string $surface): void {
    [$owner, $school] = joiningSchool();
    $teacher = User::factory()->create();
    $member = app(SeatService::class)->activate(OrganizationTestSupport::member($school, $teacher));

    foreach (['admin', 'admin', 'teacher'] as $role) {
        $this->withSession(recentLogin())->actingAs($owner);
        $surface === 'page'
            ? $this->patch('/uz/dashboard/organization/members/'.$member->id, ['role' => $role])->assertSessionHasNoErrors()
            : $this->patchJson('/api/v1/organizations/'.$school->uuid.'/members/'.$member->id, ['role' => $role], joiningApiHeaders())->assertOk();
    }

    $rows = OrganizationAuditLog::query()->whereIn('action', ['member.role_promoted', 'member.role_revoked'])->orderBy('id')->get();
    expect($rows->pluck('action')->all())->toBe(['member.role_promoted', 'member.role_revoked'])
        ->and($rows->pluck('actor_user_id')->unique()->all())->toBe([$owner->id])
        ->and($rows->pluck('target_user_id')->unique()->all())->toBe([$teacher->id]);
})->with(['page', 'api']);
