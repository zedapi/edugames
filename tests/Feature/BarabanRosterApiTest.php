<?php

use App\Models\BarabanRoster;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function rosterPayload(array $overrides = []): array
{
    return array_replace_recursive([
        'name' => '7-A matematika',
        'students' => [
            ['name' => 'Ali'],
            ['name' => 'Vali'],
            ['name' => 'Samiya'],
            ['name' => 'Madina'],
        ],
    ], $overrides);
}

it('stores and lists baraban rosters', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson('/uz/api/baraban/rosters', rosterPayload())
        ->assertCreated()
        ->assertJsonPath('data.name', '7-A matematika')
        ->assertJsonPath('data.student_count', 4);

    $this->actingAs($user)
        ->getJson('/uz/api/baraban/rosters')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.students.0.name', 'Ali');
});

it('updates divides and deletes owned baraban rosters', function () {
    $user = User::factory()->create();

    $created = $this->actingAs($user)
        ->postJson('/uz/api/baraban/rosters', rosterPayload())
        ->assertCreated()
        ->json('data');

    $uuid = $created['uuid'];

    $this->actingAs($user)
        ->putJson('/uz/api/baraban/rosters/'.$uuid, rosterPayload([
            'name' => '8-B ingliz tili',
            'students' => [
                ['name' => 'Zafar'],
                ['name' => 'Lola'],
                ['name' => 'Jasur'],
                ['name' => 'Rano'],
                ['name' => 'Nilufar'],
            ],
        ]))
        ->assertOk()
        ->assertJsonPath('data.name', '8-B ingliz tili')
        ->assertJsonPath('data.student_count', 5);

    $this->actingAs($user)
        ->postJson('/uz/api/baraban/rosters/'.$uuid.'/divide', [
            'groups_count' => 3,
        ])
        ->assertOk()
        ->assertJsonCount(3, 'data.groups');

    $this->actingAs($user)
        ->deleteJson('/uz/api/baraban/rosters/'.$uuid)
        ->assertOk();

    expect(BarabanRoster::query()->count())->toBe(0);
});

it('validates duplicate roster names for the same owner', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson('/uz/api/baraban/rosters', rosterPayload())
        ->assertCreated();

    $this->actingAs($user)
        ->postJson('/uz/api/baraban/rosters', rosterPayload())
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name']);
});

it('forbids another user from changing someone elses baraban roster', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $roster = BarabanRoster::query()->create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $owner->getKey(),
        'name' => 'Owner roster',
        'student_count' => 2,
    ]);

    $roster->students()->createMany([
        ['name' => 'Ali', 'sort_order' => 1],
        ['name' => 'Vali', 'sort_order' => 2],
    ]);

    $this->actingAs($other)
        ->putJson('/uz/api/baraban/rosters/'.$roster->uuid, rosterPayload([
            'name' => 'Hijack',
        ]))
        ->assertForbidden();

    $this->actingAs($other)
        ->postJson('/uz/api/baraban/rosters/'.$roster->uuid.'/divide', [
            'groups_count' => 2,
        ])
        ->assertForbidden();

    $this->actingAs($other)
        ->deleteJson('/uz/api/baraban/rosters/'.$roster->uuid)
        ->assertForbidden();
});

it('allows dividing a roster into up to ten groups', function () {
    $user = User::factory()->create();

    $students = collect(range(1, 12))
        ->map(fn (int $index): array => ['name' => 'Student '.$index])
        ->all();

    $uuid = $this->actingAs($user)
        ->postJson('/uz/api/baraban/rosters', rosterPayload([
            'name' => '10-group test',
            'students' => $students,
        ]))
        ->assertCreated()
        ->json('data.uuid');

    $this->actingAs($user)
        ->postJson('/uz/api/baraban/rosters/'.$uuid.'/divide', [
            'groups_count' => 10,
        ])
        ->assertOk()
        ->assertJsonCount(10, 'data.groups');
});
