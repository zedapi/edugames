<?php

use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\MediaAsset;
use App\Models\OnlineQuizQuestion;
use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\OnlineQuizEdit;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
    config()->set('edugames.online_quiz.token_secret', 'test-online-quiz-token-secret');
    // Hub and session behaviour, not billing: several cases here build more than
    // one subject per owner, which the per-surface game_set quota refuses.
    // GameSetQuotaTest owns that boundary.
    config()->set('plans.game_set_enforced', false);
});

function onlineQuizPayload(array $overrides = []): array
{
    $subject = EducationSubject::query()
        ->with('grades:id')
        ->whereHas('grades')
        ->first();

    $gradeId = $subject?->grades->first()?->getKey()
        ?? $subject?->grade_id
        ?? EducationGrade::query()->value('id');

    $subjectId = $subject?->getKey() ?? EducationSubject::query()->value('id');

    return array_replace_recursive([
        'name' => '8-sinf tarix viktorinasi',
        'description' => 'Jonli sessiya uchun tayyorlangan savollar',
        'language' => 'uz',
        'grade_id' => $gradeId,
        'grade_ids' => [$gradeId],
        'subject_id' => (string) $subjectId,
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'theme' => [
            'preset' => 'custom',
            'background_color' => '#F6B90A',
            'accent_color' => '#4A2A00',
            'surface_color' => '#FFF1B8',
            'use_cover_image' => false,
        ],
        'questions' => [
            [
                'question_text' => "Amir Temur qaysi shaharda tug'ilgan?",
                'option_a' => 'Samarqand',
                'option_b' => 'Shahrisabz',
                'option_c' => 'Buxoro',
                'option_d' => 'Toshkent',
                'correct_option' => 1,
                'time_limit_sec' => 20,
                'points' => 1000,
            ],
            [
                'question_text' => "Mustaqillik yili qachon e'lon qilingan?",
                'option_a' => '1990',
                'option_b' => '1991',
                'option_c' => '1992',
                'option_d' => '1993',
                'correct_option' => 1,
                'time_limit_sec' => 25,
                'points' => 1200,
            ],
        ],
    ], $overrides);
}

/**
 * A quiz needs at least GameContentService::PUBLIC_MIN_ITEMS questions to be
 * public; public fixtures use this to satisfy that gate.
 *
 * @return array<int, array<string, mixed>>
 */
function manyQuizQuestions(int $count = 10): array
{
    return array_map(fn (int $i): array => [
        'question_text' => 'Savol '.($i + 1),
        'option_a' => 'A'.$i,
        'option_b' => 'B'.$i,
        'option_c' => 'C'.$i,
        'option_d' => 'D'.$i,
        'correct_option' => 1,
        'time_limit_sec' => 20,
        'points' => 1000,
    ], range(0, $count - 1));
}

