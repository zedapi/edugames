<?php

namespace App\Services\Home;

use App\Services\Games\GuestPlayExperiment;
use App\Support\GuestNetworkExclusions;
use App\Support\HomeCards;
use Closure;
use Illuminate\Http\Request;
use Throwable;

/**
 * @phpstan-import-type Cohort from HomeCardStore
 * @phpstan-import-type Step from HomeCardStore
 *
 * @phpstan-type Card array{context: HomeCardContext, slot: int, visit: string}
 * @phpstan-type Verdict array{outcome: string, reason?: string, card_reason?: string, steps?: list<Step>}
 */
class HomeCardEvents
{
    public const COUNTED_GAMES = ['tug_of_war', 'colors', 'true_false', 'jeopardy', 'odd_one_out', 'baraban'];

    public const ENDLESS_GAME = 'baraban';

    public const OTHER_GAMES = [
        'match_pairs', 'grouping', 'tickets',
        'flags', 'memory', 'mental-arithmetic', 'speed_reading', 'chess',
    ];

    public const HERO_PRESSED = 'hero_pressed';

    private const HERO_CONTROLS = ['search', 'games', 'materials', 'arrow', 'pause'];

    private const HERO_MATERIALS = ['crossword', 'worksheet', 'math-crossword', 'topic', 'presentation'];

    private const HERO_GAMES_LEFT_OUT = ['online_tug_of_war'];

    public const MEMBER = 'member';

    public const WINDOW_DAYS = 6;

    public const ACCEPTED = 'accepted';

    public const IGNORED = 'ignored';

    public const REFUSED = 'refused';

    public const CONTEXT_INVALID = 'context_invalid';

    public const CONTEXT_EXPIRED = 'context_expired';

    public const EVENT_INVALID = 'event_invalid';

    public const REASONS = [self::CONTEXT_INVALID, self::CONTEXT_EXPIRED, self::EVENT_INVALID];

    private const JOINING_EVENTS = ['exposed', 'click', 'arrived'];

    private const FIELDS = [
        'exposed' => [],
        'seen' => ['slots'],
        'click' => ['slot', 'visit'],
        'arrived' => ['slot', 'visit'],
        'round_started' => ['game', 'round', 'slot', 'visit'],
        'played_60s' => ['game'],
        'card_played_60s' => ['game', 'slot', 'visit'],
        'finished' => ['game', 'round', 'slot', 'visit'],
        'opened' => ['game'],
        self::HERO_PRESSED => ['item'],
    ];

    private const ID_PATTERN = '/\A[0-9a-f]{32}\z/';

    public function __construct(
        private readonly HomeCardExperiment $experiment,
        private readonly HomeCardContexts $contexts,
        private readonly HomeCardStore $store,
        private readonly GuestPlayExperiment $guestExperiment,
        private readonly GuestNetworkExclusions $exclusions,
    ) {}

    /**
     * @param  array<int, array<string, mixed>>  $events
     * @return array{accepted: int, ignored: int, refused: int, cohort: string|null}
     */
    public function record(Request $request, ?string $signedContext, array $events): array
    {
        $totals = [self::ACCEPTED => 0, self::IGNORED => 0, self::REFUSED => 0];
        $today = HomeCardContext::today();

        try {
            $bindingHash = $this->experiment->bindingHashFor($request);

            $browser = $bindingHash === null ? '' : $this->experiment->browserKey($bindingHash);
            $cohort = $bindingHash === null ? null : $this->store->cohort($browser);
            $joinRefused = false;

            if ($bindingHash === null || $this->exclusions->excludes($request)) {
                $totals[self::IGNORED] = count($events);
                $this->store->count(array_fill(0, count($events), $this->messageStep($today, 'events_ignored')), $today);

                return [...$totals, 'cohort' => $this->cohortLabel($cohort)];
            }

            $context = $this->contexts->read($signedContext, $bindingHash);
            $steps = [];

            foreach ($events as $event) {
                if ($cohort === null && ! $joinRefused && $context !== null && $this->joins($event, $context, $today)) {
                    $cohort = $this->join($request, $bindingHash, $browser, $context, $today);
                    $joinRefused = $cohort === null;
                }

                $verdict = $this->judge($event, $context, $cohort, $browser, $today);
                $totals[$verdict['outcome']]++;
                $steps = [
                    ...$steps,
                    ...($verdict['steps'] ?? []),
                    $this->messageStep($today, 'events_'.$verdict['outcome'].(isset($verdict['reason']) ? '_'.$verdict['reason'] : '')),
                    ...(isset($verdict['card_reason']) ? [$this->messageStep($today, 'events_card_refused_'.$verdict['card_reason'])] : []),
                ];
            }

            $this->store->count($steps, $today, $browser, $joinRefused);

            return [...$totals, 'cohort' => $this->cohortLabel($cohort)];
        } catch (HomeCardStoreUnavailable $exception) {
            $this->store->reportFailure($exception, 'events_unavailable');

            throw $exception;
        }
    }

