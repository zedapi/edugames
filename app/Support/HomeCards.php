<?php

namespace App\Support;

use App\Services\Home\HomeCardContext;
use App\Services\Home\HomeCardContexts;
use App\Services\Home\HomeCardDeal;
use App\Services\Home\HomeCardExperiment;
use App\Services\Home\HomeCardPools;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * @phpstan-import-type OfferedSet from HomeCardPools
 *
 * @phpstan-type HomeCard array{key: string, label: string|null, name: string, text: string, url: string, image: array{src: string, srcset: string, sizes: string, width: int, height: int}|null, button: string, target: string}
 */
class HomeCards
{
    public const DEMOS = [
        'math' => ['slug' => 'math', 'image' => 'images/games/tug-of-war-demo/97566b1a-b527-58eb-bd65-fa2effb533c5-textless.png'],
        'english' => ['slug' => 'en', 'image' => 'images/games/tug-of-war-demo/50b902c6-afc8-55d4-bdfa-ff5f0be4157f-textless.png'],
        'russian' => ['slug' => 'ru', 'image' => 'images/games/tug-of-war-demo/5645d9e1-4fde-5ddb-8aca-0fc4a7006734-textless.png'],
        'native' => ['slug' => 'uz', 'image' => 'images/games/tug-of-war-demo/fb6fd98d-3da1-5f8a-92c5-01743153d518-textless.png'],
        'biology' => ['slug' => 'biology', 'image' => 'images/games/tug-of-war-demo/48f3b785-a6e7-5e4c-b71e-7337de3bc7d1-textless.png'],
        'chemistry' => ['slug' => 'chemistry', 'image' => 'images/games/tug-of-war-demo/3cce64b0-4a6c-5e2c-a730-ebe01cd4c69f-textless.png'],
        'physics' => ['slug' => 'physics', 'image' => 'images/games/tug-of-war-demo/5d8362fa-837e-50a0-9154-4f91076e4324-textless.png'],
        'history' => ['slug' => 'history', 'image' => 'images/games/tug-of-war-demo/1d4174a6-53eb-583f-bf75-d65bb64c242c-textless.png'],
        'geography' => ['slug' => 'geography', 'image' => 'images/games/tug-of-war-demo/c723d4b7-16ae-5a92-8bb0-3c9a4060d669-textless.png'],
        'informatics' => ['slug' => 'informatics', 'image' => 'images/games/tug-of-war-demo/dff58d6a-f30a-5837-a8cf-64119a14256d-textless.png'],
        'literature' => ['slug' => 'literature', 'image' => 'images/games/tug-of-war-demo/5f1df209-9eb9-5e75-8132-e55e913e7d89-textless.png'],
        'turkish' => ['slug' => 'tr', 'image' => 'images/games/tug-of-war-demo/a8cf034d-745f-5d7b-a6e3-05b0f344bb39-textless.png'],
    ];

    private const OLD_GAMES_LIST = [
        'tug_math',
        'true_false_math',
        'odd_one_out_math',
        'jeopardy_math',
        'colors',
        'tug_english',
        'true_false_english',
        'odd_one_out_english',
        'jeopardy_english',
        'tug_history',
        'tug_biology',
        'tug_informatics',
    ];

    private const ENGLISH_IMAGES = [
        'true_false' => 'images/games/english-true-false.webp',
        'odd_one_out' => 'images/games/english-odd-one-out.webp',
        'jeopardy' => 'images/games/english-jeopardy.webp',
    ];

    private const SUBSTITUTES = ['chemistry', 'geography', 'literature', 'physics', 'russian', 'native', 'turkish', 'english', 'history', 'biology', 'informatics'];

    private const DEMO_PREFIX = 'tug_';

    private const FAILURE_LOG_TTL_SECONDS = 3600;

    public function __construct(
        private readonly HomeCardExperiment $experiment,
        private readonly HomeCardPools $pools,
        private readonly HomeCardContexts $contexts,
        private readonly HomeCardDeal $deal,
    ) {}