function createHostedQuizReportFixture(User $user): array
{
    test()->actingAs($user)
        ->post('/uz/games/online-quiz/subjects', onlineQuizPayload())
        ->assertRedirect();

    $subject = OnlineQuizSubject::query()
        ->with(['questions' => fn ($query) => $query->orderBy('sort_order')->orderBy('id')])
        ->firstOrFail();

    $questions = $subject->questions->values();
    $now = now();

    $roomId = DB::table('online_quiz_rooms')->insertGetId([
        'room_pin' => '654321',
        'subject_id' => $subject->getKey(),
        'subject_name' => $subject->name,
        'host_user_id' => $user->getKey(),
        'host_name' => 'Teacher Aziza',
        'status' => 'finished',
        'total_questions' => $questions->count(),
        'settings_snapshot' => json_encode(['showQuestionsOnDevices' => true], JSON_THROW_ON_ERROR),
        'started_at' => $now->copy()->subMinutes(10),
        'ended_at' => $now->copy()->subMinutes(5),
        'created_at' => $now->copy()->subMinutes(11),
        'updated_at' => $now->copy()->subMinutes(5),
    ]);

    DB::table('online_quiz_room_players')->insert([
        [
            'room_id' => $roomId,
            'participant_id' => 'player-1',
            'nickname' => 'Ali',
            'avatar_code' => 'rocket',
            'is_host' => false,
            'score' => 1900,
            'correct_count' => 2,
            'answer_count' => 2,
            'total_response_ms' => 7000,
            'avg_response_ms' => 3500,
            'rank_position' => 1,
            'joined_at' => $now->copy()->subMinutes(10),
            'left_at' => null,
            'created_at' => $now->copy()->subMinutes(10),
            'updated_at' => $now->copy()->subMinutes(5),
        ],
        [
            'room_id' => $roomId,
            'participant_id' => 'player-2',
            'nickname' => 'Vali',
            'avatar_code' => 'cat',
            'is_host' => false,
            'score' => 0,
            'correct_count' => 0,
            'answer_count' => 1,
            'total_response_ms' => 9000,
            'avg_response_ms' => 9000,
            'rank_position' => 2,
            'joined_at' => $now->copy()->subMinutes(10),
            'left_at' => null,
            'created_at' => $now->copy()->subMinutes(10),
            'updated_at' => $now->copy()->subMinutes(5),
        ],
    ]);

    DB::table('online_quiz_answers')->insert([
        [
            'room_id' => $roomId,
            'participant_id' => 'player-1',
            'question_id' => $questions[0]->getKey(),
            'question_index' => 0,
            'selected_option' => 1,
            'is_correct' => true,
            'response_ms' => 3200,
            'score_awarded' => 1000,
            'answer_source' => 'player',
            'answered_at' => $now->copy()->subMinutes(9),
            'created_at' => $now->copy()->subMinutes(9),
        ],
        [
            'room_id' => $roomId,
            'participant_id' => 'player-2',
            'question_id' => $questions[0]->getKey(),
            'question_index' => 0,
            'selected_option' => 0,
            'is_correct' => false,
            'response_ms' => 9000,
            'score_awarded' => 0,
            'answer_source' => 'player',
            'answered_at' => $now->copy()->subMinutes(9),
            'created_at' => $now->copy()->subMinutes(9),
        ],
        [
            'room_id' => $roomId,
            'participant_id' => 'player-1',
            'question_id' => $questions[1]->getKey(),
            'question_index' => 1,
            'selected_option' => 1,
            'is_correct' => true,
            'response_ms' => 3800,
            'score_awarded' => 900,
            'answer_source' => 'player',
            'answered_at' => $now->copy()->subMinutes(8),
            'created_at' => $now->copy()->subMinutes(8),
        ],
        [
            'room_id' => $roomId,
            'participant_id' => 'player-2',
            'question_id' => $questions[1]->getKey(),
            'question_index' => 1,
            'selected_option' => 4,
            'is_correct' => false,
            'response_ms' => 0,
            'score_awarded' => 0,
            'answer_source' => 'timeout',
            'answered_at' => $now->copy()->subMinutes(8),
            'created_at' => $now->copy()->subMinutes(8),
        ],
    ]);

    DB::table('online_quiz_room_question_stats')->insert([
        [
            'room_id' => $roomId,
            'question_id' => $questions[0]->getKey(),
            'question_index' => 0,
            'question_text_snapshot' => $questions[0]->question_text,
            'question_options_snapshot' => json_encode([
                $questions[0]->option_a,
                $questions[0]->option_b,
                $questions[0]->option_c,
                $questions[0]->option_d,
            ], JSON_THROW_ON_ERROR),
            'correct_option' => $questions[0]->correct_option,
            'total_players' => 2,
            'answered_count' => 2,
            'correct_count' => 1,
            'incorrect_count' => 1,
            'timeout_count' => 0,
            'average_response_ms' => 6100,
            'fastest_response_ms' => 3200,
            'slowest_response_ms' => 9000,
            'correct_rate' => 50.0,
            'media_used' => false,
            'option_counts' => json_encode([1, 1, 0, 0], JSON_THROW_ON_ERROR),
            'created_at' => $now->copy()->subMinutes(8),
            'updated_at' => $now->copy()->subMinutes(8),
        ],
        [
            'room_id' => $roomId,
            'question_id' => $questions[1]->getKey(),
            'question_index' => 1,
            'question_text_snapshot' => $questions[1]->question_text,
            'question_options_snapshot' => json_encode([
                $questions[1]->option_a,
                $questions[1]->option_b,
                $questions[1]->option_c,
                $questions[1]->option_d,
            ], JSON_THROW_ON_ERROR),
            'correct_option' => $questions[1]->correct_option,
            'total_players' => 2,
            'answered_count' => 1,
            'correct_count' => 1,
            'incorrect_count' => 0,
            'timeout_count' => 1,
            'average_response_ms' => 3800,
            'fastest_response_ms' => 3800,
            'slowest_response_ms' => 3800,
            'correct_rate' => 50.0,
            'media_used' => false,
            'option_counts' => json_encode([0, 1, 0, 0], JSON_THROW_ON_ERROR),
            'created_at' => $now->copy()->subMinutes(8),
            'updated_at' => $now->copy()->subMinutes(8),
        ],
    ]);

    return [
        'subject' => $subject,
        'questions' => $questions,
        'room_id' => $roomId,
    ];
}

