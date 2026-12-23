<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\EnsuresTrustedBrowserRequest;
use App\Services\Games\FreeGameLeaderboardService;
use App\Support\QueryParam;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FreeGameRankingController extends Controller
{
    use EnsuresTrustedBrowserRequest;

    public function __construct(
        private readonly FreeGameLeaderboardService $freeGames,
    ) {}

    public function index(Request $request, string $locale, string $game): JsonResponse
    {
        $this->freeGames->config($game);

        return response()->json([
            'ok' => true,
            'cached' => true,
            // The guest name comes from the session-bound identity, never from a
            // query string: answering for an arbitrary name made this endpoint a
            // score oracle over first names.
            ...$this->freeGames->snapshot(
                $game,
                $request->user(),
                QueryParam::string($request, 'username'),
                $request->session(),
            ),
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function progress(Request $request, string $locale, string $game): JsonResponse
    {
        $this->freeGames->config($game);
        $this->ensureTrustedBrowserRequest($request);
        $request->validate(FreeGameLeaderboardService::TEXT_FIELD_RULES);

        return response()
            ->json(
                $this->freeGames->recordProgress(
                    $game,
                    $request->user(),
                    $request->all(),
                    (string) ($request->ip() ?: 'unknown'),
                    $request->session(),
                    (string) ($request->userAgent() ?: ''),
                ),
            )
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function store(Request $request, string $locale, string $game): JsonResponse
    {
        $this->freeGames->config($game);
        $this->ensureTrustedBrowserRequest($request);
        $request->validate(FreeGameLeaderboardService::TEXT_FIELD_RULES);

        return response()
            ->json(
                $this->freeGames->submit(
                    $game,
                    $request->user(),
                    $request->all(),
                    (string) ($request->ip() ?: 'unknown'),
                    $request->session(),
                    (string) ($request->userAgent() ?: ''),
                ),
            )
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }
}
