<?php

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

if (! function_exists('qaGamePayload')) {
    function qaManyQuestions(int $count = 10): array
    {
        return array_map(fn (int $i): array => [
            'type' => 'test',
            'prompt' => 'Savol '.($i + 1),
            'correct_option' => 1,
            'options' => [
                ['text' => 'A'.$i],
                ['text' => 'B'.$i],
                ['text' => 'C'.$i],
                ['text' => 'D'.$i],
            ],
        ], range(0, $count - 1));
    }

    function qaGamePayload(array $overrides = []): array
    {
        $subject = EducationSubject::query()->with('grades:id')->whereHas('grades')->first();
        $gradeId = $subject?->grades->first()?->getKey() ?? EducationGrade::query()->value('id');
        $subjectId = $subject?->getKey() ?? EducationSubject::query()->value('id');

        return array_replace_recursive([
            'title' => 'Arqon tortish to\'plami',
            'description' => 'QA test to\'plami: sinov uchun tayyorlangan savollar.',
            'game_key' => GameContentService::GAME_TUG_OF_WAR,
            'language' => 'uz',
            'grade_id' => $gradeId,
            'subject_id' => $subjectId,
            'visibility' => GameContentService::VISIBILITY_PRIVATE,
            'questions' => qaManyQuestions(10),
        ], $overrides);
    }
}

it('does not record a tug-of-war play merely for fetching the questions', function (): void {
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->post('/uz/games', qaGamePayload(['subject_id' => 'other']))
        ->assertRedirect();

    $set = ContentSet::query()->latest('id')->firstOrFail();

    $spy = $this->spy(DailyAnalyticsService::class);

    $this->actingAs($owner)->getJson('/uz/games/tug-of-war/'.$set->uuid.'/questions')->assertOk();
    $this->actingAs($owner)->getJson('/uz/games/tug-of-war/'.$set->uuid.'/questions')->assertOk();

    // Unlike the other games, tug-of-war owns a round lifecycle and records the
    // play when a round completes (TugOfWarRoundService::completeContentSetRound).
    // Counting the questions fetch too would double every session.
    $spy->shouldNotHaveReceived('recordGamePlay');
    $spy->shouldNotHaveReceived('tryRecordGamePlay');
});

it('does not record a play when the tug-of-war set has no playable questions', function (): void {
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->post('/uz/games', qaGamePayload(['subject_id' => 'other']))
        ->assertRedirect();

    $set = ContentSet::query()->latest('id')->firstOrFail();
    $set->items()->delete();

    $spy = $this->spy(DailyAnalyticsService::class);

    $this->actingAs($owner)
        ->getJson('/uz/games/tug-of-war/'.$set->uuid.'/questions')
        ->assertOk()
        ->assertExactJson([]);

    $spy->shouldNotHaveReceived('recordGamePlay');
    $spy->shouldNotHaveReceived('tryRecordGamePlay');
});
