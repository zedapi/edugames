<?php

namespace App\Console\Commands;

use App\Services\Games\GuestPlayExperiment;
use App\Services\Home\HomeCardContext;
use App\Services\Home\HomeCardEvents;
use App\Services\Home\HomeCardExperiment;
use App\Services\Home\HomeCardFold;
use App\Services\Home\HomeCardPools;
use App\Support\HomeCards;
use App\Support\ProportionStatistics;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * @phpstan-type Sums array<string, array<string, array<string, array<string, int>>>>
 * @phpstan-type Fraction array{0: int, 1: int}
 */
class HomeCardsReportCommand extends Command
{
    protected $signature = 'home-cards:report
        {--experiment= : Experiment id (default: the current one)}
        {--from= : First cohort day, YYYY-MM-DD (default: 27 days before --to)}
        {--to= : Last cohort day, YYYY-MM-DD (default: yesterday)}
        {--cards : Print the path of every card, from seen to finished}
        {--daily : Print the path of every card by day, and by the language of the home page}';

    protected $description = 'The home page card experiment: what browsers did and which days are finished; for the four-group run, how its groups compare.';

    private const SUBJECTS_FIXED = 'subjects_fixed';

    private const SUBJECTS_RANDOM = 'subjects_random';

    private const GAMES_FIXED = 'games_fixed';

    private const GAMES_RANDOM = 'games_random';

    private const OLD_GROUPS = [self::SUBJECTS_FIXED, self::SUBJECTS_RANDOM, self::GAMES_FIXED, self::GAMES_RANDOM];

    private const OLD_COUNTED_GAMES = ['tug_of_war', 'colors', 'true_false', 'jeopardy', 'odd_one_out'];

    private const OLD_OTHER_GAMES = [HomeCardEvents::ENDLESS_GAME, ...HomeCardEvents::OTHER_GAMES];

    private const DAILY_GAMES = ['tug_of_war', 'true_false', 'odd_one_out', 'jeopardy', 'baraban'];

    private const PLACES = 12;

    private const TERM_STARTS = '2027-01-18';

    private const LABELS = [
        GuestPlayExperiment::CONTROL,
        GuestPlayExperiment::SOFT,
        GuestPlayExperiment::HARD,
        HomeCardEvents::MEMBER,
    ];

    private const ALL = 'all';

    private const DASH = '–';

    private const COHORT_STEPS = ['exposed', 'clicked', 'started', 'rounds_started', 'played_60s'];

    private const CARD_STEPS = ['card_clicked', 'card_arrived', 'card_started'];

    private const SLOT_STEPS = ['slot_seen', 'slot_clicked'];

    private const CARD_WINDOW_DAYS = 2;

    private const UNEQUAL_BELOW = 0.001;

    private const COMPLETE = 'complete';

    private const NO_DATA = 'no data';

    private const INCOMPLETE = 'incomplete';

    private const NEW_RUN = 'incomplete: new run';

    private const NOTES = [
        'This result is exploratory: no winner figure was fixed in advance, and among many figures some differ by chance. It proposes what to test next and proves no winner.',
        'Active time runs while a round is in progress and the tab is visible. It is not attention.',
        'Only declared bots and the listed networks are left out. Other automated visitors are counted.',
        'An outage of the counting store marks no day: a day can look finished and still have shares that are too low. Look for it in the application log under `home_cards.`.',
        'A figure of browsers belongs to the day the browser was first seen and covers seven days from it. Openings and page views have no interval, because one person makes several.',
    ];

    private string $experimentId = '';

    private bool $isOldRun = false;

    public function __construct(
        private readonly HomeCardExperiment $experiment,
        private readonly HomeCardPools $pools,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->experimentId = trim((string) $this->option('experiment')) ?: $this->experiment->id();
        $to = $this->day('to', CarbonImmutable::yesterday());

        if ($to === null) {
            return self::FAILURE;
        }

        $from = $this->day('from', $to->subDays(27));

        if ($from === null) {
            return self::FAILURE;
        }

        if ($this->experimentId === '') {
            $this->error('No experiment id: pass --experiment.');

            return self::FAILURE;
        }

        if ($from->greaterThan($to)) {
            $this->error('--from is after --to.');

            return self::FAILURE;
        }

        $this->isOldRun = $this->storedOldRun();
        $runs = $this->runs();
        $days = $this->classify($from, $to, $runs[0] ?? null);

        $this->line(sprintf('Home page cards, experiment %s, cohort days %s to %s.', $this->experimentId, $from->toDateString(), $to->toDateString()));

        foreach (self::NOTES as $note) {
            $this->line('- '.$note);
        }

        $this->printExcludedDays($days);

        if (count($runs) > 1) {
            $this->warn('This experiment has more than one run number. The run must end and start again under a new experiment id, because browsers would be counted twice.');
        }

        $this->printHealth($days);
        $this->printPools($days);

        foreach ($this->periods($from, $to) as [$name, $start, $end]) {
            $this->printPeriod($name, $start, $end, array_filter(
                $days,
                fn (string $date): bool => $date >= $start && $date <= $end,
                ARRAY_FILTER_USE_KEY,
            ));
        }

        $this->printHeroPresses($from, $to);

        return self::SUCCESS;
    }

