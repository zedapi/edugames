<?php

namespace App\Http\Controllers\Concerns;

use App\Models\EducationGrade;
use App\Models\EducationSubject;
use Illuminate\Support\Facades\Cache;

trait GameControllerHelpers
{
    private function educationCatalog(): array
    {
        $locale = app()->getLocale();

        return Cache::flexible('games:education-catalog:'.$locale.':v5', [300, 1800], function () use ($locale): array {
            $grades = EducationGrade::query()
                ->select(['id', 'name', 'name_ru', 'number', 'code', 'sort_order'])
                ->get()
                ->sortBy(fn (EducationGrade $grade): array => [
                    $this->gradeSortNumber($grade),
                    (int) ($grade->sort_order ?? 0),
                    (int) $grade->getKey(),
                ])
                ->filter(fn (EducationGrade $grade): bool => $this->gradeSortNumber($grade) <= 11)
                ->unique(fn (EducationGrade $grade): int => $this->gradeSortNumber($grade))
                ->values()
                ->map(fn (EducationGrade $grade): array => [
                    'id' => (int) $grade->getKey(),
                    'name' => $grade->localizedName($locale),
                    // Compact chip label — the plain grade number (0–11) without
                    // the "-sinf" suffix. Display only; the submitted value stays id.
                    'number' => (string) $this->gradeSortNumber($grade),
                ])
                ->all();

            $subjects = EducationSubject::query()
                ->select(['id', 'name', 'name_ru', 'name_en', 'name_de', 'name_es', 'grade_id', 'sort_order'])
                ->with('grades:id')
                ->get()
                ->sortBy(fn (EducationSubject $subject): array => [
                    (int) ($subject->sort_order ?? 0),
                    mb_strtolower($subject->localizedName($locale)),
                    (int) $subject->getKey(),
                ])
                ->values()
                ->map(fn (EducationSubject $subject): array => [
                    'id' => (int) $subject->getKey(),
                    'name' => $subject->localizedName($locale),
                    'grade_id' => $subject->grade_id ? (int) $subject->grade_id : null,
                    'grade_ids' => $subject->grades
                        ->pluck('id')
                        ->map(fn ($id): int => (int) $id)
                        ->values()
                        ->all(),
                ])
                ->all();

            $subjects[] = [
                'id' => 'other',
                'name' => __('games.other_subject'),
                'grade_id' => null,
                'grade_ids' => [],
                'is_fallback' => true,
            ];

            return [
                'grades' => $grades,
                'subjects' => $subjects,
            ];
        });
    }

    private function gradeSortNumber(EducationGrade $grade): int
    {
        foreach ([$grade->number, $grade->code, $grade->name] as $candidate) {
            if (is_numeric($candidate)) {
                return (int) $candidate;
            }

            if (is_string($candidate) && preg_match('/\d+/', $candidate, $matches) === 1) {
                return (int) $matches[0];
            }
        }

        return PHP_INT_MAX;
    }

    private function hubRouteName(string $gameKey): string
    {
        return (string) config('games.supported_games.'.$gameKey.'.hub_route_name', 'games.tug-of-war.hub');
    }

    private function playRouteName(string $gameKey): string
    {
        return (string) config('games.supported_games.'.$gameKey.'.play_route_name', 'games.tug-of-war.play');
    }

    private function gameMeta(string $gameKey): array
    {
        $game = (array) config('games.supported_games.'.$gameKey, []);
        $hubRouteName = $this->hubRouteName($gameKey);
        $playRouteName = $this->playRouteName($gameKey);

        return [
            'key' => $gameKey,
            'label' => __((string) ($game['label'] ?? 'games.tug_of_war_hub_title')),
            'description' => __((string) ($game['description'] ?? 'games.tug_of_war_description')),
            'image' => asset((string) ($game['image'] ?? 'images/games/b12d909c-863c-54ce-8bbb-5a06231abc40.webp')),
            'hub_route_name' => $hubRouteName,
            'play_route_name' => $playRouteName,
            'hub_url' => route($hubRouteName, ['locale' => app()->getLocale()]),
        ];
    }
}
