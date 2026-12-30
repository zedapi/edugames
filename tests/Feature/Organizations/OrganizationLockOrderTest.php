<?php

use App\Enums\OrganizationRole;
use App\Enums\SeatStatus;
use App\Enums\SubscriptionStatus;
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
use App\Services\Organizations\InviteService;
use App\Services\Organizations\OrganizationService;
use App\Services\Organizations\SeatCapacityService;
use App\Services\Organizations\SeatService;
use App\Services\Profile\AccountDeletionService;
use App\Support\RecentAuthentication;
use Database\Seeders\PlansSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(now()->setDate(2026, 12, 29)->setTime(10, 0));
    app(PlansSeeder::class)->run();
    config()->set('organizations.enabled', true);
});

/**
 * SQLite compiles a row lock to the empty string, so every select is compiled a second time
 * with the MySQL grammar. A write takes the same exclusive lock and is recorded as one.
 */
final class SeatLockStatementRecorder extends SQLiteGrammar
{
    public const LOCK_PATTERN = '/\b(?:for update|lock in share mode)\b/i';

    /** @var array<int, array{type: string, table: string, sqlite: string, mysql: string, bindings: array<int, mixed>, locking: bool}> */
    public array $statements = [];

    public function compileSelect(QueryBuilder $query): string
    {
        $sqlite = parent::compileSelect($query);
        $mysql = (new MySqlGrammar($this->connection))->compileSelect($query);

        $this->record('select', $query, $sqlite, $mysql, preg_match(self::LOCK_PATTERN, $mysql) === 1);

        return $sqlite;
    }

    public function compileUpdate(QueryBuilder $query, array $values): string
    {
        $sql = parent::compileUpdate($query, $values);

        $this->record('update', $query, $sql, $sql, true);

        return $sql;
    }

    public function compileDelete(QueryBuilder $query): string
    {
        $sql = parent::compileDelete($query);

        $this->record('delete', $query, $sql, $sql, true);

        return $sql;
    }

    public function compileInsert(QueryBuilder $query, array $values): string
    {
        $sql = parent::compileInsert($query, $values);

        $this->record('insert', $query, $sql, $sql, true);

        return $sql;
    }

    private function record(string $type, QueryBuilder $query, string $sqlite, string $mysql, bool $locking): void
    {
        $this->statements[] = [
            'type' => $type,
            'table' => is_string($query->from) ? $query->from : '',
            'sqlite' => $sqlite,
            'mysql' => $mysql,
            'bindings' => $query->getBindings(),
            'locking' => $locking,
        ];
    }
}

const LOCK_ORDER = [
    'organizations' => 1,
    'organization_subscriptions' => 2,
    'organization_invites' => 3,
    'organization_join_requests' => 3,
    'organization_members' => 4,
    'users' => 5,
    'subscriptions' => 6,
];

/**
 * @return array<int, string> the tables in the order their first row lock is taken
 */
function firstLocks(Closure $act): array
{
    $connection = DB::connection();
    $grammar = $connection->getQueryGrammar();
    $recorder = new SeatLockStatementRecorder($connection);
    $connection->setQueryGrammar($recorder);

    try {
        $act();
    } finally {
        $connection->setQueryGrammar($grammar);
    }

    return collect($recorder->statements)
        ->filter(static fn (array $statement): bool => $statement['locking'] && isset(LOCK_ORDER[$statement['table']]))
        ->pluck('table')
        ->unique()
        ->values()
        ->all();
}

/**
 * @return array{school: Organization, licence: OrganizationSubscription, owner: User, teacher: User, member: OrganizationMember}
 */
function lockScene(string $state = 'seated', string $role = 'teacher'): array
{
    $owner = User::factory()->create();
    $school = OrganizationTestSupport::organization($owner, ['join_code' => 'ABCD2345']);
    $licence = OrganizationTestSupport::licence($school, 6);
    $teacher = User::factory()->create();
    $member = OrganizationTestSupport::member($school, $teacher, ['role' => $role]);

    if ($state === 'waiting') {
        Subscription::query()->create([
            'user_id' => $teacher->id, 'plan_id' => Plan::query()->where('code', 'vip')->value('id'),
            'status' => SubscriptionStatus::Active->value, 'source' => 'payment',
            'current_period_starts_at' => now()->subDays(10), 'current_period_ends_at' => now()->addDays(20),
            'starts_at' => now()->subDays(10), 'ends_at' => now()->addDays(20),
        ]);
    }

    if ($state !== 'seatless') {
        $member = app(SeatService::class)->activate($member);
    }

    match ($state) {
        'suspended' => $member = app(SeatService::class)->suspend($member),
        'ended' => $member = app(SeatService::class)->release($member, OrganizationMember::RELEASE_LICENCE_EXPIRED),
        default => null,
    };

    return ['school' => $school, 'licence' => $licence->refresh(), 'owner' => $owner, 'teacher' => $teacher, 'member' => $member];
}

