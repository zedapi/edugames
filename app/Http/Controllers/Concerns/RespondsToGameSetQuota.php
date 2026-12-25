<?php

namespace App\Http\Controllers\Concerns;

use App\Models\ContentSet;
use App\Models\OnlineQuizSubject;
use App\Models\PremiumOffer;
use App\Models\User;
use App\Services\Audit\UserAuditLogService;
use App\Services\Billing\PremiumOfferService;
use App\Services\Games\CreationGate;
use App\Services\Games\GameSetQuota;
use App\Support\GameCreationLog;
use App\Support\Localization;
use App\Support\SafeExternalFailure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

trait RespondsToGameSetQuota
{
    private function gameSetRefusalResponse(GameSetQuota $quota, UserAuditLogService $audit, User $user, CreationGate $gate, Request $request): RedirectResponse
    {
        $reason = (string) $gate->reason;

        GameCreationLog::refused($reason, $gate->surface, $gate->planCode, $user);

        if ($reason === CreationGate::REASON_FAIR_USE) {
            $audit->recordAction($user, 'game.content_set.fair_use_blocked', $request, $this->gameSetFairUseAuditMetadata($quota, $user, $gate->surface));

            return $this->gameSetFairUseResponse($quota);
        }

        return $this->gameSetLimitResponse($reason, $gate->renewsWithPlan);
    }

    private function gameSetConsumeRefusal(GameSetQuota $quota, UserAuditLogService $audit, User $user, string $surface, Request $request): RedirectResponse
    {
        $gate = $quota->creationGate($user, $surface, false);

        if ($gate->allowed) {
            $gate = new CreationGate($surface, false, true, $quota->exhaustedReason($user), 0, null, null, [], $gate->planCode, $gate->renewsWithPlan);
        }

        return $this->gameSetRefusalResponse($quota, $audit, $user, $gate, $request);
    }

    private function gameSetLimitResponse(string $reason, bool $renewsWithPlan): RedirectResponse
    {
        [$message, $linkKey] = match (true) {
            $reason === CreationGate::REASON_FREE_SCOPED_USED => ['games.errors.game_set_limit_reached_scoped', 'games.errors.paid_plan_link'],
            $reason === CreationGate::REASON_MONTHLY_EXHAUSTED && ! $renewsWithPlan => ['games.errors.game_set_limit_reached_monthly', 'games.errors.higher_plan_link'],
            default => ['games.errors.game_set_limit_reached', 'games.errors.higher_plan_link'],
        };
        $link = (string) __($linkKey);

        return back()
            ->withInput()
            ->with('error', __($message, ['link' => $link]))
            ->with('error_action', [
                'label' => $link,
                'url' => Localization::path('/pricing'),
            ]);
    }

    private function gameSetBusyResponse(GameSetQuota $quota, User $user, string $surface): RedirectResponse
    {
        GameCreationLog::refused(GameCreationLog::REASON_BUSY, $surface, $quota->planCode($user), $user);

        return back()
            ->withInput()
            ->with('error', __('games.errors.game_set_busy'));
    }

    private function gameSetFairUseResponse(GameSetQuota $quota): RedirectResponse
    {
        return back()
            ->withInput()
            ->with('error', __('games.errors.game_set_fair_use_reached', [
                'limit' => $quota->fairUseLimit(),
                'days' => $quota->fairUseWindowDays(),
            ]));
    }

    /**
     * @return array<string, int|string|null>
     */
    private function gameSetFairUseAuditMetadata(GameSetQuota $quota, User $user, string $surface): array
    {
        return [
            'result' => 'fair_use_blocked',
            'game_key' => $surface,
            'plan_code' => $user->activeSubscription?->plan?->code,
            'affected_count' => $quota->fairUseCreatedCount($user),
        ];
    }

    private function showsCreationLimit(Request $request, CreationGate $gate): bool
    {
        return ! $gate->allowed && ! $request->session()->hasOldInput();
    }

    /**
     * @param  array{label: string, image: string, hub_url: string}  $gameMeta
     */
    private function creationLimitView(User $user, CreationGate $gate, array $gameMeta, string $title): View
    {
        GameCreationLog::gateShown($gate, $user);

        $offer = $this->creationLimitOffer($user);

        return view('pages.games.create-limit', [
            'title' => $title,
            'gameMeta' => $gameMeta,
            'creationGate' => $gate,
            'creationLimit' => $this->creationLimitData($gate, $offer['premiumOffer'] !== null),
            ...$offer,
        ]);
    }

