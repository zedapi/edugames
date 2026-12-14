<?php

namespace Tests\Support;

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Games\GameContentService;

/**
 * Builds a real, validation-passing content set for any of the seven
 * content-set games, so a test can exercise a game without hand-rolling the
 * payload each time. Sets are sized past PUBLIC_MIN_ITEMS where the game
 * allows it.
 */
final class GameSetFactory
{
    /**
     * Sorted key list of a payload row, so a test can assert the exact shape a
     * play screen is fed without depending on key order.
     *
     * @return list<string>
     */
    public static function shapeOf(array $row): array
    {
        $keys = array_keys($row);
        sort($keys);

        return $keys;
    }

    /**
     * Recursive key signature of a payload, ignoring values and list length.
     * Comparing a projected payload's signature with the native one catches a
     * projector that silently omits a key a play screen depends on — the class
     * of defect that `toHaveKeys` (a subset check) lets through.
     */
    public static function signatureOf(mixed $value, int $depth = 0): mixed
    {
        if (! is_array($value) || $depth > 4) {
            return get_debug_type($value);
        }

        if ($value === []) {
            return 'list';
        }

        if (array_is_list($value)) {
            return ['[]' => self::signatureOf($value[0], $depth + 1)];
        }

        $signature = [];

        foreach ($value as $key => $item) {
            $signature[$key] = self::signatureOf($item, $depth + 1);
        }

        ksort($signature);

        return $signature;
    }

    public static function create(User $owner, string $gameKey, array $overrides = []): ContentSet
    {
        self::exemptFromGameSetQuota($owner);

        $before = (int) ContentSet::query()->max('id');

        test()->actingAs($owner)
            ->post('/uz/games', self::payload($gameKey, $overrides))
            ->assertRedirect()
            ->assertSessionMissing('error');

        return ContentSet::query()
            ->where('id', '>', $before)
            ->latest('id')
            ->with('items.options')
            ->firstOrFail();
    }

    /**
     * A fixture is not a billing case. The route meters `game_set` per surface
     * on the free plan, and a refusal is answered with a redirect back, so an
     * unguarded factory returned the previous set and fed a wrong fixture to an
     * unrelated assertion. `GameSetQuotaTest` posts this route directly to cover
     * the quota itself.
     */
    private static function exemptFromGameSetQuota(User $owner): void
    {
        app(FreeSubscriptionService::class)->ensure($owner);
        $owner->unsetRelation('activeSubscription');
        $owner->activeSubscription()->update(['legacy_unlimited_game_sets' => true]);
        $owner->unsetRelation('activeSubscription');
    }

    public static function payload(string $gameKey, array $overrides = []): array
    {
        $payload = match ($gameKey) {
            GameContentService::GAME_MATCH_PAIRS => self::matchPairs(),
            GameContentService::GAME_GROUPING => self::grouping(),
            GameContentService::GAME_JEOPARDY => self::jeopardy(),
            GameContentService::GAME_TICKETS => self::tickets(),
            GameContentService::GAME_TRUE_FALSE => self::trueFalse(),
            default => self::choiceQuiz($gameKey),
        };

        return array_replace($payload, $overrides);
    }

    private static function base(string $gameKey, string $title): array
    {
        $gradeId = EducationGrade::query()->value('id');

        return [
            'game_key' => $gameKey,
            'title' => $title,
            'description' => 'QA to\'plami: sinov uchun tayyorlangan savollar to\'plami.',
            'language' => 'uz',
            'grade_id' => $gradeId,
            'grade_ids' => [$gradeId],
            'subject_id' => 'other',
            'visibility' => GameContentService::VISIBILITY_PRIVATE,
        ];
    }

    private static function choiceQuiz(string $gameKey): array
    {
        return self::base($gameKey, 'Variantli savol to\'plami') + [
            'questions' => array_map(fn (int $i): array => [
                'type' => 'test',
                'prompt' => sprintf('QA-PROMPT-%02d', $i),
                'correct_option' => 0,
                'options' => [
                    ['text' => sprintf('QA-CORRECT-%02d', $i)],
                    ['text' => sprintf('QA-WRONG-A-%02d', $i)],
                    ['text' => sprintf('QA-WRONG-B-%02d', $i)],
                    ['text' => sprintf('QA-WRONG-C-%02d', $i)],
                ],
            ], range(1, 10)),
        ];
    }

    private static function trueFalse(): array
    {
        return self::base(GameContentService::GAME_TRUE_FALSE, 'To\'g\'ri-noto\'g\'ri to\'plami') + [
            'questions' => array_map(fn (int $i): array => [
                'type' => 'yes_no',
                'prompt' => sprintf('QA-STATEMENT-%02d', $i),
                'correct_bool' => $i % 2 === 0,
            ], range(1, 10)),
        ];
    }

    private static function matchPairs(): array
    {
        return self::base(GameContentService::GAME_MATCH_PAIRS, 'Juftlik to\'plami') + [
            'questions' => array_map(fn (int $i): array => [
                'left_type' => 'text',
                'left_text' => sprintf('QA-LEFT-%02d', $i),
                'right_type' => 'text',
                'right_text' => sprintf('QA-RIGHT-%02d', $i),
            ], range(1, 10)),
        ];
    }

    private static function grouping(): array
    {
        return self::base(GameContentService::GAME_GROUPING, 'Guruhlash to\'plami') + [
            'groups' => [
                ['key' => 'domestic', 'name' => 'QA-GROUP-DOMESTIC', 'color' => 'emerald'],
                ['key' => 'wild', 'name' => 'QA-GROUP-WILD', 'color' => 'amber'],
            ],
            'questions' => array_map(fn (int $i): array => [
                'group_key' => $i <= 5 ? 'domestic' : 'wild',
                'type' => 'text',
                'text' => sprintf('QA-ELEMENT-%02d', $i),
            ], range(1, 10)),
        ];
    }

    private static function jeopardy(): array
    {
        $categories = ['Tarix', 'Geografiya', 'Matematika', 'Biologiya'];
        $questions = [];

        foreach ($categories as $category) {
            foreach ([1, 2, 3] as $level) {
                $questions[] = [
                    'category' => $category,
                    'points' => $level * 100,
                    'content_type' => 'text',
                    'prompt' => 'QA-PROMPT-'.$category.'-'.$level,
                    'answer' => 'QA-ANSWER-'.$category.'-'.$level,
                ];
            }
        }

        return self::base(GameContentService::GAME_JEOPARDY, 'Jeopardy taxtasi') + [
            'board_rows' => 3,
            'point_step' => 100,
            'categories' => $categories,
            'questions' => $questions,
        ];
    }

    private static function tickets(): array
    {
        return self::base(GameContentService::GAME_TICKETS, 'Bilet to\'plami') + [
            'questions' => array_map(fn (int $i): array => [
                'ticket' => $i <= 5 ? 1 : 2,
                'question' => sprintf('QA-QUESTION-%02d', $i),
                'answer' => sprintf('QA-ANSWER-%02d', $i),
            ], range(1, 10)),
        ];
    }
}