function openRequestOf(array $scene): OrganizationJoinRequest
{
    return OrganizationJoinRequest::query()->create([
        'organization_id' => $scene['school']->id, 'user_id' => $scene['teacher']->id, 'status' => 'pending',
    ]);
}

function openInviteTo(array $scene, string $email, OrganizationRole $role = OrganizationRole::Teacher): OrganizationInvite
{
    return app(InviteService::class)->issue($scene['school'], [$email], $role, $scene['owner'])[0]['invite'];
}

function lockAct(string $name): Closure
{
    $seats = app(SeatService::class);
    $invites = app(InviteService::class);
    $schools = app(OrganizationService::class);

    return match ($name) {
        'send invitations' => (function () use ($invites): Closure {
            $s = lockScene();
            openInviteTo($s, 'a@school.test');

            return fn () => $invites->issueWithinSeats($s['school'], $s['licence'], ['a@school.test', 'b@school.test'], OrganizationRole::Teacher, $s['owner']);
        })(),
        'withdraw an invitation' => (function () use ($invites): Closure {
            $s = lockScene();
            $invite = openInviteTo($s, 'a@school.test');

            return fn () => $invites->revoke($invite, $s['owner']);
        })(),
        'withdraw the invitations of an address' => (function () use ($invites): Closure {
            $s = lockScene();
            openInviteTo($s, 'a@school.test');

            return fn () => $invites->withdrawAddress('a@school.test');
        })(),
        'accept an invitation' => (function () use ($seats): Closure {
            $s = lockScene('seatless');
            openRequestOf($s);
            $invite = openInviteTo($s, $s['teacher']->email, OrganizationRole::Admin);

            return fn () => $seats->acceptInvite($invite, $s['teacher']);
        })(),
        'ask to join' => (function () use ($schools): Closure {
            $s = lockScene();
            $stranger = User::factory()->create();

            return fn () => $schools->requestToJoin($s['school'], $stranger);
        })(),
        'approve a request' => (function () use ($schools): Closure {
            $s = lockScene('seatless');
            openInviteTo($s, $s['teacher']->email);
            $request = openRequestOf($s);

            return fn () => $schools->decideJoinRequest($request, $s['owner'], true, null);
        })(),
        'refuse a request' => (function () use ($schools): Closure {
            $s = lockScene('seatless');
            $request = openRequestOf($s);

            return fn () => $schools->decideJoinRequest($request, $s['owner'], false, null);
        })(),
        'give a seat back' => (function () use ($seats): Closure {
            $s = lockScene('seatless');

            return fn () => $seats->change($s['member'], $s['owner'], null, 'resume');
        })(),
        'suspend' => (function () use ($seats): Closure {
            $s = lockScene();

            return fn () => $seats->change($s['member'], $s['owner'], null, 'suspend');
        })(),
        'resume' => (function () use ($seats): Closure {
            $s = lockScene('suspended');

            return fn () => $seats->change($s['member'], $s['owner'], null, 'resume');
        })(),
        'lower a role' => (function () use ($seats): Closure {
            $s = lockScene('seated', 'admin');
            openInviteTo($s, $s['teacher']->email, OrganizationRole::Admin);

            return fn () => $seats->change($s['member'], $s['owner'], OrganizationRole::Teacher, '');
        })(),
        'remove' => (function () use ($seats): Closure {
            $s = lockScene('seated', 'admin');
            openInviteTo($s, $s['teacher']->email, OrganizationRole::Admin);

            return fn () => $seats->remove($s['member'], $s['owner']);
        })(),
        'remove after the end' => (function () use ($seats): Closure {
            $s = lockScene('ended');

            return fn () => $seats->remove($s['member'], $s['owner']);
        })(),
        'leave' => (function () use ($seats): Closure {
            $s = lockScene();

            return fn () => $seats->leave($s['member'], $s['teacher']);
        })(),
        'open a waiting seat now' => (function () use ($seats): Closure {
            $s = lockScene('waiting');

            return fn () => $seats->activate($s['member'], forfeitPersonal: true, ignoreCooldown: true);
        })(),
        'open a waiting seat on its day' => (function () use ($seats): Closure {
            lockScene('waiting');
            test()->travel(21)->days();

            return fn () => $seats->promoteExpiredReservations();
        })(),
        'suspend from the panel' => (function () use ($seats): Closure {
            $s = lockScene();

            return fn () => $seats->suspend($s['member']);
        })(),
        'resume from the panel' => (function () use ($seats): Closure {
            $s = lockScene('suspended');

            return fn () => $seats->resume($s['member']);
        })(),
        'remove from the panel' => (function () use ($seats): Closure {
            $s = lockScene();

            return fn () => $seats->release($s['member'], OrganizationMember::RELEASE_ADMIN_REMOVED);
        })(),
        'close one seat at the end of a licence' => (function () use ($seats): Closure {
            $s = lockScene();

            return fn () => $seats->release($s['member'], OrganizationMember::RELEASE_LICENCE_EXPIRED);
        })(),
        'change the owner' => (function () use ($schools): Closure {
            $s = lockScene();
            openInviteTo($s, 'a@school.test', OrganizationRole::Admin);
            $s['school']->forceFill(['owner_user_id' => $s['teacher']->id])->save();

            return fn () => $schools->syncOwnerMembership($s['school'], $s['owner']->id);
        })(),
    };
}