    /**
     * @return list<string>
     */
    public static function keysFor(string $variant): array
    {
        return in_array($variant, [HomeCardExperiment::GAMES_FIXED, HomeCardExperiment::GAMES_RANDOM], true)
            ? self::OLD_GAMES_LIST
            : array_map(fn (string $subject): string => self::DEMO_PREFIX.$subject, array_keys(self::DEMOS));
    }

    public static function gameFor(string $cardKey): ?string
    {
        if (str_starts_with($cardKey, self::DEMO_PREFIX)) {
            return 'tug_of_war';
        }

        return preg_match('/\A(true_false|odd_one_out|jeopardy|baraban)_(?:math|other)\z/', $cardKey, $matches) === 1 ? $matches[1] : null;
    }

    /**
     * @return array{variant: string|null, cards: list<HomeCard>, substitutions: list<string>, context: string|null, day: string|null, daily: bool, subjects: list<array{name: string, url: string}>}
     */
    public function forRequest(Request $request): array
    {
        $locale = app()->getLocale();

        if ($this->experiment->isDaily()) {
            try {
                return $this->dailyPage($request, $locale);
            } catch (Throwable $exception) {
                $this->reportFailure($exception);
            }
        }

        return [
            'variant' => null,
            'cards' => $this->subjectCards($locale),
            'substitutions' => [],
            'context' => null,
            'day' => null,
            'daily' => false,
            'subjects' => [],
        ];
    }

    /**
     * @return array{variant: string|null, cards: list<HomeCard>, substitutions: list<string>, context: string|null, day: string|null, daily: bool, subjects: list<array{name: string, url: string}>}
     */
    private function dailyPage(Request $request, string $locale): array
    {
        $today = HomeCardContext::today();
        $browserHash = $this->experiment->browserHashFor($request);
        $seed = $browserHash === null ? HomeCardDeal::PUBLIC_SEED : hash('sha256', 'home-cards|deal|'.$browserHash.'|'.$today);
        $offered = $this->pools->offered($locale);
        $dealt = $this->deal->deal($this->poolsFor($locale), $offered, self::SUBSTITUTES, $seed);
        $cards = array_map(
            fn (array $card): array => $card['set'] === null
                ? $this->labelledDemoCard(substr($card['key'], strlen(self::DEMO_PREFIX)), $locale)
                : $this->setCard($card['key'], $card['set'], $offered[$card['set']], $locale),
            $dealt['cards'],
        );
        $page = [
            'variant' => null,
            'cards' => $cards,
            'substitutions' => $dealt['substitutions'],
            'context' => null,
            'day' => null,
            'daily' => true,
            'subjects' => $this->subjectLinks($locale),
        ];
        $bindingHash = $this->experiment->bindingHashFor($request);

        if ($bindingHash === null) {
            return $page;
        }

        $context = new HomeCardContext(
            HomeCardExperiment::FIVE_GAMES,
            $today,
            $locale,
            bin2hex(random_bytes(8)),
            array_map(fn (array $card): array => [$card['key'], $card['target']], $cards),
            $dealt['substitutions'],
        );

        return [
            ...$page,
            'variant' => $context->variant,
            'context' => $this->contexts->issue($context, $bindingHash),
            'day' => $context->day,
        ];
    }

    /**
     * @return array<string, array<string, list<string>>>
     */
    private function poolsFor(string $locale): array
    {
        $pools = [];

        foreach ((array) config('home.cards.pools', []) as $game => $topics) {
            foreach ((array) $topics as $topic => $languages) {
                $pools[(string) $game][(string) $topic] = array_values((array) ($languages[$locale] ?? []));
            }
        }

        return $pools;
    }

    /**
     * @return list<array{name: string, url: string}>
     */
    private function subjectLinks(string $locale): array
    {
        return array_values(array_map(
            fn (string $subject): array => [
                'name' => __('home.subjects.items.'.$subject.'.name'),
                'url' => $this->demoUrl($subject, $locale),
            ],
            array_diff(array_keys(self::DEMOS), ['math']),
        ));
    }

