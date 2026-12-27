<?php

namespace App\Services\Maths;

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Services\Games\GameContentService;
use App\Services\Home\HomeCardPools;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class MathsGameButton
{
    private const LANGUAGE = 'uz';

    private const SUBJECT_CODE = 'matematika';

    private const ROUTES = [
        GameContentService::GAME_TUG_OF_WAR => 'games.tug-of-war.play',
        GameContentService::GAME_JEOPARDY => 'games.jeopardy.play',
    ];

    public function __construct(private readonly HomeCardPools $pools) {}

    /**
     * @param  array<string, mixed>  $game
     * @return array{url: string, label: string}
     */
    public function resolve(array $game, int $grade): array
    {
        $source = (string) ($game['source'] ?? '');
        $key = (string) ($game['game'] ?? GameContentService::GAME_TUG_OF_WAR);
        $set = isset(self::ROUTES[$key]) ? $this->set($key, $source, (int) ($game['questions'] ?? 0), $grade) : null;

        if ($set !== null) {
            return [
                'url' => route(self::ROUTES[$key], ['locale' => self::LANGUAGE, 'contentSet' => $set]),
                'label' => (string) ($game['label'] ?? ''),
            ];
        }

        if (Cache::add('maths:game-set-unavailable:'.$source, true, now()->addHour())) {
            Log::warning('maths.game_set_unavailable', ['source' => $source, 'grade' => $grade]);
        }

        return [
            'url' => route('games.tug-of-war.demo.play', ['locale' => self::LANGUAGE, 'slug' => 'math']),
            'label' => (string) __('maths.game.general'),
        ];
    }

    private function set(string $key, string $source, int $questions, int $grade): ?ContentSet
    {
        if ($source === '') {
            return null;
        }

        $sets = $this->pools->offerable($key, self::LANGUAGE, [$source])
            ->with('subject:id,code')
            ->limit(2)
            ->get(['id', 'uuid', 'subject_id', 'grade_id', 'config', 'items_count']);
        $set = $sets->count() === 1 ? $sets->first() : null;

        if ($set === null || $set->subject?->code !== self::SUBJECT_CODE || $set->items_count !== $questions) {
            return null;
        }

        $numbers = EducationGrade::query()
            ->whereIn('id', $set->selectedGradeIds())
            ->pluck('number')
            ->map(fn (mixed $number): int => (int) $number)
            ->all();

        $held = $key === GameContentService::GAME_JEOPARDY ? in_array($grade, $numbers, true) : $numbers === [$grade];

        return $held ? $set : null;
    }
}