it('takes its locks in the one order', function (string $act, string $expected): void {
    $short = [
        'organizations' => 'school', 'organization_subscriptions' => 'licence', 'organization_invites' => 'invitations',
        'organization_join_requests' => 'requests', 'organization_members' => 'members', 'users' => 'users', 'subscriptions' => 'subscriptions',
    ];
    $locks = firstLocks(lockAct($act));
    $ranks = array_map(static fn (string $table): int => LOCK_ORDER[$table], $locks);
    $sorted = $ranks;
    sort($sorted);

    expect(implode(' ', array_map(static fn (string $table): string => $short[$table], $locks)))->toBe($expected)
        ->and($ranks)->toBe($sorted);
})->with([
    ['send invitations', 'school licence invitations'],
    ['withdraw an invitation', 'school licence invitations'],
    ['withdraw the invitations of an address', 'school licence invitations'],
    ['accept an invitation', 'school licence invitations requests members users subscriptions'],
    ['ask to join', 'school requests'],
    ['approve a request', 'school licence invitations requests members users subscriptions'],
    ['refuse a request', 'school licence invitations requests members'],
    ['give a seat back', 'school licence invitations members users subscriptions'],
    ['suspend', 'school licence invitations members users subscriptions'],
    ['resume', 'school licence invitations members users subscriptions'],
    ['lower a role', 'school licence invitations members'],
    ['remove', 'school licence invitations members users subscriptions'],
    ['remove after the end', 'school licence invitations members'],
    ['leave', 'school licence invitations members users subscriptions'],
    ['open a waiting seat now', 'school licence members users subscriptions'],
    ['open a waiting seat on its day', 'school licence members users subscriptions'],
    ['suspend from the panel', 'school licence members users subscriptions'],
    ['resume from the panel', 'school licence members users subscriptions'],
    ['remove from the panel', 'school licence invitations members users subscriptions'],
    ['close one seat at the end of a licence', 'school licence members users subscriptions'],
    ['change the owner', 'school licence invitations members'],
]);

it('withdraws beyond the capacity after the licence its caller holds', function (): void {
    $s = lockScene();
    openInviteTo($s, 'a@school.test');
    $s['licence']->forceFill(['seats_paid' => 1])->save();

    expect(firstLocks(fn () => app(SeatCapacityService::class)->withdrawBeyondCapacity($s['licence'])))->toBe(['organization_invites', 'organization_members', 'users']);
});

/**
 * RefreshDatabase holds the first transaction level, and Laravel repeats only the outermost
 * one, so the level above it is made to behave as the outermost.
 */
