<?php

namespace App\Support;

use App\Services\Home\HomeCardContext;
use App\Services\Home\HomeCardContexts;
use App\Services\Home\HomeCardExperiment;
use App\Services\Home\HomeCardPools;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * @phpstan-type HomeCard array{key: string, name: string, text: string, url: string, image: array{src: string, srcset: string, sizes: string, width: int, height: int}|null, button: string, target: string}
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

    private const MIXED = [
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

    private const POOL_SUBJECTS = [
        'true_false_math' => 'math',
        'odd_one_out_math' => 'math',
        'jeopardy_math' => 'math',
        'true_false_english' => 'english',
        'odd_one_out_english' => 'english',
        'jeopardy_english' => 'english',
    ];

    private const POOL_IMAGES = [
        'true_false_english' => 'images/games/english-true-false.webp',
        'odd_one_out_english' => 'images/games/english-odd-one-out.webp',
        'jeopardy_english' => 'images/games/english-jeopardy.webp',
    ];

    private const SUBSTITUTES = ['chemistry', 'geography', 'literature', 'physics', 'russian', 'native', 'turkish'];

    private const DEMO_PREFIX = 'tug_';

    private const FAILURE_LOG_TTL_SECONDS = 3600;

    public function __construct(
        private readonly HomeCardExperiment $experiment,
        private readonly HomeCardPools $pools,
        private readonly HomeCardContexts $contexts,
    ) {}

    /**
     * @return list<string>
     */
    public static function keysFor(string $variant): array
    {
        return in_array($variant, [HomeCardExperiment::GAMES_FIXED, HomeCardExperiment::GAMES_RANDOM], true)
            ? self::MIXED
            : array_map(fn (string $subject): string => self::DEMO_PREFIX.$subject, array_keys(self::DEMOS));
    }

    public static function gameFor(string $cardKey): ?string
    {
        if (str_starts_with($cardKey, self::DEMO_PREFIX)) {
            return 'tug_of_war';
        }

        if ($cardKey === 'colors') {
            return 'colors';
        }

        $game = config('home.cards.pools.'.$cardKey.'.game');

        return is_string($game) ? $game : null;
    }

    /**
     * @return array{variant: string|null, cards: list<HomeCard>, substitutions: list<string>, context: string|null, day: string|null}
     */
    public function forRequest(Request $request): array
    {
        $locale = app()->getLocale();

        try {
            $bindingHash = $this->experiment->bindingHashFor($request);

            if ($bindingHash !== null) {
                return $this->forBrowser($bindingHash, $locale);
            }
        } catch (Throwable $exception) {
            $this->reportFailure($exception);
        }

        return ['variant' => null, 'cards' => $this->subjectCards($locale), 'substitutions' => [], 'context' => null, 'day' => null];
    }

    /**
     * @return array{variant: string, cards: list<HomeCard>, substitutions: list<string>, context: string, day: string}
     */
    private function forBrowser(string $bindingHash, string $locale): array
    {
        $now = now()->toImmutable();
        $variant = $this->experiment->variantFor($bindingHash);
        $substitutions = [];
        $cards = in_array($variant, [HomeCardExperiment::GAMES_FIXED, HomeCardExperiment::GAMES_RANDOM], true)
            ? $this->mixedCards($locale, $substitutions)
            : $this->subjectCards($locale);

        if (in_array($variant, [HomeCardExperiment::SUBJECTS_RANDOM, HomeCardExperiment::GAMES_RANDOM], true)) {
            $order = $this->experiment->orderFor($bindingHash, $now, count($cards));
            $cards = array_map(fn (int $position): array => $cards[$position], $order);
        }

        $context = new HomeCardContext(
            $variant,
            $now->format(HomeCardContext::DAY_FORMAT),
            $locale,
            bin2hex(random_bytes(8)),
            array_map(fn (array $card): array => [$card['key'], $card['target']], $cards),
            $substitutions,
        );

        return [
            'variant' => $variant,
            'cards' => $cards,
            'substitutions' => $substitutions,
            'context' => $this->contexts->issue($context, $bindingHash),
            'day' => $context->day,
        ];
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
     * @param  list<string>  $substitutions
     * @return list<HomeCard>
     */
    private function mixedCards(string $locale, array &$substitutions): array
    {
        $substitutes = self::SUBSTITUTES;
        $cards = [];

        foreach (self::MIXED as $key) {
            if ($key === 'colors') {
                $cards[] = $this->colorsCard($locale);

                continue;
            }

            if (str_starts_with($key, self::DEMO_PREFIX)) {
                $cards[] = $this->mixedDemoCard(substr($key, strlen(self::DEMO_PREFIX)), $locale);

                continue;
            }

            $language = self::POOL_SUBJECTS[$key] === 'english' ? 'en' : $locale;
            $uuids = $this->pools->offered($key, $language);

            if ($uuids === []) {
                $substitutions[] = $key;
                $cards[] = $this->mixedDemoCard(array_shift($substitutes), $locale);

                continue;
            }

            $cards[] = $this->poolCard($key, $language, $uuids[random_int(0, count($uuids) - 1)]);
        }

        return $cards;
    }

    /**
     * @return HomeCard
     */
    private function demoCard(string $subject, string $locale): array
    {
        $demo = self::DEMOS[$subject];

        return [
            'key' => self::DEMO_PREFIX.$subject,
            'name' => __('home.subjects.items.'.$subject.'.name'),
            'text' => __('home.subjects.items.'.$subject.'.text'),
            'url' => route('games.tug-of-war.demo.play', ['locale' => $locale, 'slug' => $demo['slug']]),
            'image' => DemoImage::for($demo, DemoImage::HOME_SIZES),
            'button' => __('games.play_tug_of_war'),
            'target' => $demo['slug'],
        ];
    }

    /**
     * @return HomeCard
     */
    private function mixedDemoCard(string $subject, string $locale): array
    {
        $card = $this->demoCard($subject, $locale);

        return [...$card, 'name' => $card['name'].': '.__((string) config('games.supported_games.tug_of_war.label'))];
    }

    /**
     * @return HomeCard
     */
    private function poolCard(string $pool, string $language, string $uuid): array
    {
        $game = (array) config('games.supported_games.'.config('home.cards.pools.'.$pool.'.game'));

        return [
            'key' => $pool,
            'name' => __('home.subjects.items.'.self::POOL_SUBJECTS[$pool].'.name').': '.__((string) $game['label']),
            'text' => __('home.cards.'.$pool),
            'url' => route((string) $game['play_route_name'], ['locale' => $language, 'contentSet' => $uuid]),
            'image' => $this->catalogueImage(self::POOL_IMAGES[$pool] ?? (string) $game['image']),
            'button' => __('games.play'),
            'target' => $uuid,
        ];
    }

    /**
     * @return HomeCard
     */
    private function colorsCard(string $locale): array
    {
        return [
            'key' => 'colors',
            'name' => __('games.colors_title'),
            'text' => __('home.cards.colors'),
            'url' => route('games.free.show', ['locale' => $locale, 'game' => 'colors']),
            'image' => $this->catalogueImage((string) config('games.catalog.colors.image')),
            'button' => __('games.play'),
            'target' => 'colors',
        ];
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
