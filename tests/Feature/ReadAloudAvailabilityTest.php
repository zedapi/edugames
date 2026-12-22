<?php

use App\Models\Plan;
use App\Models\ReadingPassage;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Reading\ReadingPassageText;
use App\Services\Speech\ReadAloudAvailability;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    config()->set('speech.enabled', true);
    config()->set('speech.languages', ['uz']);
});

function availabilityPassage(string $language = 'uz'): ReadingPassage
{
    $body = 'Bir kuni kichkina quyon ormonga chiqdi va katta daraxtni kordi';

    return ReadingPassage::query()->create([
        'public_id' => (string) Str::uuid(),
        'user_id' => null,
        'title' => 'Quyon',
        'language' => $language,
        'body' => $body,
        'word_count' => ReadingPassageText::wordCount($body),
        'visibility' => ReadingPassage::VISIBILITY_PUBLIC,
        'source' => ReadingPassage::SOURCE_MANUAL,
    ]);
}

function availabilityReader(string $planCode): User
{
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', $planCode)->firstOrFail();
    $now = now();

    Subscription::query()->create([
        'user_id' => $user->id,
        'plan_id' => $plan->id,
        'status' => 'active',
        'source' => 'test',
        'starts_at' => $now,
        'ends_at' => $now->copy()->addMonth()->endOfDay(),
        'current_period_starts_at' => $now,
        'current_period_ends_at' => $now->copy()->addMonth()->endOfDay(),
    ]);

    $user->unsetRelation('activeSubscription');

    return $user;
}

it('offers the mode to a paying reader', function (): void {
    expect(ReadAloudAvailability::for(availabilityPassage(), availabilityReader('premium')))
        ->toBe(ReadAloudAvailability::OPEN);
});

it('locks the mode for a free reader and for a guest', function (): void {
    $passage = availabilityPassage();

    expect(ReadAloudAvailability::for($passage, availabilityReader('free')))->toBe(ReadAloudAvailability::LOCKED);
    expect(ReadAloudAvailability::for($passage, null))->toBe(ReadAloudAvailability::LOCKED);
});

it('hides the mode on a passage no pack covers, whoever is reading', function (): void {
    expect(ReadAloudAvailability::for(availabilityPassage('de'), availabilityReader('premium')))
        ->toBe(ReadAloudAvailability::ABSENT);
});

it('hides the mode while the feature is off', function (): void {
    config()->set('speech.enabled', false);

    expect(ReadAloudAvailability::for(availabilityPassage(), availabilityReader('premium')))
        ->toBe(ReadAloudAvailability::ABSENT);
});

it('hides the mode when no language is configured at all', function (): void {
    config()->set('speech.languages', []);

    expect(ReadAloudAvailability::for(availabilityPassage(), availabilityReader('premium')))
        ->toBe(ReadAloudAvailability::ABSENT);
});