it('creates an online quiz subject with nested questions and renders the unified builder', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games/online-quiz/subjects', onlineQuizPayload())
        ->assertRedirect();

    $subject = OnlineQuizSubject::query()
        ->with('questions')
        ->firstOrFail();

    expect($subject->name)->toBe('8-sinf tarix viktorinasi')
        ->and($subject->questions)->toHaveCount(2)
        ->and($subject->questions->sortBy('sort_order')->pluck('sort_order')->values()->all())->toBe([1, 2])
        ->and(data_get($subject->config, 'theme'))->toBe([
            'preset' => 'custom',
            'background_color' => '#F6B90A',
            'accent_color' => '#4A2A00',
            'surface_color' => '#FFF1B8',
            'use_cover_image' => false,
        ]);

    $this->actingAs($user)
        ->get('/uz/games/online-quiz/subjects/'.$subject->getKey())
        ->assertOk()
        ->assertSee(__('online-quiz.manage.question_list'))
        ->assertSee(__('games.builder.add_question'))
        ->assertSee('onlineQuizSubjectName', false)
        ->assertSee('8-sinf tarix viktorinasi');
});

// O-395: saving the builder used to redirect to the page the save came from,
// which re-renders the same form, so nothing changed for the author.
it('returns the author to the question-set list after a save', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games/online-quiz/subjects', onlineQuizPayload())
        ->assertRedirect();

    $subject = OnlineQuizSubject::query()->firstOrFail();

    $this->actingAs($user)
        ->put('/uz/games/online-quiz/subjects/'.$subject->getKey(), OnlineQuizEdit::opened($subject, onlineQuizPayload(['name' => 'Saqlangan to\'plam'])))
        ->assertRedirect('/uz/games/online-quiz/subjects')
        ->assertSessionHas('success');
});

