<?php

namespace App\Services\Support\Ai;

use App\Models\AiSupportKnowledgeSnapshot;
use App\Support\LegalDocuments;
use App\Support\Localization;
use App\Support\Pricing\PlanFacts;
use App\Support\Pricing\PublicPricingFacts;
use App\Support\Pricing\PublicPricingFactsBuilder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class AiSupportKnowledge
{
    public const SCHEMA_VERSION = 2;

    public const LOCALES = ['uz', 'ru', 'en', 'de', 'es'];

    private const LEGAL_DOCUMENTS = ['refund', 'offer', 'privacy'];

    private const GUIDE = <<<'TEXT'
PLATFORM GUIDE (source_id prefix guide.*). Page names below are link ids for the "links" field; name the page in words and put its link id in "links" instead of writing an address.
- guide.games: The games catalog (link "games") lists the ready-made interactive games. Each game has its own page with its rules, and a game is played from that page.
- guide.game_sets: A game set is the list of questions one game is played with. A signed-in user creates a set from the game's own page or from the set builder (link "games_create"), within the limits of their plan; a set that is not finished is kept as a draft and can be completed later.
- guide.my_games: Sets the user created are on the "My games" page (link "my_games"), where they can be searched by game and by name, opened, edited, played again or deleted.
- guide.own_questions: The user writes the questions of their own set themselves, in the language they choose, and a question can carry a picture instead of or next to its text. Public ready-made sets can be played as they are.
- guide.play_class: A game is opened in the browser on the teacher's computer and shown on a projector or a board; teams or pupils are added in the game screen and the result stays on the screen at the end.
- guide.online_quiz: Online quiz (link "online_quiz") is the live classroom mode: the host opens a room and the pupils join that room with its PIN code from their own phones, without an account.
- guide.free_games: Some short games and every public set open without an account; signing in is needed to create own sets and to host a live room.
- guide.materials: AI materials (link "materials") create printable crosswords, math crosswords, worksheets and topic assignments. Each creation counts against the plan's limit for that material.
- guide.materials_saved: Created materials are kept on the saved materials page (link "materials_saved"), where they can be reopened, renamed, exported for printing, shared with a link or deleted.
- guide.library: The library (link "library") contains books that are read in the browser; access depends on the plan.
- guide.videos: Video lessons are watched on the videos page (link "videos"). Publishing a lesson there is possible only for accounts staff gave that right to.
- guide.plans: Plans, prices, limits and periods are on the pricing page (link "pricing"). The user's own plan and remaining limits can be read with the tools.
- guide.payments: Paid plans are bought from the pricing page. Past payments, receipts and saved cards are on the payments page (link "payments"). Payment problems, refunds and cancellations are handled only by staff.
- guide.account: The account is managed on the profile page (link "profile"), which has four tabs: profile details, security, sessions and history.
- guide.account_details: Full name, user name and country are changed on the profile page in the edit-details dialog. A user name is unique, from 3 to 32 Latin letters, digits and underscores, it cannot begin with a digit, and some names are reserved.
- guide.account_photo: A profile photo is uploaded, replaced or removed on the profile page.
- guide.account_password: A signed-in user changes their own password on the profile page, security tab (link "profile_security"): the "change password" button opens a dialog asking the current password, the new password and the new password again. The new password needs at least 8 characters with at least one letter and one digit and must differ from the old one. Sessions on the user's other devices end when it is saved. An account created through Google that never set a password is not asked for a current one and confirms through Google instead. When the sign-in is older than 15 minutes the identity is confirmed once more before the dialog opens.
- guide.account_password_forgot: A user who is not signed in uses the "forgot password" link on the sign-in page (link "forgot_password"): a code is sent to the account's e-mail address and a new password is set with it. A code is valid for 15 minutes.
- guide.account_email: The e-mail address is changed on the profile page in the edit-details dialog, in its e-mail block: a confirmation code is sent to the new address and entered there. A code is valid for 15 minutes and the new address must not belong to another account. The address can be changed once in 14 days, counted from the day the current address was last confirmed, which on a new account is its registration; the profile page shows how many days are left. Here too an older sign-in is confirmed once more first.
- guide.account_language: The site language is chosen from the language menu in the page header; the choice is kept on the account. The site is available in Uzbek, Russian, English, German and Spanish.
- guide.account_sessions: The sessions tab of the profile page lists the devices the account is signed in on; one device or all other devices can be signed out from there.
- guide.account_history: The history tab of the profile page shows the recent sign-ins to the account and the failed attempts.
- guide.account_notifications: Notifications are on the notifications page (link "notifications"). Which letters the account receives is chosen in the e-mail settings card of the security tab, and a browser may also be allowed to show notifications.
- guide.account_telegram: The security tab of the profile page can link the account to Telegram for notifications when that is switched on for the site; it can be unlinked there as well.
- guide.account_delete: The security tab of the profile page has a delete-account action. An account registered with an e-mail address confirms it with its current password; an account created through Google confirms it through Google. The profile and the content the user had not published are removed and the account cannot be used again, while the sets the user had already published stay on the site. Staff handle the request when the user cannot carry it out themselves, and an account with staff rights cannot delete itself.
- guide.assistant_limits: The assistant itself changes nothing on an account and makes no payment, refund, plan, e-mail, password or deletion change; it explains where the user does it. A request to make the change for the user, or a user who cannot sign in at all, is for staff.
- guide.support: Support tickets are on the support page (link "support"); a new ticket can be opened at link "support_new". Staff answer in the ticket.
- guide.teams: Schools and centres can buy a team licence for several teachers from the team tab of the pricing page, or ask for a quote at link "organizations_enquiry". A bought licence is managed on the organization page (link "organization"), where members, usage and billing are seen; the owner or an administrator of the organization invites a teacher by e-mail address, within the seats the licence holds.
- guide.devices: The site works on phones, tablets and computers in a browser; nothing needs to be installed.
- guide.other_pages: The site also has a questions-and-answers page (link "faq"), a blog, a search page, an about page and a contact page (link "contact").
TEXT;

    public function __construct(
        private readonly PublicPricingFactsBuilder $factsBuilder,
    ) {}

    /**
     * The snapshot the pointer names, rebuilt first when the live facts of this
     * locale or the static guide no longer match it (the missed-hook guard).
     */
    public function current(string $locale): AiSupportKnowledgeView
    {
        $locale = $this->normalizeLocale($locale);
        $snapshot = $this->pointed();
        $liveHash = $this->localeHash($this->factsBuilder->build($locale), $locale);

        if (! $snapshot instanceof AiSupportKnowledgeSnapshot
            || ($snapshot->facts_hashes[$locale] ?? null) !== $liveHash
            || ($snapshot->facts_hashes['_static'] ?? null) !== $this->staticHash()) {
            $snapshot = $this->rebuild();
        }

        return $this->view($snapshot, $locale);
    }

    public function rebuild(): AiSupportKnowledgeSnapshot
    {
        $content = [];
        $hashes = ['_static' => $this->staticHash()];

        foreach (self::LOCALES as $locale) {
            $facts = $this->factsBuilder->build($locale);
            $content[$locale] = $this->render($facts, $locale);
            $hashes[$locale] = $this->localeHash($facts, $locale);
        }

        $encoded = json_encode($content, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $version = hash('sha256', self::SCHEMA_VERSION.'|'.$encoded);

        try {
            $snapshot = AiSupportKnowledgeSnapshot::query()->create([
                'knowledge_version' => $version,
                'facts_hashes' => $hashes,
                'content' => $encoded,
                'created_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            $snapshot = AiSupportKnowledgeSnapshot::query()->where('knowledge_version', $version)->firstOrFail();
        }

        DB::table('ai_support_knowledge_pointer')->upsert(
            [['id' => 1, 'snapshot_id' => $snapshot->getKey(), 'updated_at' => now()]],
            ['id'],
            ['snapshot_id', 'updated_at'],
        );

        return $snapshot;
    }

    public function view(AiSupportKnowledgeSnapshot $snapshot, string $locale): AiSupportKnowledgeView
    {
        $content = json_decode($snapshot->content, true, 512, JSON_THROW_ON_ERROR);
        $entry = $content[$this->normalizeLocale($locale)] ?? null;

        if (! is_array($entry) || ! is_string($entry['text'] ?? null) || ! is_array($entry['registry'] ?? null)) {
            throw new \RuntimeException('knowledge_unavailable');
        }

        return new AiSupportKnowledgeView($snapshot->knowledge_version, $entry['text'], $entry['registry']);
    }

    private function pointed(): ?AiSupportKnowledgeSnapshot
    {
        $id = DB::table('ai_support_knowledge_pointer')->where('id', 1)->value('snapshot_id');

        return $id === null ? null : AiSupportKnowledgeSnapshot::query()->find($id);
    }

    private function localeHash(PublicPricingFacts $facts, string $locale): string
    {
        $translated = [
            'legal' => $this->legalSections($locale),
            'faq' => $this->faqSections($locale),
            'games' => $this->gameSections($locale),
        ];

        return hash('sha256', $facts->hash().'|'.hash('sha256', json_encode($translated, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));
    }

    private function staticHash(): string
    {
        return hash('sha256', self::SCHEMA_VERSION.'|'.self::GUIDE);
    }

    private function normalizeLocale(string $locale): string
    {
        $normalized = Localization::normalize($locale);

        return in_array($normalized, self::LOCALES, true) ? $normalized : 'uz';
    }

    /**
     * @return array{text: string, registry: array<string, list<string>>}
     */
    private function render(PublicPricingFacts $facts, string $locale): array
    {
        $lines = [];
        $registry = [];
        $add = function (string $sourceId, string $text) use (&$lines, &$registry): void {
            $lines[] = '- '.$sourceId.': '.$text;
            $registry[$sourceId] = self::numbersIn($text);
        };

        $lines[] = 'PRICING FACTS (locale '.$locale.', local card rails in UZS and the international card rail in its own currency, cite the source_id in claims):';

        foreach ($facts->plans as $plan) {
            $this->renderPlan($plan, $add);
        }

        if ($facts->team !== null) {
            $team = $facts->team;
            $add('pricing.team.name', $team->name.'; billed per seat; period: '.$team->periodLabel);
            $add('pricing.team.seats', 'seats from '.$team->seatMin.' to '.$team->seatMax.' online; larger organizations ask for a quote');
            $add('pricing.team.quote', 'for '.$team->quote['seats'].' seats the total is '.$team->quote['total_gross'].' UZS per year, '.$team->quote['unit_price'].' UZS per seat');

            foreach ($team->ladder as $index => $band) {
                $add('pricing.team.band.'.($index + 1), 'from '.$band['min_seats'].($band['max_seats'] === null ? ' seats up' : ' to '.$band['max_seats'].' seats').': '.number_format($band['unit_price_minor'] / 100, 0, '.', ' ').' UZS per seat per year');
            }

            foreach ($team->features as $feature) {
                $add('pricing.team.feature.'.$feature->key, $feature->label.($feature->detail !== null ? ' ('.$feature->detail.')' : ''));
            }
        } else {
            $lines[] = '- pricing.team: team licences are not offered right now.';
            $registry['pricing.team'] = [];
        }

        $add('pricing.international_rail', $facts->internationalRailAvailable
            ? 'international cards (Visa, Mastercard and similar) can be used at checkout through the international payment provider'
            : 'only local cards and local payment systems (Click, Paynet, Uzcard, Humo) are accepted right now');

        $limits = $facts->limits;
        $add('pricing.limits.questions', 'a game set holds up to '.$limits['questions']['free_max'].' questions on the free plan and up to '.$limits['questions']['paid_max'].' on paid plans');
        $add('pricing.limits.fair_use', 'unlimited game sets are subject to fair use: at most '.$limits['game_set_fair_use']['limit'].' new sets in any '.$limits['game_set_fair_use']['window_days'].' days');

        $lines[] = '';
        $lines[] = 'PUBLISHED POLICIES (cite legal.<document>.s<section>):';

        foreach ($this->legalSections($locale) as $sourceId => $text) {
            $add($sourceId, $text);
        }

        $lines[] = '';
        $lines[] = 'FREQUENTLY ASKED QUESTIONS (published on the site, cite faq.*):';

        foreach ($this->faqSections($locale) as $sourceId => $text) {
            $add($sourceId, $text);
        }

        $lines[] = '';
        $lines[] = 'HOW EACH GAME IS PLAYED (published on the site, cite games.*):';

        foreach ($this->gameSections($locale) as $sourceId => $text) {
            $add($sourceId, $text);
        }

        $lines[] = '';
        $lines[] = self::GUIDE;

        foreach (self::guideSources() as $sourceId => $numbers) {
            $registry[$sourceId] = $numbers;
        }

        return ['text' => implode("\n", $lines), 'registry' => $registry];
    }

    /**
     * Every source_id the static guide states, with the numbers it states, so a
     * guide line stays citable the moment it is written.
     *
     * @return array<string, list<string>>
     */
    private static function guideSources(): array
    {
        preg_match_all('/^- (guide\.\S+): (.+)$/mu', self::GUIDE, $matches, PREG_SET_ORDER);

        $sources = [];

        foreach ($matches as $match) {
            $sources[$match[1]] = self::numbersIn($match[2]);
        }

        return $sources;
    }

    /**
     * @return array<string, string>
     */
    private function faqSections(string $locale): array
    {
        $sections = [];

        foreach ((array) __('home.faq.items', [], $locale) as $key => $item) {
            if (is_array($item) && isset($item['question'], $item['answer'])) {
                $sections['faq.'.$key] = $item['question'].' '.$item['answer'];
            }
        }

        foreach ((array) __('games.hub_faq.items', [], $locale) as $key => $item) {
            if (is_array($item) && isset($item['question'], $item['answer'])) {
                $sections['faq.hub.'.$key] = $item['question'].' '.$item['answer'];
            }
        }

        foreach ((array) __('faq.sections', [], $locale) as $section => $group) {
            foreach ((array) ($group['items'] ?? []) as $key => $item) {
                if (is_array($item) && isset($item['question'], $item['answer'])) {
                    $sections['faq.'.$section.'.'.$key] = $item['question'].' '.$item['answer'];
                }
            }
        }

        return $sections;
    }

    /**
     * @return array<string, string>
     */
    private function gameSections(string $locale): array
    {
        $sections = [];

        foreach ((array) __('games.hub_about', [], $locale) as $game => $about) {
            if (! is_array($about)) {
                continue;
            }

            $steps = implode(' ', array_filter(
                (array) ($about['steps'] ?? []),
                static fn (mixed $step): bool => is_string($step) && $step !== '',
            ));

            $sections['games.'.$game.'.play'] = trim(
                (string) ($about['title'] ?? '').' '.(string) ($about['what'] ?? '').' '.$steps
            );
            $sections['games.'.$game.'.fit'] = (string) ($about['fit'] ?? '');

            foreach ((array) ($about['faq'] ?? []) as $index => $item) {
                if (is_array($item) && isset($item['question'], $item['answer'])) {
                    $sections['games.'.$game.'.faq.'.((int) $index + 1)] = $item['question'].' '.$item['answer'];
                }
            }
        }

        foreach ((array) __('games.free_game_about', [], $locale) as $game => $about) {
            if (! is_array($about)) {
                continue;
            }

            $sections['games.free.'.$game] = trim(
                (string) ($about['title'] ?? '').' '.(string) ($about['what'] ?? '').' '.(string) ($about['who'] ?? '')
            );
        }

        return array_filter($sections, static fn (string $text): bool => $text !== '');
    }

    /**
     * @param  callable(string, string): void  $add
     */
    private function renderPlan(PlanFacts $plan, callable $add): void
    {
        $prefix = 'pricing.plan.'.$plan->code;
        $add($prefix.'.price', $plan->name.': '.($plan->isFree ? 'free' : $plan->price.' UZS').'; period: '.$plan->periodLabel);

        // One text for both ladders: the price belongs to the rail, so a support answer can
        // quote the figure for the rail the user actually asks about.
        if ($plan->internationalPrice !== null && $plan->internationalCurrency !== null) {
            $add(
                $prefix.'.price_international',
                $plan->name.' on the international card rail: '.$plan->internationalPrice.' '.$plan->internationalCurrency,
            );
        }

        if ($plan->savings !== null) {
            $add($prefix.'.savings', 'saves '.$plan->savings['percent'].'% ('.$plan->savings['amount'].' UZS) compared with paying monthly');
        }

        foreach ($plan->features as $feature) {
            $add($prefix.'.feature.'.$feature->key, $feature->label.($feature->detail !== null ? ' ('.$feature->detail.')' : ''));
        }
    }

    /**
     * @return array<string, string>
     */
    private function legalSections(string $locale): array
    {
        $placeholders = LegalDocuments::placeholders($locale);
        $sections = [];

        foreach (self::LEGAL_DOCUMENTS as $document) {
            foreach ((array) __('legal.pages.'.$document.'.sections', [], $locale) as $index => $section) {
                if (! is_array($section)) {
                    continue;
                }

                $text = trim((string) ($section['title'] ?? '').'. '.(string) ($section['body'] ?? ''));

                foreach ((array) ($section['items'] ?? []) as $item) {
                    $text .= ' '.(string) $item;
                }

                $sections['legal.'.$document.'.s'.((int) $index + 1)] = strtr($text, $placeholders);
            }
        }

        return $sections;
    }

    /**
     * Tool output plus the exact claim source_id for each scalar field, so the model
     * cites tool.<name>.<field> instead of the bare tool name.
     *
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    public static function toolResultPayload(string $toolName, array $output): array
    {
        $claimSourceIds = [];

        foreach ($output as $key => $value) {
            if (is_scalar($value)) {
                $claimSourceIds[(string) $key] = 'tool.'.$toolName.'.'.$key;
            }
        }

        return [...$output, 'claim_source_ids' => $claimSourceIds];
    }

    /**
     * Every number a source states, digits only, so "69 000" and "69000" compare equal.
     *
     * @return list<string>
     */
    public static function numbersIn(string $text): array
    {
        $numbers = [];

        foreach (self::numberMatches($text) as $match) {
            $numbers[] = (string) preg_replace('/\D/', '', $match);

            foreach (preg_split('/[\s.,\/:-]+/u', $match) ?: [] as $part) {
                if ($part !== '') {
                    $numbers[] = $part;
                }
            }
        }

        return array_values(array_unique($numbers));
    }

    /**
     * Each number as written, digits only, so "29 000" is one number and never "29" plus "000".
     *
     * @return list<string>
     */
    public static function wholeNumbersIn(string $text): array
    {
        return array_values(array_unique(array_map(
            fn (string $match): string => (string) preg_replace('/\D/', '', $match),
            self::numberMatches($text),
        )));
    }

    /**
     * @return list<string>
     */
    private static function numberMatches(string $text): array
    {
        preg_match_all('/\d+(?:[\s.,\/:-]\d+)*/u', $text, $matches);

        return $matches[0];
    }
}