function repeatingOutermost(Closure $action): mixed
{
    app('validation.presence');
    $manager = DB::getFacadeRoot();
    DB::swap(new class($manager, $manager->connection()->transactionLevel())
    {
        public function __construct(private readonly object $manager, private readonly int $outermost) {}

        public function transaction(Closure $callback, int $attempts = 1): mixed
        {
            $connection = $this->manager->connection();

            if ($connection->transactionLevel() !== $this->outermost) {
                return $connection->transaction($callback, $attempts);
            }

            for ($attempt = 1; ; $attempt++) {
                $connection->beginTransaction();

                try {
                    $result = $callback($connection);
                    $connection->commit();

                    return $result;
                } catch (Throwable $exception) {
                    $connection->rollBack($this->outermost);

                    if ($attempt >= $attempts || ! str_contains($exception->getMessage(), 'Deadlock found')) {
                        throw $exception;
                    }
                }
            }
        }

        public function __call(string $method, array $arguments): mixed
        {
            return $this->manager->{$method}(...$arguments);
        }
    });

    try {
        return $action();
    } finally {
        DB::swap($manager);
    }
}

it('is tried again after a deadlock and leaves one state, one record and one letter', function (string $act, string $surface): void {
    $s = lockScene(match ($act) {
        'accept', 'approve', 'refuse' => 'seatless',
        'resume' => 'suspended',
        default => 'seated',
    });
    $token = null;
    $request = null;

    if ($act === 'accept') {
        $token = app(InviteService::class)->issue($s['school'], [$s['teacher']->email], OrganizationRole::Teacher, $s['owner'])[0]['token'];
    }

    if (in_array($act, ['approve', 'refuse'], true)) {
        $request = openRequestOf($s);
    }

    OrganizationAuditLog::query()->delete();
    Notification::query()->delete();
    $transport = Mail::mailer()->getSymfonyTransport();
    $transport->flush();

    $throws = 0;
    $deadlock = static function () use (&$throws): void {
        if ($throws++ === 0) {
            throw new QueryException('sqlite', 'insert', [], new PDOException('Deadlock found when trying to get lock'));
        }
    };
    $act === 'refuse' ? Notification::creating($deadlock) : OrganizationAuditLog::created($deadlock);

    $page = '/uz/dashboard/organization/members/'.$s['member']->id;
    $api = '/api/v1/organizations/'.$s['school']->uuid.'/members/'.$s['member']->id;
    $headers = ['User-Agent' => 'Pest Test Browser', 'X-Requested-With' => 'XMLHttpRequest', 'Origin' => config('app.url'), 'Referer' => config('app.url').'/uz/dashboard'];
    $decide = '/uz/dashboard/organization/join-requests/'.$request?->id.'/decide';
    $this->withSession([RecentAuthentication::SESSION_KEY => now()->timestamp])
        ->actingAs(in_array($act, ['accept', 'leave'], true) ? $s['teacher'] : $s['owner']);

    $response = repeatingOutermost(fn () => match ($act.' '.$surface) {
        'promote page' => $this->patch($page, ['role' => 'admin']),
        'promote api' => $this->patchJson($api, ['role' => 'admin'], $headers),
        'suspend page' => $this->patch($page, ['seat_action' => 'suspend']),
        'suspend api' => $this->patchJson($api, ['seat_action' => 'suspend'], $headers),
        'resume page' => $this->patch($page, ['seat_action' => 'resume']),
        'resume api' => $this->patchJson($api, ['seat_action' => 'resume'], $headers),
        'remove page' => $this->delete($page),
        'remove api' => $this->deleteJson($api, [], $headers),
        'leave page' => $this->post('/uz/organizations/leave', ['member' => $s['member']->id]),
        'accept page' => $this->post('/uz/organizations/join/'.$token),
        'approve page' => $this->post($decide, ['decision' => 'approve']),
        'refuse page' => $this->post($decide, ['decision' => 'refuse']),
    });

    $surface === 'api' ? $response->assertOk() : $response->assertRedirect()->assertSessionHasNoErrors();
    expect($throws)->toBeGreaterThan(1);

    $member = $s['school']->members()->where('user_id', $s['teacher']->id)->first();
    [$state, $role, $records, $letters] = match ($act) {
        'promote' => [SeatStatus::Active, OrganizationRole::Admin, ['member.role_promoted'], 0],
        'suspend' => [SeatStatus::Suspended, OrganizationRole::Teacher, ['seat.suspended'], 1],
        'resume' => [SeatStatus::Active, OrganizationRole::Teacher, ['seat.resumed'], 0],
        'remove', 'leave' => [SeatStatus::Removed, OrganizationRole::Teacher, ['seat.released'], 1],
        'accept' => [SeatStatus::Active, OrganizationRole::Teacher, ['invite.accepted', 'seat.activated'], 1],
        'approve' => [SeatStatus::Active, OrganizationRole::Teacher, ['seat.activated'], 1],
        'refuse' => [null, null, [], 1],
    };

    expect($member?->seat_status)->toBe($state)
        ->and($member?->role)->toBe($role)
        ->and(OrganizationAuditLog::query()->orderBy('id')->pluck('action')->all())->toBe($records)
        ->and(Notification::query()->count())->toBe($letters)
        ->and($transport->messages()->count())->toBe($letters)
        ->and($s['licence']->refresh()->seats_used)->toBe($member?->consumesSeat() === true ? 1 : 0);
})->with([
    ['promote', 'page'], ['promote', 'api'], ['suspend', 'page'], ['suspend', 'api'], ['resume', 'page'], ['resume', 'api'],
    ['remove', 'page'], ['remove', 'api'], ['leave', 'page'], ['accept', 'page'], ['approve', 'page'], ['refuse', 'page'],
]);