it('updates an online quiz subject and synchronizes nested question records by payload order', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games/online-quiz/subjects', onlineQuizPayload())
        ->assertRedirect();

    $subject = OnlineQuizSubject::query()
        ->with(['questions' => fn ($query) => $query->orderBy('sort_order')->orderBy('id')])
        ->firstOrFail();

    $existingQuestion = $subject->questions->firstOrFail();
    $removedQuestionId = $subject->questions->last()->getKey();

    $payload = onlineQuizPayload([
        'name' => 'Yangilangan online viktorina',
        'theme' => [
            'preset' => 'midnight',
            'background_color' => '#0F172A',
            'accent_color' => '#BAE6FD',
            'surface_color' => '#162033',
            'use_cover_image' => true,
        ],
        'questions' => [
            [
                'question_text' => 'Birinchi yangi savol',
                'option_a' => '1',
                'option_b' => '2',
                'option_c' => '3',
                'option_d' => '4',
                'correct_option' => 2,
                'time_limit_sec' => 15,
                'points' => 900,
            ],
            [
                'question_id' => (int) $existingQuestion->getKey(),
                'question_text' => 'Tahrirlangan mavjud savol',
                'option_a' => 'A',
                'option_b' => 'B',
                'option_c' => 'C',
                'option_d' => 'D',
                'correct_option' => 3,
                'time_limit_sec' => 30,
                'points' => 1500,
            ],
        ],
    ]);

    $this->actingAs($user)
        ->put('/uz/games/online-quiz/subjects/'.$subject->getKey(), OnlineQuizEdit::opened($subject, $payload))
        ->assertRedirect();

    $subject->refresh();
    $subject->load(['questions' => fn ($query) => $query->orderBy('sort_order')->orderBy('id')]);

    expect($subject->name)->toBe('Yangilangan online viktorina')
        ->and($subject->questions)->toHaveCount(2)
        ->and(OnlineQuizQuestion::query()->whereKey($removedQuestionId)->exists())->toBeFalse()
        ->and($subject->questions[0]->question_text)->toBe('Birinchi yangi savol')
        ->and($subject->questions[0]->sort_order)->toBe(1)
        ->and($subject->questions[1]->getKey())->toBe($existingQuestion->getKey())
        ->and($subject->questions[1]->question_text)->toBe('Tahrirlangan mavjud savol')
        ->and($subject->questions[1]->sort_order)->toBe(2)
        ->and(data_get($subject->config, 'theme'))->toBe([
            'preset' => 'midnight',
            'background_color' => '#0F172A',
            'accent_color' => '#BAE6FD',
            'surface_color' => '#162033',
            'use_cover_image' => true,
        ]);
});

it('defaults the online quiz hub to public sets with owned public sets first and keeps private tab owner-only', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $this->actingAs($owner)
        ->post('/uz/games/online-quiz/subjects', onlineQuizPayload([
            'name' => 'Owner public online quiz',
            'visibility' => GameContentService::VISIBILITY_PUBLIC,
            'questions' => manyQuizQuestions(),
        ]))
        ->assertRedirect();

    $this->actingAs($owner)
        ->post('/uz/games/online-quiz/subjects', onlineQuizPayload([
            'name' => 'Owner private online quiz',
            'visibility' => GameContentService::VISIBILITY_PRIVATE,
        ]))
        ->assertRedirect();

    $this->actingAs($other)
        ->post('/uz/games/online-quiz/subjects', onlineQuizPayload([
            'name' => 'Other public online quiz',
            'visibility' => GameContentService::VISIBILITY_PUBLIC,
            'questions' => manyQuizQuestions(),
        ]))
        ->assertRedirect();

    $this->actingAs($other)
        ->post('/uz/games/online-quiz/subjects', onlineQuizPayload([
            'name' => 'Other private online quiz',
            'visibility' => GameContentService::VISIBILITY_PRIVATE,
        ]))
        ->assertRedirect();

    $otherPublicSubject = OnlineQuizSubject::query()
        ->where('name', 'Other public online quiz')
        ->firstOrFail();

    $html = $this->actingAs($owner)
        ->get('/uz/games/online-quiz')
        ->assertOk()
        ->assertSeeInOrder(['Owner public online quiz', 'Other public online quiz'])
        // A foreign private subject must never reach another user's client.
        ->assertDontSee('Other private online quiz')
        ->assertDontSee('/uz/games/online-quiz/subjects/'.$otherPublicSubject->getKey(), false)
        ->getContent();

    // Both panels ship in one response (the toggle is client-side), so each
    // subject must be rendered inside its own panel. Anchor on the panel ids,
    // not the tab buttons' aria-controls, which appear earlier in the markup.
    $publicPanel = Str::before(Str::after($html, 'id="online-quiz-panel-public"'), 'id="online-quiz-panel-private"');
    $privatePanel = Str::after($html, 'id="online-quiz-panel-private"');

    expect($publicPanel)->toContain('Owner public online quiz')
        ->and($publicPanel)->not->toContain('Owner private online quiz')
        ->and($privatePanel)->toContain('Owner private online quiz')
        ->and($privatePanel)->not->toContain('Other public online quiz');
});