    public function recordRefusedBody(Request $request): void
    {
        try {
            $isOutside = $this->experiment->bindingHashFor($request) === null || $this->exclusions->excludes($request);
            $today = HomeCardContext::today();
            $this->store->count([$this->messageStep($today, $isOutside ? 'events_ignored' : 'events_refused_'.self::EVENT_INVALID)], $today);
        } catch (Throwable $exception) {
            $this->store->reportFailure($exception, 'events_unavailable');
        }
    }

    public function recordRegistration(Request $request): void
    {
        $this->recordOutside($request, 'registered', fn (array $cohort, string $today): bool => $cohort['gate'] !== self::MEMBER
            && $this->windowOpen($cohort, $today));
    }

    public function recordReturn(Request $request): void
    {
        $this->recordOutside($request, 'returned', fn (array $cohort, string $today): bool => $today === HomeCardContext::dayAfter($cohort['day'], 1));
    }

    /**
     * @param  Closure(Cohort, string): bool  $counts
     */
    private function recordOutside(Request $request, string $metric, Closure $counts): void
    {
        try {
            $bindingHash = $this->experiment->bindingHashFor($request);

            if ($bindingHash === null) {
                return;
            }

            $today = HomeCardContext::today();
            $browser = $this->experiment->browserKey($bindingHash);
            $cohort = $this->store->cohort($browser);

            if ($cohort === null
                || isset($cohort['counted'][$metric])
                || ! $counts($cohort, $today)
                || $this->exclusions->excludes($request)) {
                return;
            }

            $this->store->count([
                ...$this->cohortSteps($cohort, $browser, 'exposed', repaired: true),
                ...$this->cohortSteps($cohort, $browser, $metric),
            ], $today, $browser);
        } catch (Throwable $exception) {
            $this->store->reportFailure($exception, $metric.'_unavailable');
        }
    }

