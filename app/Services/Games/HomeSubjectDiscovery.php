<?php

namespace App\Services\Games;

use App\Models\ContentSet;
use App\Models\EducationSubject;
use App\Support\DemoImage;
use App\Support\Localization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * The landing page's subject row and the sets behind it.
 *
 * A subject is offered only when it has something to open: a published public
 * set, or one of the tug-of-war demos, which the demo catalogue joins to a
 * subject through its `source` slug. Offering a subject that lists nothing is
 * the defect this class exists to prevent.
 */
class HomeSubjectDiscovery
{
    private const CACHE_TTL = [300, 1800];

    public const SET_LIMIT = 6;

    private const DEFAULT_DEMO = 'math';

    public function __construct(private readonly TugOfWarDemoCatalog $demos) {}

    /**
     * @return list<array{id: int, name: string, slug: string}>
     */
    public function subjects(string $locale): array
    {
        $locale = Localization::normalize($locale) ?? app()->getLocale();

        return Cache::flexible('home:subjects:'.$locale.':v1', self::CACHE_TTL, function () use ($locale): array {
            $withSets = $this->subjectIdsWithPublicSets();
            $demoSources = $this->demoSubjectSlugs();

            return EducationSubject::query()
                ->select(['id', 'slug', 'name', 'name_ru', 'name_en', 'name_de', 'name_es', 'sort_order', 'is_active'])
                ->where('is_active', true)
                ->get()
                ->filter(fn (EducationSubject $subject): bool => in_array((int) $subject->getKey(), $withSets, true)
                    || in_array((string) $subject->slug, $demoSources, true))
                ->sortBy(fn (EducationSubject $subject): array => [
                    (int) ($subject->sort_order ?? 0),
                    mb_strtolower($subject->localizedName($locale)),
                    (int) $subject->getKey(),
                ])
                ->values()
                ->map(fn (EducationSubject $subject): array => [
                    'id' => (int) $subject->getKey(),
                    'name' => $subject->localizedName($locale),
                    'slug' => (string) $subject->slug,
                ])
                ->all();
        });
    }

    /**
     * @return list<array{title: string, description: string, language: string, url: string, game: string, items: int, is_demo: bool, image: ?array<string, mixed>}>
     */
    public function sets(?int $subjectId, string $locale): array
    {
        $locale = Localization::normalize($locale) ?? app()->getLocale();

        $sets = $this->publicSets($subjectId, $locale);

        if ($sets !== [] || $subjectId === null) {
            return $sets;
        }

        return $this->demoSets($subjectId, $locale);
    }

    /**
     * The hero panel's entry: the demo of the subject the chip row has selected, so the
     * panel opens what the row points at, and a fixed demo when nothing is selected.
     *
     * @return array<string, mixed>|null
     */
    public function featuredDemo(?int $subjectId, string $locale): ?array
    {
        $locale = Localization::normalize($locale) ?? app()->getLocale();

        if ($subjectId !== null) {
            $demos = $this->demoSets($subjectId, $locale);

            if ($demos !== []) {
                return $demos[0];
            }
        }

        return collect($this->demos->catalog($locale))
            ->filter(fn (array $entry): bool => (string) ($entry['slug'] ?? '') === self::DEFAULT_DEMO)
            ->map(fn (array $entry): array => $this->demoCard($entry, $locale))
            ->first();
    }

    /**
     * @return list<int>
     */
    private function subjectIdsWithPublicSets(): array
    {
        return $this->publicSetsQuery()
            ->whereNotNull('subject_id')
            ->distinct()
            ->pluck('subject_id')
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function demoSubjectSlugs(): array
    {
        return collect($this->demos->catalog())
            ->map(fn (array $entry): string => (string) ($entry['source'] ?? ''))
            ->filter(fn (string $slug): bool => $slug !== '')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function publicSets(?int $subjectId, string $locale): array
    {
        return $this->publicSetsQuery()
            ->when($subjectId !== null, fn ($query) => $query->where('subject_id', $subjectId))
            ->orderByDesc('plays_count')
            ->orderByDesc('id')
            ->limit(self::SET_LIMIT)
            ->get(['id', 'uuid', 'title', 'description', 'language', 'config', 'items_count'])
            ->map(function (ContentSet $set) use ($locale): array {
                $gameKey = (string) (((array) $set->config)['game_key'] ?? GameContentService::GAME_TUG_OF_WAR);

                return [
                    'title' => (string) $set->title,
                    'description' => (string) $set->description,
                    'language' => $this->languageTag((string) $set->language),
                    'url' => route(
                        (string) config('games.supported_games.'.$gameKey.'.play_route_name', 'games.tug-of-war.play'),
                        ['locale' => $locale, 'contentSet' => $set->uuid],
                    ),
                    'game' => (string) __((string) config('games.supported_games.'.$gameKey.'.label', 'games.page_title')),
                    'items' => (int) $set->items_count,
                    'is_demo' => false,
                    'image' => null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function demoSets(int $subjectId, string $locale): array
    {
        $slug = (string) EducationSubject::query()->whereKey($subjectId)->value('slug');

        if ($slug === '') {
            return [];
        }

        return collect($this->demos->catalog($locale))
            ->filter(fn (array $entry): bool => (string) ($entry['source'] ?? '') === $slug)
            ->map(fn (array $entry): array => $this->demoCard($entry, $locale))
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private function demoCard(array $entry, string $locale): array
    {
        return [
            'title' => (string) $entry['title'],
            'description' => (string) $entry['description'],
            'language' => $this->languageTag((string) ($entry['language'] ?? 'UZ')),
            'url' => route('games.tug-of-war.demo.play', ['locale' => $locale, 'slug' => $entry['slug']]),
            'game' => (string) __((string) config('games.supported_games.'.GameContentService::GAME_TUG_OF_WAR.'.label', 'games.page_title')),
            'items' => (int) ($entry['questions_count'] ?? 0),
            'is_demo' => true,
            'badge' => (string) ($entry['badge'] ?? ''),
            'image' => DemoImage::for($entry, DemoImage::HOME_SIZES),
        ];
    }

    /**
     * @return Builder<ContentSet>
     */
    private function publicSetsQuery(): Builder
    {
        return ContentSet::query()
            ->where('type', GameContentService::SET_TYPE)
            ->where('status', 'published')
            ->where('visibility', GameContentService::VISIBILITY_PUBLIC);
    }

    /**
     * A set's content may be in any of 183 languages while the page declares one of
     * five interface locales, so the node that carries it is marked from the set's
     * own column (O-310).
     */
    private function languageTag(string $language): string
    {
        $tag = mb_strtolower(trim($language));

        return preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})*$/', $tag) === 1 ? $tag : '';
    }
}