it('reads the right of the head anew inside the act', function (string $act): void {
    $s = lockScene();
    $head = User::factory()->create();
    $row = OrganizationTestSupport::member($s['school'], $head, ['role' => 'admin']);
    $request = OrganizationJoinRequest::query()->create([
        'organization_id' => $s['school']->id, 'user_id' => User::factory()->create()->id, 'status' => 'pending',
    ]);
    $row->newQuery()->whereKey($row->id)->update(['role' => 'teacher']);

    expect(fn () => match ($act) {
        'suspend' => app(SeatService::class)->change($s['member'], $head, null, 'suspend'),
        'remove' => app(SeatService::class)->remove($s['member'], $head),
        'invite' => app(InviteService::class)->issueWithinSeats($s['school'], $s['licence'], ['a@school.test'], OrganizationRole::Teacher, $head),
        'approve' => app(OrganizationService::class)->decideJoinRequest($request, $head, true, null),
    })->toThrow(AuthorizationException::class);

    expect($s['member']->refresh()->hasLiveSeat())->toBeTrue()
        ->and(OrganizationInvite::query()->exists())->toBeFalse()
        ->and($request->refresh()->status)->toBe('pending');
})->with(['suspend', 'remove', 'invite', 'approve']);

it('refuses a request without the time of its last change as an outdated page', function (): void {
    $s = lockScene();
    $request = OrganizationJoinRequest::query()->create([
        'organization_id' => $s['school']->id, 'user_id' => User::factory()->create()->id, 'status' => 'pending',
    ]);
    $request->newQuery()->whereKey($request->id)->toBase()->update(['updated_at' => null]);

    expect(fn () => app(OrganizationService::class)->decideJoinRequest($request, $s['owner'], true, null))
        ->toThrow(Illuminate\Validation\ValidationException::class, __('organization.errors.page_outdated'))
        ->and($request->refresh()->status)->toBe('pending');
});

it('refuses the acts of a head in a school stopped meanwhile', function (string $act): void {
    $s = lockScene();
    Organization::query()->whereKey($s['school']->id)->update(['status' => 'suspended']);

    expect(fn () => $act === 'suspend'
        ? app(SeatService::class)->change($s['member'], $s['owner'], null, 'suspend')
        : app(SeatService::class)->remove($s['member'], $s['owner']))->toThrow(AuthorizationException::class)
        ->and($s['member']->refresh()->hasLiveSeat())->toBeTrue();
})->with(['suspend', 'remove']);

it('closes the seats of a deleted account in the one order', function (): void {
    $s = lockScene();
    openInviteTo($s, $s['teacher']->email, OrganizationRole::Admin);

    $release = new ReflectionMethod(AccountDeletionService::class, 'releaseOrganizationSeats');
    expect(firstLocks(fn () => $release->invoke(app(AccountDeletionService::class), $s['teacher']->id)))
        ->toBe(['organization_join_requests', 'organizations', 'organization_subscriptions', 'organization_invites', 'organization_members', 'users', 'subscriptions']);
});