    /**
     * @param  Cohort|null  $cohort
     */
    private function cohortLabel(?array $cohort): ?string
    {
        return $cohort === null ? null : $this->experiment->id().'|'.$cohort['day'];
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function joins(array $event, HomeCardContext $context, string $today): bool
    {
        return in_array($event['event'] ?? null, self::JOINING_EVENTS, true)
            && $this->isWellFormed($event)
            && $this->contextRefusal($context, $today, cardVisit: $event['event'] === 'arrived') === null;
    }

    /**
     * @return Cohort|null
     */
    private function join(Request $request, string $bindingHash, string $browser, HomeCardContext $context, string $today): ?array
    {
        $gate = match (true) {
            $request->user() !== null => self::MEMBER,
            $this->guestExperiment->gateEnabled() => $this->guestExperiment->variantFor($bindingHash),
            default => GuestPlayExperiment::CONTROL,
        };

        return $this->store->join($browser, $context->variant, $gate, $context->locale, $today);
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  Cohort|null  $cohort
     * @return Verdict
     */
    private function judge(array $event, ?HomeCardContext $context, ?array $cohort, string $browser, string $today): array
    {
        if (! $this->isWellFormed($event)) {
            return ['outcome' => self::REFUSED, 'reason' => self::EVENT_INVALID];
        }

        $name = $event['event'];

        if ($name === self::HERO_PRESSED) {
            return $this->verdict(self::countsHero($today) ? [$this->messageStep($today, self::HERO_PRESSED, $event['item'])] : []);
        }

        $window = $cohort !== null && $this->windowOpen($cohort, $today) ? $cohort : null;

        if ($name === 'played_60s' || $name === 'opened') {
            return $this->verdict($window === null ? [] : $this->browserSteps($window, $browser, $event, null));
        }

        $isRound = $name === 'round_started' || $name === 'finished';

        if ($isRound && ! isset($event['visit'])) {
            return $this->verdict($window === null ? [] : $this->browserSteps($window, $browser, $event, null));
        }

        $refusal = $this->contextRefusal($context, $today, cardVisit: ! in_array($name, ['exposed', 'seen', 'click'], true));

        if ($context === null || $refusal !== null) {
            return $this->verdict(
                $isRound && $window !== null ? $this->browserSteps($window, $browser, $event, null) : [],
                $refusal,
            );
        }

        $card = in_array($name, ['exposed', 'seen'], true)
            ? null
            : ['context' => $context, 'slot' => $event['slot'], 'visit' => $event['visit']];

        if ($card !== null && isset($event['game']) && HomeCards::gameFor($context->cardKey($card['slot'])) !== $event['game']) {
            return ['outcome' => self::REFUSED, 'reason' => self::EVENT_INVALID];
        }

        $steps = match (true) {
            $name === 'seen' => array_merge(...array_map(
                fn (int $slot): array => $this->slotSteps($context, $browser, 'slot_seen', $slot),
                $event['slots'],
            )),
            $cohort === null => [],
            default => [
                ...($window === null ? [] : $this->browserSteps($window, $browser, $event, $card)),
                ...($card === null ? [] : $this->cardPathSteps($cohort, $browser, $name, $card)),
            ],
        };

        return $this->verdict($steps === [] ? [] : [...$steps, ...$this->substitutionSteps($context, $browser)]);
    }

    /**
     * @param  list<Step>  $steps
     * @return Verdict
     */
    private function verdict(array $steps, ?string $cardRefusal = null): array
    {
        return match (true) {
            $steps !== [] && $cardRefusal !== null => ['outcome' => self::ACCEPTED, 'card_reason' => $cardRefusal, 'steps' => $steps],
            $steps !== [] => ['outcome' => self::ACCEPTED, 'steps' => $steps],
            $cardRefusal !== null => ['outcome' => self::REFUSED, 'reason' => $cardRefusal],
            default => ['outcome' => self::IGNORED],
        };
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function isWellFormed(array $event): bool
    {
        $name = $event['event'] ?? null;

        if (! is_string($name)
            || ! isset(self::FIELDS[$name])
            || array_diff(array_keys($event), ['event', ...self::FIELDS[$name]]) !== []) {
            return false;
        }

        $isId = static fn (mixed $value): bool => is_string($value) && preg_match(self::ID_PATTERN, $value) === 1;
        $isSlot = static fn (mixed $value): bool => is_int($value) && $value >= 1 && $value <= 12;
        $slot = $event['slot'] ?? null;
        $visit = $event['visit'] ?? null;
        $inCard = $isSlot($slot) && $isId($visit);
        $counted = in_array($event['game'] ?? null, self::COUNTED_GAMES, true);

        return match ($name) {
            'exposed' => true,
            'seen' => $this->areSlots($event['slots'] ?? null, $isSlot),
            'click', 'arrived' => $inCard,
            'round_started', 'finished' => $counted && ($name === 'round_started' || $event['game'] !== self::ENDLESS_GAME)
                && $isId($event['round'] ?? null) && ($inCard || ($slot === null && $visit === null)),
            'played_60s' => $counted,
            'card_played_60s' => $counted && $inCard,
            'opened' => in_array($event['game'] ?? null, self::OTHER_GAMES, true),
            self::HERO_PRESSED => in_array($event['item'] ?? null, $this->heroItems(), true),
        };
    }

    /**
     * @return list<string>
     */
    private function heroItems(): array
    {
        $games = array_diff(array_keys((array) config('games.catalog')), self::HERO_GAMES_LEFT_OUT);

        return [
            ...self::HERO_CONTROLS,
            ...array_values(array_map(fn (string $game): string => 'game:'.$game, $games)),
            ...array_map(fn (string $material): string => 'material:'.$material, self::HERO_MATERIALS),
        ];
    }

    public static function countsHero(string $today): bool
    {
        $until = config('home.hero.count_until');

        return is_string($until)
            && preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $until, $date) === 1
            && checkdate((int) $date[2], (int) $date[3], (int) $date[1])
            && $today <= $date[1].$date[2].$date[3];
    }

    /**
     * @param  Closure(mixed): bool  $isSlot
     */
    private function areSlots(mixed $slots, Closure $isSlot): bool
    {
        return is_array($slots)
            && array_is_list($slots)
            && $slots !== []
            && array_filter($slots, $isSlot) === $slots
            && count(array_unique($slots)) === count($slots);
    }

    private function contextRefusal(?HomeCardContext $context, string $today, bool $cardVisit): ?string
    {
        return match (true) {
            $context === null => self::CONTEXT_INVALID,
            $context->isExpired($today, $cardVisit) => self::CONTEXT_EXPIRED,
            default => null,
        };
    }

    /**
     * @param  Cohort  $cohort
     */
    private function windowOpen(array $cohort, string $today): bool
    {
        return $today <= HomeCardContext::dayAfter($cohort['day'], self::WINDOW_DAYS);
    }

    /**
     * @param  Cohort  $cohort
     * @param  array<string, mixed>  $event
     * @param  Card|null  $card
     * @return list<Step>
     */
    private function browserSteps(array $cohort, string $browser, array $event, ?array $card): array
    {
        $name = $event['event'];
        $game = $event['game'] ?? null;
        $step = fn (string $metric, bool $repaired = false, ?string $ofGame = null): array => $this->cohortSteps($cohort, $browser, $metric, $repaired, $ofGame);

        if ($name === 'exposed') {
            return $step('exposed');
        }

        if ($name === 'opened') {
            return [...$step('exposed', true), ...$step('opened_other', ofGame: $game)];
        }

        $steps = $step('exposed', true);

        if ($card !== null) {
            $steps = [...$steps, ...$step('clicked', $name !== 'click')];
        }

        if ($name === 'click' || $name === 'arrived') {
            return $steps;
        }

        $steps = [...$steps, ...$step('started', $name !== 'round_started', $game)];

        if ($name === 'round_started' || $name === 'finished') {
            $steps[] = $this->roundStep($cohort, $browser, 'rounds_started', $game, $event['round'], $name !== 'round_started');
        }

        return match ($name) {
            'played_60s' => [...$steps, ...$step('played_60s', ofGame: $game)],
            'card_played_60s' => [...$steps, ...$step('played_60s', true, $game)],
            'finished' => [
                ...$steps,
                ...$step('finished', ofGame: $game),
                $this->roundStep($cohort, $browser, 'rounds_finished', $game, $event['round']),
            ],
            default => $steps,
        };
    }

    /**
     * @param  Cohort  $cohort
     * @param  Card  $card
     * @return list<Step>
     */
    private function cardPathSteps(array $cohort, string $browser, string $name, array $card): array
    {
        $step = fn (string $metric, bool $repaired = false): array => $this->cardStep($cohort, $browser, $metric, $card, $repaired);
        $steps = [
            ...$this->slotSteps($card['context'], $browser, 'slot_seen', $card['slot'], true),
            ...$this->slotSteps($card['context'], $browser, 'slot_clicked', $card['slot'], $name !== 'click'),
            $step('card_clicked', $name !== 'click'),
        ];

        if ($name === 'click') {
            return $steps;
        }

        $steps[] = $step('card_arrived', $name !== 'arrived');

        if ($name === 'arrived') {
            return $steps;
        }

        $steps[] = $step('card_started', $name !== 'round_started');

        return match ($name) {
            'card_played_60s' => [...$steps, $step('card_played_60s')],
            'finished' => [...$steps, $step('card_finished')],
            default => $steps,
        };
    }

    /**
     * @param  Cohort  $cohort
     * @return list<Step>
     */
    private function cohortSteps(array $cohort, string $browser, string $metric, bool $repaired = false, ?string $game = null): array
    {
        $prefix = implode('|', [$cohort['group'], $cohort['gate'], $cohort['language']]).'|';
        $steps = [[
            'marker' => 'cohort:'.$browser,
            'field' => $metric,
            'day' => $cohort['day'],
            'counters' => [$prefix.$metric.'|', ...($repaired ? [$prefix.'repaired_'.$metric.'|'] : [])],
        ]];

        if ($game !== null) {
            $steps[] = [
                'marker' => 'cohort:'.$browser,
                'field' => $metric.':'.$game,
                'day' => $cohort['day'],
                'counters' => [$prefix.$metric.'|game:'.$game],
            ];
        }

        return $steps;
    }

    /**
     * @param  Cohort  $cohort
     * @return Step
     */
    private function roundStep(array $cohort, string $browser, string $metric, string $game, string $round, bool $repaired = false): array
    {
        $prefix = implode('|', [$cohort['group'], $cohort['gate'], $cohort['language']]).'|';

        return [
            'marker' => 'round:'.$browser.':'.$round,
            'field' => $metric.':'.$game,
            'day' => $cohort['day'],
            'counters' => [$prefix.$metric.'|game:'.$game, ...($repaired ? [$prefix.'repaired_'.$metric.'|'] : [])],
        ];
    }

    /**
     * @param  Cohort  $cohort
     * @param  Card  $card
     * @return Step
     */
    private function cardStep(array $cohort, string $browser, string $metric, array $card, bool $repaired): array
    {
        $context = $card['context'];
        $prefix = implode('|', [$context->variant, $cohort['gate'], $context->locale]).'|';
        $opening = ':'.$card['slot'].':'.$context->render;

        return [
            'marker' => 'visit:'.$browser.':'.$card['visit'],
            'field' => $metric.$opening,
            'opened_by' => 'card_clicked'.$opening,
            'day' => $context->day,
            'counters' => [
                $prefix.$metric.'|card:'.$context->cardKey($card['slot']),
                ...($repaired ? [$prefix.'repaired_'.$metric.'|'] : []),
            ],
        ];
    }

    /**
     * @return list<Step>
     */
    private function slotSteps(HomeCardContext $context, string $browser, string $metric, int $slot, bool $repaired = false): array
    {
        return [[
            'marker' => 'render:'.$browser.':'.$context->render,
            'field' => $metric.':'.$slot,
            'day' => $context->day,
            'counters' => [
                $context->variant.'|||'.$metric.'|card_slot:'.$context->cardKey($slot).':'.$slot,
                ...($repaired ? [$context->variant.'|||repaired_'.$metric.'|'] : []),
            ],
        ]];
    }

    /**
     * @return list<Step>
     */
    private function substitutionSteps(HomeCardContext $context, string $browser): array
    {
        return array_map(fn (string $pool): array => [
            'marker' => 'render:'.$browser.':'.$context->render,
            'field' => 'substituted:'.$pool,
            'day' => $context->day,
            'counters' => [$context->variant.'|||substituted|pool:'.$pool],
        ], $context->substitutions);
    }

    /**
     * @return Step
     */
    private function messageStep(string $day, string $metric, string $dimension = ''): array
    {
        return ['marker' => null, 'field' => '', 'day' => $day, 'counters' => ['|||'.$metric.'|'.$dimension]];
    }
}