it('renders saved reports for a hosted quiz session with rankings and question analytics', function () {
    $user = User::factory()->create();
    ['subject' => $subject, 'questions' => $questions, 'room_id' => $roomId] = createHostedQuizReportFixture($user);

    $this->actingAs($user)
        ->get('/uz/games/online-quiz/subjects/'.$subject->getKey().'/reports?session='.$roomId)
        ->assertOk()
        ->assertSee('PIN 654321')
        ->assertSee(__('online-quiz.manage.reports_all_sessions'))
        ->assertSee('Ali')
        ->assertSee('Vali')
        ->assertSee($questions[0]->question_text)
        ->assertSee($questions[1]->question_text);
});

it('lists only the options a two-option question had in its saved report', function () {
    $user = User::factory()->create();
    ['subject' => $subject, 'questions' => $questions, 'room_id' => $roomId] = createHostedQuizReportFixture($user);

    DB::table('online_quiz_room_question_stats')
        ->where('room_id', $roomId)
        ->where('question_index', 1)
        ->update([
            'question_options_snapshot' => json_encode(['1990', '1991'], JSON_THROW_ON_ERROR),
            'option_counts' => json_encode([0, 1], JSON_THROW_ON_ERROR),
        ]);

    $html = $this->actingAs($user)
        ->get('/uz/games/online-quiz/subjects/'.$subject->getKey().'/reports?session='.$roomId)
        ->assertOk()
        ->getContent();

    $document = new DOMDocument;
    @$document->loadHTML($html);
    $optionRows = static fn (string $questionText): int => (new DOMXPath($document))->query(
        '//article[.//h3[contains(normalize-space(.), "'.$questionText.'")]]//span[contains(@class, "h-8 w-8")]'
    )->length;

    expect($optionRows($questions[1]->question_text))->toBe(2)
        ->and($optionRows($questions[0]->question_text))->toBe(4);
});

it('shows only the sessions table until a specific report session is selected', function () {
    $user = User::factory()->create();
    ['subject' => $subject, 'questions' => $questions] = createHostedQuizReportFixture($user);

    $this->actingAs($user)
        ->get('/uz/games/online-quiz/subjects/'.$subject->getKey().'/reports')
        ->assertOk()
        ->assertSee('PIN 654321')
        ->assertDontSee(__('online-quiz.manage.reports_all_sessions'))
        ->assertDontSee($questions[0]->question_text)
        ->assertDontSee($questions[1]->question_text);
});

it('labels a session that ended on a host disconnect in the reader locale', function () {
    $user = User::factory()->create();
    ['subject' => $subject, 'room_id' => $roomId] = createHostedQuizReportFixture($user);

    DB::table('online_quiz_rooms')
        ->where('id', $roomId)
        ->update(['status' => 'host_disconnect_timeout']);

    $this->actingAs($user)
        ->get('/uz/games/online-quiz/subjects/'.$subject->getKey().'/reports')
        ->assertOk()
        ->assertSee(__('online-quiz.manage.reports_status_host_disconnect_timeout'))
        ->assertDontSee('Host disconnect timeout');
});

it('serves private online quiz question images for the owning host', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games/online-quiz/subjects', onlineQuizPayload())
        ->assertRedirect();

    $subject = OnlineQuizSubject::query()
        ->with(['questions' => fn ($query) => $query->orderBy('sort_order')->orderBy('id')])
        ->firstOrFail();

    $question = $subject->questions->firstOrFail();

    Storage::disk('local')->put('online-quiz/questions/demo-image.png', 'demo-image');

    $asset = MediaAsset::query()->create([
        'user_id' => $user->getKey(),
        'disk' => 'local',
        'path' => 'online-quiz/questions/demo-image.png',
        'original_name' => 'demo-image.png',
        'mime_type' => 'image/png',
        'size_bytes' => 10,
        'kind' => 'online-quiz-question-image',
    ]);

    $question->forceFill([
        'image_media_id' => $asset->getKey(),
    ])->save();

    $this->actingAs($user)
        ->get('/uz/images/'.$asset->uuid)
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png');
});

