<?php

use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function runForwardOnlyMigration(string $file): void
{
    $migration = require database_path('migrations/'.$file);
    $migration->up();
}

function supportEventSourceTicket(): SupportTicket
{
    $user = User::factory()->create();

    return SupportTicket::query()->create([
        'public_id' => (string) Str::uuid(),
        'user_id' => $user->getKey(),
        'category' => SupportTicket::CATEGORY_TECHNICAL,
        'subject' => 'Backfill source',
        'status' => SupportTicket::STATUS_NEW,
        'locale' => 'uz',
        'last_message_at' => now(),
    ]);
}

it('resumes the support event backfill after a partially applied chunk', function (): void {
    $ticket = supportEventSourceTicket();

    DB::table('support_status_events')->insert([
        ['id' => 501, 'ticket_id' => $ticket->getKey(), 'actor_id' => null, 'from_status' => null, 'to_status' => 'new', 'created_at' => '2026-02-01 10:00:00'],
        ['id' => 502, 'ticket_id' => $ticket->getKey(), 'actor_id' => null, 'from_status' => 'new', 'to_status' => 'answered', 'created_at' => '2026-02-01 11:00:00'],
        ['id' => 503, 'ticket_id' => $ticket->getKey(), 'actor_id' => null, 'from_status' => 'answered', 'to_status' => 'closed', 'created_at' => '2026-02-01 12:00:00'],
    ]);

    DB::table('support_ticket_events')->insert([
        'ticket_id' => $ticket->getKey(),
        'kind' => 'status',
        'source_id' => 501,
        'from_status' => null,
        'to_status' => 'new',
        'created_at' => '2026-02-01 10:00:00',
    ]);

    runForwardOnlyMigration('2026_07_31_102000_create_support_ticket_events_table.php');

    $migrated = DB::table('support_ticket_events')
        ->where('kind', 'status')
        ->whereNotNull('source_id')
        ->pluck('source_id')
        ->map(fn (mixed $id): int => (int) $id)
        ->sort()
        ->values()
        ->all();

    expect($migrated)->toBe([501, 502, 503]);
});

it('stays idempotent when the support event backfill runs twice', function (): void {
    $ticket = supportEventSourceTicket();

    DB::table('support_assignments')->insert([
        'id' => 601,
        'ticket_id' => $ticket->getKey(),
        'actor_id' => null,
        'previous_admin_id' => null,
        'assigned_admin_id' => null,
        'created_at' => '2026-02-01 10:00:00',
    ]);

    runForwardOnlyMigration('2026_07_31_102000_create_support_ticket_events_table.php');
    runForwardOnlyMigration('2026_07_31_102000_create_support_ticket_events_table.php');

    expect(DB::table('support_ticket_events')->where('kind', 'assignment')->count())->toBe(1);
});

it('resumes the user topic merge after a partially applied chunk', function (): void {
    $owner = User::factory()->create();
    $suffix = Str::lower(Str::random(8));

    $grade = EducationGrade::query()->create([
        'number' => 5,
        'code' => 'grade-'.$suffix,
        'name' => '5-sinf',
        'is_active' => true,
        'sort_order' => 5,
    ]);

    $subject = EducationSubject::query()->create([
        'grade_id' => $grade->getKey(),
        'code' => 'subject-'.$suffix,
        'name' => 'Matematika',
        'slug' => 'matematika-'.$suffix,
        'is_active' => true,
        'sort_order' => 1,
    ]);

    foreach ([701, 702, 703] as $index => $sourceId) {
        DB::table('education_user_topics')->insert([
            'id' => $sourceId,
            'user_id' => $owner->getKey(),
            'subject_id' => $subject->getKey(),
            'grade_id' => $grade->getKey(),
            'grade_number' => 5,
            'name' => 'Mavzu '.$sourceId,
            'slug' => 'mavzu-'.$sourceId,
            'is_active' => 1,
            'sort_order' => $index + 1,
            'created_at' => '2026-02-01 10:00:00',
            'updated_at' => '2026-02-01 10:00:00',
        ]);
    }

    DB::table('education_topics')->insert([
        'source_uuid' => 'user-topic-701',
        'user_id' => $owner->getKey(),
        'subject_id' => $subject->getKey(),
        'grade_id' => $grade->getKey(),
        'grade_number' => 5,
        'name' => 'Mavzu 701',
        'slug' => 'mavzu-701',
        'is_active' => 1,
        'sort_order' => 1,
        'created_at' => '2026-02-01 10:00:00',
        'updated_at' => '2026-02-01 10:00:00',
    ]);

    runForwardOnlyMigration('2026_07_31_103000_merge_user_topics_into_education_topics.php');

    $merged = DB::table('education_topics')
        ->where('source_uuid', 'like', 'user-topic-%')
        ->pluck('source_uuid')
        ->sort()
        ->values()
        ->all();

    expect($merged)->toBe(['user-topic-701', 'user-topic-702', 'user-topic-703']);
});