    /**
     * @return list<HomeCard>
     */
    private function subjectCards(string $locale): array
    {
        return array_map(
            fn (string $subject): array => $this->demoCard($subject, $locale),
            array_keys(self::DEMOS),
        );
    }

    /**
     * @return HomeCard
     */
    private function demoCard(string $subject, string $locale): array
    {
        $demo = self::DEMOS[$subject];

        return [
            'key' => self::DEMO_PREFIX.$subject,
            'label' => null,
            'name' => __('home.subjects.items.'.$subject.'.name'),
            'text' => __('home.subjects.items.'.$subject.'.text'),
            'url' => $this->demoUrl($subject, $locale),
            'image' => DemoImage::for($demo, DemoImage::HOME_SIZES),
            'button' => __('games.play_tug_of_war'),
            'target' => $demo['slug'],
        ];
    }

    private function demoUrl(string $subject, string $locale): string
    {
        return route('games.tug-of-war.demo.play', ['locale' => $locale, 'slug' => self::DEMOS[$subject]['slug']]);
    }

    /**
     * @return HomeCard
     */
    private function labelledDemoCard(string $subject, string $locale): array
    {
        $card = $this->demoCard($subject, $locale);
        $label = __((string) config('games.supported_games.tug_of_war.label'));

        return [...$card, 'label' => $label, 'name' => $card['name'].': '.$label];
    }

    /**
     * @param  OfferedSet  $set
     * @return HomeCard
     */
    private function setCard(string $key, string $identifier, array $set, string $locale): array
    {
        $gameKey = (string) self::gameFor($key);
        $game = (array) config('games.supported_games.'.$gameKey);

        return [
            'key' => $key,
            'label' => __((string) $game['label']),
            'name' => $set['title'],
            'text' => __('home.cards.'.$gameKey),
            'url' => route((string) $game['play_route_name'], ['locale' => $locale, 'contentSet' => $set['uuid']]),
            'image' => $set['image'] === null
                ? $this->fallbackImage($key, $identifier, (string) $game['image'], $locale)
                : [...$set['image'], 'sizes' => DemoImage::HOME_SIZES],
            'button' => __('games.play'),
            'target' => $set['uuid'],
        ];
    }

    /**
     * @return array{src: string, srcset: string, sizes: string, width: int, height: int}
     */
    private function fallbackImage(string $key, string $identifier, string $gameImage, string $locale): array
    {
        $own = 'images/home-cards/'.str_replace('math-'.$locale.'-', 'math-', $identifier).'.webp';

        if (is_file(public_path($own))) {
            return $this->catalogueImage($own);
        }

        $english = $locale === 'en' && str_ends_with($key, '_other') ? (self::ENGLISH_IMAGES[self::gameFor($key)] ?? null) : null;

        return $this->catalogueImage($english ?? $gameImage);
    }

    /**
     * @return array{src: string, srcset: string, sizes: string, width: int, height: int}
     */
    private function catalogueImage(string $path): array
    {
        [$width, $height] = (array) getimagesize(public_path($path));

        return [
            'src' => asset($path),
            'srcset' => '',
            'sizes' => DemoImage::HOME_SIZES,
            'width' => (int) $width,
            'height' => (int) $height,
        ];
    }

    private function reportFailure(Throwable $exception): void
    {
        if ($this->failureLoggedRecently()) {
            return;
        }

        try {
            Log::warning('home_cards.failed', SafeExternalFailure::context($exception));
        } catch (Throwable) {
        }
    }

    private function failureLoggedRecently(): bool
    {
        try {
            return ! Cache::add('home-cards:failed', true, self::FAILURE_LOG_TTL_SECONDS)
                && Cache::has('home-cards:failed');
        } catch (Throwable) {
            return false;
        }
    }
}