it('renders the public join page and authenticated live page in the standalone online quiz layout', function () {
    $user = User::factory()->create();

    $this->get('/uz/games/online-quiz/room')
        ->assertOk()
        ->assertSee('window.__ONLINE_QUIZ__', false)
        ->assertSee(__('online-quiz.live.join_page_title'))
        ->assertSee('oqConnState', false)
        ->assertSee('id="oqPlayerName"', false)
        ->assertSee('minlength="1"', false)
        ->assertSee('maxlength="24"', false)
        ->assertSee('id="oqJoinNameHint"', false)
        ->assertDontSee('app-shell-main', false);

    $this->actingAs($user)
        ->get('/uz/games/online-quiz/live?room=123456')
        ->assertOk()
        ->assertSee(__('online-quiz.live.page_title'))
        // The host subject picker is searchable so a capped catalog stays reachable.
        ->assertSee('id="oqHostSubjectSearch"', false)
        ->assertSee('id="oqHostSubjectHint"', false)
        ->assertSee(__('online-quiz.live.host_subject_search_placeholder'))
        ->assertSee('oqCreateRoomBtn', false)
        ->assertSee('oqRoom', false)
        ->assertSee('data-replay-room', false)
        ->assertDontSee('oqTimerBox', false)
        ->assertDontSee('app-shell-main', false);
});

it('prefills the join pin from either pin or room query parameters', function () {
    $this->get('/uz/games/online-quiz/room?pin=123456')
        ->assertOk()
        ->assertSee('value="123456"', false);

    $this->get('/uz/games/online-quiz/room?room=654321')
        ->assertOk()
        ->assertSee('value="654321"', false);
});

it('refuses to report a public switch that the question minimum turned back into private', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games/online-quiz/subjects', onlineQuizPayload([
            'visibility' => GameContentService::VISIBILITY_PRIVATE,
        ]))
        ->assertRedirect();

    $subject = OnlineQuizSubject::query()->firstOrFail();

    expect($subject->questions()->count())->toBeLessThan(GameContentService::PUBLIC_MIN_ITEMS);

    $this->actingAs($user)
        ->patchJson('/uz/games/online-quiz/subjects/'.$subject->getKey().'/visibility', [
            'visibility' => GameContentService::VISIBILITY_PUBLIC,
        ])
        ->assertStatus(422)
        ->assertJsonPath('data.visibility', GameContentService::VISIBILITY_PRIVATE)
        ->assertJsonPath('message', __('games.public_requires_min', [
            'min' => GameContentService::PUBLIC_MIN_ITEMS,
        ]));

    expect($subject->refresh()->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE);
});

it('confirms a public switch once the question minimum is met', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games/online-quiz/subjects', onlineQuizPayload([
            'visibility' => GameContentService::VISIBILITY_PRIVATE,
            'questions' => manyQuizQuestions(GameContentService::PUBLIC_MIN_ITEMS),
        ]))
        ->assertRedirect();

    $subject = OnlineQuizSubject::query()->firstOrFail();

    $this->actingAs($user)
        ->patchJson('/uz/games/online-quiz/subjects/'.$subject->getKey().'/visibility', [
            'visibility' => GameContentService::VISIBILITY_PUBLIC,
        ])
        ->assertOk()
        ->assertJsonPath('data.visibility', GameContentService::VISIBILITY_PUBLIC)
        ->assertJsonPath('message', __('games.messages.visibility_updated'));

    expect($subject->refresh()->visibility)->toBe(GameContentService::VISIBILITY_PUBLIC);
});

