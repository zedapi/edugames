<?php

namespace App\Services\Maths;

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Services\Games\GameContentService;
use App\Services\Games\GamePlayStatsService;
use App\Services\Games\OfficialSetImporter;
use App\Services\Home\HomeCardPools;
use Illuminate\Database\Eloquent\Collection;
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

    public function __construct(
        private readonly HomeCardPools $pools,
        private readonly GamePlayStatsService $stats,
    ) {}

    /**
     * @param  array<string, mixed>  $game
     * @return array{url: string, label: string}
     */
    public function resolve(array $game, int $grade, string $language = self::LANGUAGE): array
    {
        return $this->button($game, $grade, $this->sets([[$game, $grade]], $language)[0], $language);
    }

    /**
     * @param  list<array{0: array<string, mixed>, 1: int}>  $asked
     * @return list<array{url: string, label: string, questions: int|null, plays: int|null}>
     */
    public function resolveMany(array $asked): array
    {
        $sets = $this->sets($asked);

        foreach (collect($sets)->filter()->groupBy(fn (ContentSet $set): string => (string) $set->config['game_key']) as $key => $found) {
            $this->stats->mergePendingCounts($found, (string) $key);
        }

        return array_map(fn (array $one, ?ContentSet $set): array => [
            ...$this->button($one[0], $one[1], $set),
            'questions' => $set?->items_count,
            'plays' => $set === null ? null : (int) $set->getAttribute('display_plays_count'),
        ], $asked, $sets);
    }

    /**
     * @param  array<string, mixed>  $game
     * @return array{url: string, label: string}
     */
    private function button(array $game, int $grade, ?ContentSet $set, string $language = self::LANGUAGE): array
    {
        if ($set !== null) {
            return [
                'url' => route(self::ROUTES[$this->key($game)], ['locale' => $language, 'contentSet' => $set]),
                'label' => (string) ($game['label'] ?? ''),
            ];
        }

        $source = (string) ($game['source'] ?? '');

        if (Cache::add('maths:game-set-unavailable:'.$source, true, now()->addHour())) {
            Log::warning('maths.game_set_unavailable', ['source' => $source, 'grade' => $grade]);
        }

        return [
            'url' => route('games.tug-of-war.demo.play', ['locale' => $language, 'slug' => 'math']),
            'label' => (string) __('maths.game.general'),
        ];
    }

    /**
     * @param  list<array{0: array<string, mixed>, 1: int}>  $asked
     * @return list<ContentSet|null>
     */
    private function sets(array $asked, string $language = self::LANGUAGE): array
    {
        $sources = [];

        foreach ($asked as [$game]) {
            $source = (string) ($game['source'] ?? '');

            if ($source !== '' && isset(self::ROUTES[$this->key($game)])) {
                $sources[$this->key($game)][$source] = $source;
            }
        }

        $found = new Collection;

        foreach ($sources as $key => $names) {
            $found = $found->concat($this->pools->offerable($key, $language, array_values($names))
                ->get(['id', 'uuid', 'subject_id', 'grade_id', 'config', 'items_count', 'plays_count']));
        }

        $found->load('subject:id,code');
        $gradeIds = $found->flatMap(fn (ContentSet $set): array => $set->selectedGradeIds())->unique()->values();
        $numbers = $gradeIds->isEmpty() ? collect() : EducationGrade::query()->whereIn('id', $gradeIds)->pluck('number', 'id');

        return array_map(function (array $one) use ($found, $numbers): ?ContentSet {
            [$game, $grade] = $one;
            $key = $this->key($game);
            $source = (string) ($game['source'] ?? '');
            $same = $source === '' ? collect() : $found->filter(fn (ContentSet $set): bool => $set->config['game_key'] === $key
                && in_array($source, [$set->config[OfficialSetImporter::SOURCE_KEY] ?? null, $set->uuid], true));
            $set = $same->count() === 1 ? $same->first() : null;

            if ($set === null || $set->subject?->code !== self::SUBJECT_CODE || $set->items_count !== (int) ($game['questions'] ?? 0)) {
                return null;
            }

            $held = $numbers->only($set->selectedGradeIds())->map(fn (mixed $number): int => (int) $number)->values()->all();

            return ($key === GameContentService::GAME_JEOPARDY ? in_array($grade, $held, true) : $held === [$grade]) ? $set : null;
        }, $asked);
    }

    /**
     * @param  array<string, mixed>  $game
     */
    private function key(array $game): string
    {
        return (string) ($game['game'] ?? GameContentService::GAME_TUG_OF_WAR);
    }
}