    private function day(string $option, CarbonImmutable $default): ?CarbonImmutable
    {
        $value = trim((string) $this->option($option));

        if ($value === '') {
            return $default;
        }

        $day = preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) === 1 ? CarbonImmutable::createFromFormat('!Y-m-d', $value) : null;

        if ($day === null || $day->toDateString() !== $value) {
            $this->error('--'.$option.' must be a date in the form YYYY-MM-DD.');

            return null;
        }

        return $day;
    }

    /**
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function periods(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $lastHoliday = CarbonImmutable::parse(self::TERM_STARTS)->subDay()->toDateString();

        return array_values(array_filter([
            ['Uzbekistan school holiday', $from->toDateString(), min($to->toDateString(), $lastHoliday)],
            ['Uzbekistan school term', max($from->toDateString(), self::TERM_STARTS), $to->toDateString()],
        ], fn (array $period): bool => $period[1] <= $period[2]));
    }

    private function storedOldRun(): bool
    {
        return DB::table(HomeCardFold::TABLE)
            ->where('experiment', $this->experimentId)
            ->whereIn('variant', self::OLD_GROUPS)
            ->exists();
    }

    /**
     * @return list<string>
     */
    private function groups(): array
    {
        return $this->isOldRun ? self::OLD_GROUPS : [HomeCardExperiment::FIVE_GAMES];
    }

    /**
     * @return list<string>
     */
    private function countedGames(): array
    {
        return $this->isOldRun ? self::OLD_COUNTED_GAMES : HomeCardEvents::COUNTED_GAMES;
    }

    /**
     * @return list<string>
     */
    private function otherGames(): array
    {
        return $this->isOldRun ? self::OLD_OTHER_GAMES : HomeCardEvents::OTHER_GAMES;
    }

    /**
     * @return list<string>
     */
    private function runs(): array
    {
        return DB::table(HomeCardFold::TABLE)
            ->where('experiment', $this->experimentId)
            ->where('metric', HomeCardFold::RUN)
            ->orderBy('stat_date')
            ->orderBy('id')
            ->pluck('dimension')
            ->map(fn (mixed $run): string => (string) $run)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array<string, array{browsers: string, cards: string, has_rows: bool}>
     */
    private function classify(CarbonImmutable $from, CarbonImmutable $to, ?string $firstRun): array
    {
        $state = [];

        $rows = DB::table(HomeCardFold::TABLE)
            ->where('experiment', $this->experimentId)
            ->whereBetween('stat_date', [$from->toDateString(), $to->toDateString()])
            ->whereIn('metric', HomeCardFold::STATE_METRICS)
            ->orderBy('stat_date')
            ->orderBy('id')
            ->get(['stat_date', 'metric', 'dimension', 'value']);

        foreach ($rows as $row) {
            $date = (string) $row->stat_date;

            if ($row->metric === HomeCardFold::RUN) {
                $state[$date]['runs'][] = (string) $row->dimension;

                continue;
            }

            $state[$date][(string) $row->metric] = (int) $row->value;
        }

        $days = [];

        for ($day = $from; $day->lessThanOrEqualTo($to); $day = $day->addDay()) {
            $date = $day->toDateString();
            $dayState = $state[$date] ?? null;
            $days[$date] = [
                'browsers' => $this->status($day, $dayState, $firstRun, HomeCardEvents::WINDOW_DAYS),
                'cards' => $this->status($day, $dayState, $firstRun, self::CARD_WINDOW_DAYS),
                'has_rows' => $dayState !== null,
            ];
        }

        return $days;
    }

    /**
     * @param  array<string, mixed>|null  $state
     */
    private function status(CarbonImmutable $day, ?array $state, ?string $firstRun, int $windowDays): string
    {
        if ($state === null) {
            return self::NO_DATA;
        }

        if (($state[HomeCardFold::INCOMPLETE] ?? 1) !== 0 || ! isset($state['runs'])) {
            return self::INCOMPLETE;
        }

        if ($state['runs'] !== [$firstRun]) {
            return self::NEW_RUN;
        }

        if (($state[HomeCardFold::CUT] ?? 1) !== 0) {
            return 'pending for good: the experiment was switched off inside the window';
        }

        $closes = $day->addDays($windowDays);
        $foldedThrough = $state[HomeCardFold::FOLDED_THROUGH] ?? 0;

        return $foldedThrough < (int) $closes->format(HomeCardContext::DAY_FORMAT)
            ? 'pending: open until the end of '.$closes->toDateString().' is folded'
            : self::COMPLETE;
    }

    /**
     * @param  array<string, array{browsers: string, cards: string, has_rows: bool}>  $days
     */
    private function printExcludedDays(array $days): void
    {
        $rows = [];

        foreach ($days as $date => $day) {
            if ($day['browsers'] !== self::COMPLETE || $day['cards'] !== self::COMPLETE) {
                $rows[] = [$date, $day['browsers'], $day['cards']];
            }
        }

        $this->heading('Days left out of the totals');

        if ($rows === []) {
            $this->line('None.');

            return;
        }

        $this->table(['Day', 'Figures of browsers', 'Cards and slots'], $rows);
    }

    /**
     * @param  array<string, array{browsers: string, cards: string, has_rows: bool}>  $days
     */
    private function printHealth(array $days): void
    {
        $usable = array_keys(array_filter(
            $days,
            fn (array $day): bool => $day['has_rows'] && ! in_array($day['browsers'], [self::INCOMPLETE, self::NEW_RUN], true),
        ));

        $this->heading('Health of the run, unfinished days included');
        $this->line('For the first 48 hours. These counts can still grow and are no result.');

        if ($usable === []) {
            $this->line('No data.');

            return;
        }

        $this->line('Days: '.implode(', ', $usable).'.');
        $sums = $this->sums($usable);
        $this->printCohortSizes($sums);
        $this->printRepairs($sums, self::COHORT_STEPS);
        $this->printRepairs($sums, self::CARD_STEPS);
        $this->printSlotRepairs($sums);
        $this->printMessages($sums);

        $this->line('Page views where a pool fell short and another pool or a demo filled the place:');
        $rows = [];

        foreach ($this->groups() as $variant) {
            foreach ($sums[$variant]['']['substituted'] ?? [] as $dimension => $count) {
                $rows[] = [$variant, substr($dimension, strlen('pool:')), $count];
            }
        }

        $rows === [] ? $this->line('None.') : $this->table(['Group', 'Pool', 'Page views'], $rows);
    }

    /**
     * @param  array<string, array{browsers: string, cards: string, has_rows: bool}>  $days
     */
    private function printPools(array $days): void
    {
        $this->heading('Pools');
        $rows = DB::table(HomeCardFold::TABLE)
            ->where('experiment', $this->experimentId)
            ->whereIn('stat_date', array_keys($days))
            ->where('metric', 'substituted')
            ->groupBy('stat_date', 'dimension')
            ->orderBy('stat_date')
            ->orderBy('dimension')
            ->get(['stat_date', 'dimension', DB::raw('sum(value) as total')]);

        if ($rows->isEmpty()) {
            $this->line('No day in this range has a counted replacement of a pool card.');
        }

        foreach ($rows as $row) {
            $this->warn(sprintf('%s: pool %s fell short on %d page views.', $row->stat_date, substr((string) $row->dimension, strlen('pool:')), (int) $row->total));
        }

        $missing = $this->pools->missing();

        if ($missing === []) {
            $this->line('Today every set of the manifest is offered.');
        }

        foreach ($missing as $pool => $languages) {
            foreach ($languages as $language => $sources) {
                $this->warn(sprintf('Missing today from pool %s, %s: %s.', $pool, $language, implode(', ', $sources)));
            }
        }
    }

    /**
     * @param  array<string, array{browsers: string, cards: string, has_rows: bool}>  $days
     */
    private function printPeriod(string $name, string $start, string $end, array $days): void
    {
        $this->heading(sprintf('%s, %s to %s', $name, $start, $end));

        $browserDays = array_keys(array_filter($days, fn (array $day): bool => $day['browsers'] === self::COMPLETE));
        $cardDays = array_keys(array_filter($days, fn (array $day): bool => $day['cards'] === self::COMPLETE));

        if ($browserDays === []) {
            $this->line('No finished day for the figures of browsers, so no totals.');
        } else {
            $sums = $this->sums($browserDays);
            $this->line(sprintf('Figures of browsers: %d finished days.', count($browserDays)));
            $this->printCohortSizes($sums);
            $this->printFigures($sums);

            if ($this->isOldRun) {
                $this->printComparisons($sums);
            }

            $this->printOtherGames($sums);
            $this->printRounds($sums);
            $this->printRepairs($sums, self::COHORT_STEPS);
            $this->printMessages($sums);
        }

        if ($cardDays === []) {
            $this->line('No finished day for the cards and slots, so no totals.');

            return;
        }

        $sums = $this->sums($cardDays);
        $this->line(sprintf('Cards and slots: %d finished days.', count($cardDays)));
        $this->printRepairs($sums, self::CARD_STEPS);
        $this->printSlotRepairs($sums);
        $this->printSlots($sums);

        if ($this->option('cards')) {
            $this->line('Path of a card. Seen counts page views and has the group only; every other step counts openings.');
            $this->line('Clicked and not arrived includes Ctrl, Cmd and Shift clicks. A middle click and "open in a new tab" are in no figure.'.($this->isOldRun ? ' Compare a card with the same card in another group, not with another game.' : ''));
            $this->table(['Group', 'Card', 'Limit label', 'Seen', ...$this->pathHeaders()], $this->pathRows($sums, true));
        }

        if ($this->option('daily')) {
            $this->printDailyPaths($cardDays);
        }
    }

    /**
     * @param  list<string>  $days
     */
    private function printDailyPaths(array $days): void
    {
        $byDay = [];
        $byLanguage = [];

        foreach ($days as $date) {
            foreach ($this->pathRows($this->sums([$date]), false) as $row) {
                $byDay[] = [$date, ...$row];
            }

            foreach ($this->languages($date) as $language) {
                foreach ($this->pathRows($this->sums([$date], $language), false) as $row) {
                    unset($row[3]);
                    $byLanguage[] = [$date, $language, ...array_values($row)];
                }
            }
        }

        $this->line('Path of a card by day. A card that is not listed on a finished day had no page view and no opening.');
        $this->table(['Day', 'Group', 'Card', 'Limit label', 'Seen', ...$this->pathHeaders()], $byDay);
        $this->line('The same by the language of the home page that showed the card. Seen is not split by language.');
        $this->table(['Day', 'Language', 'Group', 'Card', 'Limit label', ...$this->pathHeaders()], $byLanguage);
    }

    /**
     * @return list<string>
     */
    private function languages(string $date): array
    {
        return DB::table(HomeCardFold::TABLE)
            ->where('experiment', $this->experimentId)
            ->where('stat_date', $date)
            ->where('dimension', 'like', 'card:%')
            ->distinct()
            ->orderBy('locale')
            ->pluck('locale')
            ->map(fn (mixed $locale): string => (string) $locale)
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $days
     * @return Sums
     */
    private function sums(array $days, ?string $language = null): array
    {
        $sums = [];
        $rows = DB::table(HomeCardFold::TABLE)
            ->where('experiment', $this->experimentId)
            ->whereIn('stat_date', $days)
            ->whereNotIn('metric', HomeCardFold::STATE_METRICS)
            ->when($language !== null, fn ($query) => $query->where('locale', $language))
            ->groupBy('variant', 'gate_variant', 'metric', 'dimension')
            ->get(['variant', 'gate_variant', 'metric', 'dimension', DB::raw('sum(value) as total')]);

        foreach ($rows as $row) {
            $sums[(string) $row->variant][(string) $row->gate_variant][(string) $row->metric][(string) $row->dimension] = (int) $row->total;
        }

        return $sums;
    }

    /**
     * @param  Sums  $sums
     */
    private function count(array $sums, string $variant, string $label, string $metric, string $dimension = ''): int
    {
        $labels = $label === self::ALL ? array_keys($sums[$variant] ?? []) : [$label];

        return array_sum(array_map(fn (string $one): int => $sums[$variant][$one][$metric][$dimension] ?? 0, $labels));
    }

    /**
     * @param  Sums  $sums
     */
    private function countWithin(array $sums, string $variant, string $label, string $metric, string $prefix): int
    {
        $total = 0;

        foreach ($label === self::ALL ? array_keys($sums[$variant] ?? []) : [$label] as $one) {
            foreach ($sums[$variant][$one][$metric] ?? [] as $dimension => $count) {
                $total += str_starts_with($dimension, $prefix) ? $count : 0;
            }
        }

        return $total;
    }

    /**
     * @param  Sums  $sums
     */
    private function printCohortSizes(array $sums): void
    {
        $groups = $this->groups();
        $sizes = array_map(fn (string $variant): int => $this->count($sums, $variant, self::ALL, 'exposed'), $groups);
        $total = array_sum($sizes);
        $rows = [];

        foreach ($groups as $index => $variant) {
            $rows[] = [
                $variant,
                ...array_map(fn (string $label): int => $this->count($sums, $variant, $label, 'exposed'), self::LABELS),
                $sizes[$index],
                $this->share($sizes[$index], $total),
            ];
        }

        $this->line('Browsers in the cohort of each group, by limit label:');
        $this->table(['Group', ...self::LABELS, self::ALL, 'Share'], $rows);

        if ($this->isOldRun) {
            $this->printEqualGroups($sizes);
        }
    }

    /**
     * @param  list<int>  $sizes
     */
    private function printEqualGroups(array $sizes): void
    {
        $p = ProportionStatistics::equalQuartersP(...$sizes);
        $this->line('Chi-square test against 25 % each, three degrees of freedom: p '.match (true) {
            $p === null => self::DASH,
            $p < self::UNEQUAL_BELOW => '< '.self::UNEQUAL_BELOW,
            default => '= '.number_format($p, 4),
        }.'. Below '.self::UNEQUAL_BELOW.' the groups are not equal beyond chance.');
    }

    /**
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function figures(): array
    {
        $figures = [['Clicked a card', 'clicked', '']];

        foreach (['played_60s' => 'Played 60 s', 'finished' => 'Finished a round'] as $metric => $name) {
            $figures[] = [$name, $metric, ''];

            foreach ($this->countedGames() as $game) {
                if ($metric !== 'finished' || $game !== HomeCardEvents::ENDLESS_GAME) {
                    $figures[] = [$name.', '.$game, $metric, 'game:'.$game];
                }
            }
        }

        return [...$figures, ['Registered', 'registered', ''], ['Returned the next day', 'returned', '']];
    }

    /**
     * @param  Sums  $sums
     * @param  list<string>  $variants
     * @return Fraction
     */
    private function fraction(array $sums, array $variants, string $label, string $metric, string $dimension): array
    {
        $count = 0;
        $total = 0;

        foreach ($variants as $variant) {
            $count += $this->count($sums, $variant, $label, $metric, $dimension);
            $total += $this->count($sums, $variant, $label, 'exposed');

            if ($metric === 'registered' && in_array($label, [self::ALL, HomeCardEvents::MEMBER], true)) {
                $total -= $this->count($sums, $variant, HomeCardEvents::MEMBER, 'exposed');
            }
        }

        return [$count, $total];
    }

    /**
     * @param  Sums  $sums
     */
    private function printFigures(array $sums): void
    {
        $rows = [];

        foreach ($this->figures() as [$name, $metric, $dimension]) {
            foreach ($this->groups() as $variant) {
                foreach ([self::ALL, ...self::LABELS] as $label) {
                    [$count, $total] = $this->fraction($sums, [$variant], $label, $metric, $dimension);
                    $rows[] = [$name, $variant, $label, $count, $total, $this->share($count, $total), $this->interval(ProportionStatistics::wilson($count, $total))];
                }
            }
        }

        $this->line('Out of the browsers that saw the cards; registered, out of those first seen as guests:');
        $this->table(['Figure', 'Group', 'Limit label', 'Browsers', 'Out of', 'Share', '95 % interval'], $rows);
    }

    /**
     * @param  Sums  $sums
     */
    private function printComparisons(array $sums): void
    {
        $fixed = [self::SUBJECTS_FIXED, self::GAMES_FIXED];
        $random = [self::SUBJECTS_RANDOM, self::GAMES_RANDOM];
        $subjects = [self::SUBJECTS_FIXED, self::SUBJECTS_RANDOM];
        $games = [self::GAMES_FIXED, self::GAMES_RANDOM];

        $this->line('Order: both random groups minus both fixed groups.');
        $this->printComparison($sums, 'Random', $random, 'Fixed', $fixed);
        $this->line('Card list: both game groups minus both subject groups. This is the effect of the whole new list.');
        $this->printComparison($sums, 'Games', $games, 'Subjects', $subjects);
        $this->line('Interaction: what random order adds in the game groups minus what it adds in the subject groups.');
        $rows = [];

        foreach ($this->figures() as [$name, $metric, $dimension]) {
            foreach ([self::ALL, ...self::LABELS] as $label) {
                $result = ProportionStatistics::interaction(...array_map(
                    fn (string $variant): array => $this->fraction($sums, [$variant], $label, $metric, $dimension),
                    [self::GAMES_RANDOM, self::GAMES_FIXED, self::SUBJECTS_RANDOM, self::SUBJECTS_FIXED],
                ));
                $rows[] = [$name, $label, ...$this->difference($result)];
            }
        }

        $this->table(['Figure', 'Limit label', 'Difference, points', '95 % interval'], $rows);
    }

    /**
     * @param  Sums  $sums
     * @param  list<string>  $first
     * @param  list<string>  $second
     */
    private function printComparison(array $sums, string $firstName, array $first, string $secondName, array $second): void
    {
        $rows = [];

        foreach ($this->figures() as [$name, $metric, $dimension]) {
            foreach ([self::ALL, ...self::LABELS] as $label) {
                $one = $this->fraction($sums, $first, $label, $metric, $dimension);
                $two = $this->fraction($sums, $second, $label, $metric, $dimension);
                $rows[] = [$name, $label, $this->ratio(...$one), $this->ratio(...$two), ...$this->difference(ProportionStatistics::newcombe(...$one, ...$two))];
            }
        }

        $this->table(['Figure', 'Limit label', $firstName, $secondName, 'Difference, points', '95 % interval'], $rows);
    }

    /**
     * @param  Sums  $sums
     */
    private function printOtherGames(array $sums): void
    {
        $rows = [];

        foreach (['', ...$this->otherGames()] as $game) {
            foreach ($this->groups() as $variant) {
                [$count, $total] = $this->fraction($sums, [$variant], self::ALL, 'opened_other', $game === '' ? '' : 'game:'.$game);
                $rows[] = [$game === '' ? self::ALL : $game, $variant, $count, $total, $this->share($count, $total), $this->interval(ProportionStatistics::wilson($count, $total))];
            }
        }

        $this->line('Opened a game '.($this->isOldRun ? 'outside the five' : 'whose rounds are not counted').', out of the browsers that saw the cards:');
        $this->table(['Game', 'Group', 'Browsers', 'Out of', 'Share', '95 % interval'], $rows);
    }

    /**
     * @param  Sums  $sums
     */
    private function printRounds(array $sums): void
    {
        $rows = [];

        foreach ($this->countedGames() as $game) {
            foreach ($this->groups() as $variant) {
                $rows[] = [
                    $game,
                    $variant,
                    $this->count($sums, $variant, self::ALL, 'rounds_started', 'game:'.$game),
                    $game === HomeCardEvents::ENDLESS_GAME ? self::DASH : $this->count($sums, $variant, self::ALL, 'rounds_finished', 'game:'.$game),
                ];
            }
        }

        $this->line('Rounds, plain counts. One browser can play several:');
        $this->table(['Game', 'Group', 'Started', 'Finished'], $rows);
    }

    /**
     * @param  Sums  $sums
     * @param  list<string>  $steps
     */
    private function printRepairs(array $sums, array $steps): void
    {
        $rows = [];

        foreach ($this->groups() as $variant) {
            foreach ([self::ALL, ...self::LABELS] as $label) {
                $rows[] = [$variant, $label, ...array_map(fn (string $step): string => $this->ratio(
                    $this->count($sums, $variant, $label, 'repaired_'.$step),
                    match (true) {
                        in_array($step, self::CARD_STEPS, true) => $this->countWithin($sums, $variant, $label, $step, 'card:'),
                        $step === 'rounds_started' => $this->countWithin($sums, $variant, $label, $step, 'game:'),
                        default => $this->count($sums, $variant, $label, $step),
                    },
                ), $steps)];
            }
        }

        $this->line('Repaired: steps added because only a later message arrived, out of the counted steps:');
        $this->table(['Group', 'Limit label', ...$steps], $rows);
    }

    /**
     * @param  Sums  $sums
     */
    private function printSlotRepairs(array $sums): void
    {
        $this->line('Repaired page views of a card in a slot:');
        $this->table(['Group', ...self::SLOT_STEPS], array_map(fn (string $variant): array => [
            $variant,
            ...array_map(fn (string $step): string => $this->ratio(
                $this->count($sums, $variant, '', 'repaired_'.$step),
                $this->countWithin($sums, $variant, '', $step, 'card_slot:'),
            ), self::SLOT_STEPS),
        ], $this->groups()));
    }

    /**
     * @param  Sums  $sums
     */
    private function printMessages(array $sums): void
    {
        $counts = $sums[''][''] ?? [];
        $accepted = $counts['events_accepted'][''] ?? 0;
        $ignored = $counts['events_ignored'][''] ?? 0;
        $refused = array_map(fn (string $reason): int => $counts['events_refused_'.$reason][''] ?? 0, array_combine(HomeCardEvents::REASONS, HomeCardEvents::REASONS));
        $total = $accepted + $ignored + array_sum($refused);
        $rows = [
            ['accepted', $accepted, $this->share($accepted, $total)],
            ['ignored', $ignored, $this->share($ignored, $total)],
        ];

        foreach ($refused as $reason => $count) {
            $rows[] = ['refused, '.$reason, $count, $this->share($count, $total)];
        }

        foreach ([HomeCardEvents::CONTEXT_INVALID, HomeCardEvents::CONTEXT_EXPIRED] as $reason) {
            $count = $counts['events_card_refused_'.$reason][''] ?? 0;
            $rows[] = ['accepted, but its card part refused, '.$reason, $count, $this->share($count, $total)];
        }

        $rows[] = ['steps not counted, over a limit on new keys', $counts['events_over_limit'][''] ?? 0, ''];

        $this->line('Messages received on these days, whatever the group:');
        $this->table(['Answer', 'Messages', 'Share'], $rows);
    }

    /**
     * @param  Sums  $sums
     */
    private function printSlots(array $sums): void
    {
        if (! $this->isOldRun) {
            $this->printClickRates($sums);
        }

        $rows = [];

        foreach ($this->groups() as $variant) {
            $seen = $sums[$variant]['']['slot_seen'] ?? [];
            uksort($seen, strnatcmp(...));

            foreach ($seen as $dimension => $views) {
                [, $card, $slot] = explode(':', $dimension);
                $clicked = $sums[$variant]['']['slot_clicked'][$dimension] ?? 0;
                $rows[] = [$variant, $card, $slot, $views, $clicked, $this->share($clicked, $views)];
            }
        }

        $this->line('Click rate of a card in a slot, out of the page views where that slot was seen.'.($this->isOldRun ? ' Inside the two random groups this is an observation, not a ranking of games or slots.' : '').' A pair that is not listed was never seen.');
        $this->table(['Group', 'Card', 'Slot', 'Seen', 'Clicked', 'Share'], $rows);
    }

    /**
     * @param  Sums  $sums
     */
    private function printClickRates(array $sums): void
    {
        $games = array_fill_keys(self::DAILY_GAMES, [0, 0]);
        $places = array_fill_keys(range(1, self::PLACES), [0, 0]);
        $group = HomeCardExperiment::FIVE_GAMES;

        foreach ($sums[$group]['']['slot_seen'] ?? [] as $dimension => $seen) {
            [, $card, $slot] = explode(':', $dimension);
            $clicked = $sums[$group]['']['slot_clicked'][$dimension] ?? 0;
            $game = (string) HomeCards::gameFor($card);

            if (isset($games[$game])) {
                $games[$game] = [$games[$game][0] + $seen, $games[$game][1] + $clicked];
            }

            $places[(int) $slot] = [$places[(int) $slot][0] + $seen, $places[(int) $slot][1] + $clicked];
        }

        $this->line('Cards of one page view are not independent, and a game stands in two or three places of a page. Clicked counts a card once for a page view, opened counts every opening. The row tug_of_war holds the demo cards too.');
        $this->line('Click rate by game:');
        $this->table(
            ['Game', 'Seen', 'Clicked', 'Share', 'Started / opened', 'Played 60 s / started', 'Finished / started'],
            array_map(fn (string $game): array => $this->gameRow($sums, $game, ...$games[$game]), self::DAILY_GAMES),
        );
        $this->line('Click rate by place:');
        $this->table(['Place', 'Seen', 'Clicked', 'Share'], array_map(
            fn (int $place): array => [$place, ...$places[$place], $this->share($places[$place][1], $places[$place][0])],
            array_keys($places),
        ));
    }

    /**
     * @param  Sums  $sums
     * @return list<string|int>
     */
    private function gameRow(array $sums, string $game, int $seen, int $clicked): array
    {
        $group = HomeCardExperiment::FIVE_GAMES;
        $cards = array_filter($this->cardsOf($sums, $group), fn (string $card): bool => HomeCards::gameFor($card) === $game);
        [$opened, $started, $played, $finished] = array_map(
            fn (string $metric): int => array_sum(array_map(fn (string $card): int => $this->count($sums, $group, self::ALL, $metric, 'card:'.$card), $cards)),
            ['card_clicked', 'card_started', 'card_played_60s', 'card_finished'],
        );

        return [
            $game,
            $seen,
            $clicked,
            $this->share($clicked, $seen),
            $this->ratio($started, $opened),
            $this->ratio($played, $started),
            $game === HomeCardEvents::ENDLESS_GAME ? self::DASH : $this->ratio($finished, $started),
        ];
    }

    /**
     * @return list<string>
     */
    private function pathHeaders(): array
    {
        return ['Clicked', 'Arrived / clicked', 'Started / arrived', 'Played 60 s / started', 'Played 60 s / clicked', 'Finished / started', 'Finished / clicked'];
    }

    /**
     * @param  Sums  $sums
     * @return list<array<int, string|int>>
     */
    private function pathRows(array $sums, bool $everyCard): array
    {
        $rows = [];

        foreach ($this->groups() as $variant) {
            $labels = $everyCard ? [self::ALL, ...self::LABELS] : [self::ALL, ...array_values(array_intersect(self::LABELS, array_keys($sums[$variant] ?? [])))];

            foreach ($this->cardsOf($sums, $variant) as $card) {
                $endless = HomeCards::gameFor($card) === HomeCardEvents::ENDLESS_GAME;

                foreach ($labels as $label) {
                    $step = fn (string $metric): int => $this->count($sums, $variant, $label, $metric, 'card:'.$card);
                    [$clicked, $arrived, $started, $played, $finished] = array_map($step, ['card_clicked', 'card_arrived', 'card_started', 'card_played_60s', 'card_finished']);
                    $rows[] = [
                        $variant,
                        $card,
                        $label,
                        $label === self::ALL ? $this->countWithin($sums, $variant, '', 'slot_seen', 'card_slot:'.$card.':') : '',
                        $clicked,
                        $this->ratio($arrived, $clicked),
                        $this->ratio($started, $arrived),
                        $this->ratio($played, $started),
                        $this->ratio($played, $clicked),
                        $endless ? self::DASH : $this->ratio($finished, $started),
                        $endless ? self::DASH : $this->ratio($finished, $clicked),
                    ];
                }
            }
        }

        return $rows;
    }

    /**
     * @param  Sums  $sums
     * @return list<string>
     */
    private function cardsOf(array $sums, string $variant): array
    {
        $cards = [];

        foreach ($sums[$variant] ?? [] as $metrics) {
            foreach ($metrics as $dimensions) {
                foreach (array_keys($dimensions) as $dimension) {
                    $parts = explode(':', $dimension);

                    if (in_array($parts[0], ['card', 'card_slot'], true)) {
                        $cards[] = $parts[1];
                    }
                }
            }
        }

        return array_values(array_unique($cards));
    }

    private function printHeroPresses(CarbonImmutable $from, CarbonImmutable $to): void
    {
        $this->heading(sprintf('Presses in the hero, %s to %s', $from->toDateString(), $to->toDateString()));
        $this->line('Last day counted: '.(((string) config('home.hero.count_until')) ?: 'none').'.');
        $rows = DB::table(HomeCardFold::TABLE)
            ->where('experiment', $this->experimentId)
            ->whereBetween('stat_date', [$from->toDateString(), $to->toDateString()])
            ->where('metric', HomeCardEvents::HERO_PRESSED)
            ->groupBy('dimension')
            ->orderByDesc('total')
            ->orderBy('dimension')
            ->get(['dimension', DB::raw('sum(value) as total'), DB::raw('max(value) as largest')])
            ->map(fn (object $row): array => [(string) $row->dimension, (int) $row->total, (int) $row->largest])
            ->all();

        if ($rows === []) {
            $this->line('No presses.');

            return;
        }

        $this->line('Plain counts of every folded day, days left out above included. One person can press several times, and a day far above the others may be one browser. Each press is also one of the messages received above. An item that is not listed was not pressed.');
        $this->table(['Item', 'Presses', 'Largest day'], $rows);
    }

    private function heading(string $text): void
    {
        $this->newLine();
        $this->info($text);
    }

    private function share(int $count, int $total): string
    {
        return $total === 0 ? self::DASH : number_format(100 * $count / $total, 2).' %';
    }

    private function ratio(int $count, int $total): string
    {
        return $count.'/'.$total.' '.$this->share($count, $total);
    }

    /**
     * @param  array{0: float, 1: float}|null  $interval
     */
    private function interval(?array $interval): string
    {
        return $interval === null ? self::DASH : sprintf('%.2f to %.2f %%', 100 * $interval[0], 100 * $interval[1]);
    }

    /**
     * @param  array{difference: float, low: float, high: float}|null  $result
     * @return array{0: string, 1: string}
     */
    private function difference(?array $result): array
    {
        return [
            $result === null ? self::DASH : sprintf('%+.2f', 100 * $result['difference']),
            $result === null ? self::DASH : sprintf('%+.2f to %+.2f', 100 * $result['low'], 100 * $result['high']),
        ];
    }
}