// An absent visibility fails closed to private, matching content_sets and
// saved_items; the builder form always submits the field, so this binds only
// internal callers and raw writes. Ten questions keep the post-save
// under-threshold demotion gate out of the way, so only the fallback decides.
it('creates a quiz subject as private when the payload omits visibility', function (): void {
    $user = User::factory()->create();
    $payload = onlineQuizPayload();
    unset($payload['visibility']);

    $payload['questions'] = collect(range(1, GameContentService::PUBLIC_MIN_ITEMS))
        ->map(fn (int $index): array => [
            'question_text' => 'Savol '.$index.'?',
            'option_a' => 'A',
            'option_b' => 'B',
            'option_c' => 'C',
            'option_d' => 'D',
            'correct_option' => 1,
            'time_limit_sec' => 20,
            'points' => 1000,
        ])
        ->all();

    $subject = app(\App\Services\Games\OnlineQuizService::class)->createSubject($user, $payload);

    expect($subject->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE);
});

it('keeps an orphaned question image file on disk when the enclosing update transaction rolls back', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games/online-quiz/subjects', onlineQuizPayload())
        ->assertRedirect();

    $subject = OnlineQuizSubject::query()
        ->with(['questions' => fn ($query) => $query->orderBy('sort_order')->orderBy('id')])
        ->firstOrFail();

    $questions = $subject->questions->values();
    $imagedQuestion = $questions->firstOrFail();

    $imagePath = 'online-quiz/questions/orphan-proof.png';
    Storage::disk('local')->put($imagePath, 'orphan-proof-bytes');

    $asset = MediaAsset::query()->create([
        'user_id' => $user->getKey(),
        'disk' => 'local',
        'path' => $imagePath,
        'original_name' => 'orphan-proof.png',
        'mime_type' => 'image/png',
        'size_bytes' => 18,
        'kind' => 'online-quiz-question-image',
    ]);

    $imagedQuestion->forceFill(['image_media_id' => $asset->getKey()])->save();

    // Drop the image from the imaged question so syncQuestions orphans the asset,
    // then abort the enclosing transaction the way updateSubject's own
    // DB::transaction would on a post-save failure. A DB rollback restores the
    // asset row, but a file physically unlinked inside the transaction can never
    // be restored — CR-03 defers the unlink to DB::afterCommit so the rollback
    // discards it. Assert on the file, the boundary the DB rows cannot prove.
    $payload = onlineQuizPayload([
        'questions' => $questions->map(function (OnlineQuizQuestion $question) use ($imagedQuestion): array {
            return [
                'question_id' => (int) $question->getKey(),
                'question_text' => (string) $question->question_text,
                'option_a' => (string) $question->option_a,
                'option_b' => (string) $question->option_b,
                'option_c' => (string) $question->option_c,
                'option_d' => (string) $question->option_d,
                'correct_option' => (int) $question->correct_option,
                'time_limit_sec' => (int) $question->time_limit_sec,
                'points' => (int) $question->points,
                'remove_image' => $question->getKey() === $imagedQuestion->getKey(),
            ];
        })->all(),
    ]);

    $service = app(\App\Services\Games\OnlineQuizService::class);

    try {
        DB::transaction(function () use ($service, $subject, $payload): void {
            $service->updateSubject($subject, OnlineQuizEdit::opened($subject, $payload));

            throw new \RuntimeException('force rollback after syncQuestions');
        });
    } catch (\RuntimeException $exception) {
        expect($exception->getMessage())->toBe('force rollback after syncQuestions');
    }

    expect(Storage::disk('local')->exists($imagePath))->toBeTrue()
        ->and(MediaAsset::query()->whereKey($asset->getKey())->exists())->toBeTrue();
});

it('renders the quiz builder when a question image lives on the CDN', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games/online-quiz/subjects', onlineQuizPayload())
        ->assertRedirect();

    $subject = OnlineQuizSubject::query()->with('questions')->firstOrFail();

    $asset = MediaAsset::query()->create([
        'user_id' => $user->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.Str::uuid(),
        'original_name' => 'question.png',
        'mime_type' => 'image/png',
        'size_bytes' => 10,
        'kind' => 'online-quiz-question-image',
        'metadata' => ['cdn' => ['uuid' => (string) Str::uuid()]],
    ]);

    $subject->questions->firstOrFail()->forceFill(['image_media_id' => $asset->getKey()])->save();

    $this->actingAs($user)
        ->get('/uz/games/online-quiz/subjects/'.$subject->getKey().'/edit')
        ->assertOk()
        ->assertSee('imagePreviewUrl\u0022:\u0022\\\\\\/uz\\\\\\/images\\\\\\/'.$asset->uuid, false);
});