it('rejects a duplicate catalog topic while allowing the same slug per owner', function (): void {
    $suffix = Str::lower(Str::random(8));

    $grade = EducationGrade::query()->create([
        'number' => 6,
        'code' => 'grade-'.$suffix,
        'name' => '6-sinf',
        'is_active' => true,
        'sort_order' => 6,
    ]);

    $subject = EducationSubject::query()->create([
        'grade_id' => $grade->getKey(),
        'code' => 'subject-'.$suffix,
        'name' => 'Fizika',
        'slug' => 'fizika-'.$suffix,
        'is_active' => true,
        'sort_order' => 1,
    ]);

    $row = [
        'subject_id' => $subject->getKey(),
        'grade_id' => $grade->getKey(),
        'name' => 'Takrorlanuvchi mavzu',
        'slug' => 'takrorlanuvchi-mavzu',
        'is_active' => 1,
        'sort_order' => 1,
    ];

    DB::table('education_topics')->insert($row + ['user_id' => null]);

    $firstOwner = User::factory()->create();
    $secondOwner = User::factory()->create();

    DB::table('education_topics')->insert($row + ['user_id' => $firstOwner->getKey()]);
    DB::table('education_topics')->insert($row + ['user_id' => $secondOwner->getKey()]);

    expect(fn () => DB::table('education_topics')->insert($row + ['user_id' => null]))
        ->toThrow(QueryException::class)
        ->and(fn () => DB::table('education_topics')->insert($row + ['user_id' => $firstOwner->getKey()]))
        ->toThrow(QueryException::class)
        ->and(DB::table('education_topics')->where('slug', 'takrorlanuvchi-mavzu')->count())->toBe(3);
});

/*
 * QA-03: the release record called the international rail live while the seed wrote
 * `is_active = false` and no cutover step flipped it, so it would have shipped closed. The flip is
 * a migration now, and the two halves are proved together: the row is activated, and activation on
 * its own still sells nothing while the credentials are absent.
 */
it('activates the Lemon Squeezy provider row and still refuses the rail without credentials', function (): void {
    DB::table('payment_providers')->where('code', 'lemon_squeezy')->update(['is_active' => false]);

    runForwardOnlyMigration('2026_09_19_100000_activate_lemon_squeezy_provider.php');

    expect((bool) DB::table('payment_providers')->where('code', 'lemon_squeezy')->value('is_active'))->toBeTrue();

    // Re-running the batch may not undo the flip or create a second row.
    runForwardOnlyMigration('2026_09_19_100000_activate_lemon_squeezy_provider.php');

    expect(DB::table('payment_providers')->where('code', 'lemon_squeezy')->count())->toBe(1)
        ->and((bool) DB::table('payment_providers')->where('code', 'lemon_squeezy')->value('is_active'))->toBeTrue();

    config()->set('edugames.payments.lemon_squeezy.api_key', '');
    config()->set('edugames.payments.lemon_squeezy.signing_secret', '');
    config()->set('edugames.payments.lemon_squeezy.store_id', '');

    expect(app(App\Services\Billing\CheckoutService::class)->isProviderAvailable('lemon_squeezy'))->toBeFalse();
});
