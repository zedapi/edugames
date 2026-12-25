<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\EnsuresTrustedBrowserRequest;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Games\FlagGameDatasetService;
use App\Services\Games\FreeGameLeaderboardService;
use App\Services\Games\GuestRoundQuota;
use App\Services\Games\PlayCooldown;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class FreeGameController extends Controller
{
    use EnsuresTrustedBrowserRequest;

    public function __construct(
        private readonly FreeGameLeaderboardService $freeGames,
        private readonly FlagGameDatasetService $flags,
        private readonly DailyAnalyticsService $analytics,
        private readonly GuestRoundQuota $quota,
        private readonly PlayCooldown $cooldown,
    ) {}

    public function show(Request $request, string $locale, string $game): View
    {
        $config = $this->freeGames->config($game);
        $user = $request->user();
        $user?->loadMissing('profile');
        $username = trim((string) ($user?->name ?: $user?->profile?->display_name ?: $user?->username ?: ''));
        $flagDataset = $game === 'flags' ? $this->flags->forLocale($locale) : [];
        $questionCounts = $game === 'flags' ? $this->flags->questionCounts() : [];
        $leaderboardSnapshot = $this->freeGames->snapshot($game, $user, $username, $request->session());

        return view((string) $config['view'], [
            'gameKey' => $game,
            'gameConfig' => $config,
            'currentUsername' => $username,
            // No free game submits a form that reCAPTCHA guards, and the
            // standalone shell would otherwise newly load the third-party script.
            'loadRecaptcha' => false,
            'playToken' => $this->freeGames->playToken($game, $request->session()),
            'guestGate' => $this->quota->pageState($user, $request),
            'flagDataset' => $flagDataset,
            'questionCounts' => $questionCounts,
            'leaderboardSnapshot' => $leaderboardSnapshot,
            'multiplayerEnabled' => $this->multiplayerEnabledFor($user),
        ]);
    }

    public function rankings(Request $request, string $locale): View
    {
        $user = $request->user();
        $user?->loadMissing('profile');
        $username = trim((string) ($user?->name ?: $user?->profile?->display_name ?: $user?->username ?: ''));

        $games = collect(array_keys((array) config('games.free_games', [])))
            ->map(fn (string $slug): array => [
                'slug' => $slug,
                'config' => $this->freeGames->config($slug),
                ...$this->freeGames->topRankings($slug, FreeGameLeaderboardService::RATINGS_DEPTH, $user, $username, $request->session()),
            ])
            ->all();

        return view('pages.games.rankings', ['games' => $games]);
    }

    private function multiplayerEnabledFor(?User $user): bool
    {
        if (! (bool) config('games.free_games_multiplayer.plus_only')) {
            return true;
        }

        if ($user === null) {
            return false;
        }

        $active = $user->activeSubscription()->with('plan:id,code')->first();

        return $active !== null
            && strtolower((string) $active->plan?->code) !== FreeSubscriptionService::PLAN_CODE;
    }

    public function analytics(Request $request, string $locale, string $game): JsonResponse
    {
        $this->freeGames->config($game);
        $this->ensureTrustedBrowserRequest($request);
        $request->validate(FreeGameLeaderboardService::TEXT_FIELD_RULES);
        // A play counter anyone can increment without ever opening the page is
        // not a play counter.
        $this->freeGames->assertPlayToken($game, (string) $request->input('play_token', ''), $request->session());
        $this->recordPlay($request, $game);

        return response()->json(['ok' => true]);
    }

    /**
     * A page left open past the freshness window holds a token every endpoint now
     * refuses, and nothing on the client could mint another one, so play could only be
     * resumed by a manual reload. Minting here costs the same session and
     * trusted-browser proof the page load itself did.
     */
    public function playToken(Request $request, string $locale, string $game): JsonResponse
    {
        $this->freeGames->config($game);
        $this->ensureTrustedBrowserRequest($request);

        return response()
            ->json([
                'ok' => true,
                'play_token' => $this->freeGames->playToken($game, $request->session()),
                'csrf_token' => $request->session()->token(),
            ])
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function badWords(): JsonResponse
    {
        return response()
            ->json($this->freeGames->badWordsPayload())
            ->header('Cache-Control', 'public, max-age=3600');
    }

    public function startRound(Request $request, string $locale, string $game): JsonResponse
    {
        $this->freeGames->config($game);
        $this->ensureTrustedBrowserRequest($request);
        $request->validate(FreeGameLeaderboardService::TEXT_FIELD_RULES);

        // Count the play only once the play token validated, as the tug-of-war round
        // service already does: a replayed or forged token must not inflate the counter.
        $round = $this->freeGames->startRound(
            $game,
            $request->user(),
            $request->all(),
            (string) ($request->ip() ?: 'unknown'),
            (string) ($request->userAgent() ?: ''),
            $request->session(),
        );

        $this->recordPlay($request, $game);

        return response()
            ->json($round)
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    private function recordPlay(Request $request, string $game): void
    {
        if (! $this->cooldown->claim('free:'.$game)) {
            return;
        }

        $this->freeGames->analytics($game);
        $this->analytics->recordUserEvent(
            DailyAnalyticsService::EVENT_GAMEPLAY_START,
            $request->user(),
            $game,
        );
    }
}