it('saves a quiz subject in any content language the builder picker offers', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/uz/games/online-quiz/create')
        ->assertOk()
        ->assertSee(trim(json_encode('"code":"kk"', JSON_HEX_QUOT), '"'), false)
        ->assertSee(trim(json_encode('"code":"fr"', JSON_HEX_QUOT), '"'), false);

    $this->actingAs($user)
        ->post('/uz/games/online-quiz/subjects', onlineQuizPayload(['language' => 'kk']))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $subject = OnlineQuizSubject::query()->firstOrFail();
    expect($subject->language)->toBe('kk');

    $this->actingAs($user)
        ->put('/uz/games/online-quiz/subjects/'.$subject->getKey(), OnlineQuizEdit::opened($subject, onlineQuizPayload(['language' => 'fr'])))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($subject->fresh()->language)->toBe('fr');

    $this->actingAs($user)
        ->put('/uz/games/online-quiz/subjects/'.$subject->getKey(), onlineQuizPayload(['language' => 'xx']))
        ->assertSessionHasErrors('language');

    expect($subject->fresh()->language)->toBe('fr');
});

it('refuses to create a quiz subject in a language the picker does not offer', function (): void {
    $this->actingAs(User::factory()->create())
        ->post('/uz/games/online-quiz/subjects', onlineQuizPayload(['language' => 'xx']))
        ->assertSessionHasErrors('language');

    expect(OnlineQuizSubject::query()->count())->toBe(0);
});

it('builds quiz cover and question image urls under a site locale for a non-site content language', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games/online-quiz/subjects', onlineQuizPayload(['language' => 'kk']))
        ->assertRedirect();

    $subject = OnlineQuizSubject::query()->with('questions')->firstOrFail();
    $asset = fn (string $kind): MediaAsset => MediaAsset::query()->create([
        'user_id' => $user->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.Str::uuid(),
        'original_name' => 'image.png',
        'mime_type' => 'image/png',
        'size_bytes' => 10,
        'kind' => $kind,
        'metadata' => ['cdn' => ['uuid' => (string) Str::uuid()]],
    ]);

    $cover = $asset('online-quiz-subject-cover');
    $image = $asset('online-quiz-question-image');
    $subject->forceFill(['cover_media_id' => $cover->getKey()])->save();
    $subject->questions->firstOrFail()->forceFill(['image_media_id' => $image->getKey()])->save();

    $fresh = OnlineQuizSubject::query()->with(['coverMedia', 'questions.imageMedia', 'questions.subject'])->findOrFail($subject->getKey());

    expect($fresh->cover_url)->toBe('/uz/images/'.$cover->uuid)
        ->and($fresh->questions->firstOrFail()->image_url)->toBe('/uz/images/'.$image->uuid);
});

// O-397: the host session screen exists for a room. A signed-in host who typed
// the URL is sent to the question-set page; a guest keeps it, because it is the
// only Edu Quiz page a crawler can read.
it('returns a signed-in host from the bare session page to the question sets', function () {
    $this->actingAs(User::factory()->create())
        ->get('/uz/games/online-quiz/live')
        ->assertRedirect('/uz/games/online-quiz');
});

it('keeps the session page for a confirmed set, a room and a guest', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games/online-quiz/subjects', onlineQuizPayload())
        ->assertRedirect();

    $subject = OnlineQuizSubject::query()->firstOrFail();

    $this->actingAs($user)->get('/uz/games/online-quiz/live?subject='.$subject->getKey())->assertOk();
    $this->actingAs($user)->get('/uz/games/online-quiz/live?room=123456')->assertOk();
});

it('keeps the bare session page for a guest, which is the crawler', function () {
    $this->get('/uz/games/online-quiz/live')->assertOk();
});