    /**
     * The refusal screen is where the buyer has just been told they are out of room, and the
     * owner put the staged discount on it (2026-12-22). It is an addition to the screen and never
     * the screen itself: a failure inside the programme here would hide the limit the buyer came
     * for, not only the offer.
     *
     * @return array{premiumOffer: PremiumOffer|null, premiumAmounts: array<string, int|string>|null}
     */
    private function creationLimitOffer(User $user): array
    {
        $absent = ['premiumOffer' => null, 'premiumAmounts' => null];

        try {
            $offers = app(PremiumOfferService::class);
            $offer = $offers->offerFor($user);
            $amounts = $offer === null ? null : $offers->displayAmounts($user, $offer);

            if ($offer === null || $amounts === null) {
                return $absent;
            }

            $offers->markShown($offer);
            $offers->recordSurface($offer, PremiumOfferService::SURFACE_CREATION_LIMIT);

            return ['premiumOffer' => $offer, 'premiumAmounts' => $amounts];
        } catch (\Throwable $failure) {
            // Never getMessage(): a QueryException interpolates its bindings, one of which is the code.
            Log::error('offer.creation_limit_render_failed', SafeExternalFailure::context($failure));

            return $absent;
        }
    }

    /**
     * @return array{reason: string, title: string, message: string, renewal: string|null, actions: list<array{label: string, url: string, icon: string}>, freeGames: list<array{label: string, image: string, url: string}>}|null
     */
    private function creationLimitData(CreationGate $gate, bool $offerShown = false): ?array
    {
        if ($gate->allowed || $gate->reason === null) {
            return null;
        }

        $quota = app(GameSetQuota::class);
        $locale = app()->getLocale();
        $actions = [];
        $set = $gate->existingSet;

        if ($set instanceof ContentSet) {
            $actions[] = ['label' => (string) __('games.creation_gate.actions.edit_existing'), 'url' => route('games.edit', ['locale' => $locale, 'contentSet' => $set]), 'icon' => 'edit'];
            $actions[] = ['label' => (string) __('games.creation_gate.actions.play_other'), 'url' => route('games.show', ['locale' => $locale, 'contentSet' => $set]), 'icon' => 'play-circle'];
        } elseif ($set instanceof OnlineQuizSubject) {
            $actions[] = ['label' => (string) __('games.creation_gate.actions.edit_existing'), 'url' => route('games.online-quiz.subjects.edit', ['locale' => $locale, 'subject' => $set]), 'icon' => 'edit'];
        }

        if ($gate->reason === CreationGate::REASON_FAIR_USE) {
            $actions[] = ['label' => (string) __('games.creation_gate.actions.contact_support'), 'url' => route('support.create', ['locale' => $locale]), 'icon' => 'support'];
        } elseif (! $offerShown) {
            // The plans page quotes the list price, because the discount lives in the session the
            // offer's own post writes. Both on one screen would state two prices for one plan.
            $actions[] = ['label' => (string) __('games.creation_gate.actions.see_plans'), 'url' => Localization::path('/pricing'), 'icon' => 'crown'];
        }

        return [
            'reason' => $gate->reason,
            'title' => (string) __('games.creation_gate.title.'.$gate->reason),
            'message' => (string) __('games.creation_gate.reason.'.$gate->reason, [
                'limit' => $quota->fairUseLimit(),
                'days' => $quota->fairUseWindowDays(),
            ]),
            'renewal' => match (true) {
                $gate->renewsAt === null => null,
                $gate->renewsWithPlan => (string) __('games.creation_gate.renews_with_plan'),
                default => (string) __('games.creation_gate.renews_on', ['date' => $gate->renewsAt->format('d.m.Y')]),
            },
            'actions' => $actions,
            'freeGames' => array_map(fn (string $surface): array => $this->creationSurfaceLink($surface), $gate->freeSurfacesLeft),
        ];
    }

    /**
     * @return array{label: string, image: string, url: string}
     */
    private function creationSurfaceLink(string $surface): array
    {
        if ($surface === GameSetQuota::SURFACE_ONLINE_QUIZ) {
            $meta = $this->onlineQuizCreationMeta();

            return ['label' => $meta['label'], 'image' => $meta['image'], 'url' => route('games.online-quiz.subjects.create', ['locale' => app()->getLocale()])];
        }

        $game = (array) config('games.supported_games.'.$surface, []);

        return [
            'label' => (string) __((string) ($game['label'] ?? $surface)),
            'image' => asset((string) ($game['image'] ?? '')),
            'url' => Localization::path('/games/create?game='.str_replace('_', '-', $surface)),
        ];
    }

    /**
     * @return array{label: string, image: string, hub_url: string}
     */
    private function onlineQuizCreationMeta(): array
    {
        $catalog = (array) config('games.catalog.online_quiz', []);

        return [
            'label' => (string) __((string) ($catalog['label'] ?? 'games.online_quiz_title')),
            'image' => asset((string) ($catalog['image'] ?? '')),
            'hub_url' => route('games.online-quiz.hub', ['locale' => app()->getLocale()]),
        ];
    }
}
