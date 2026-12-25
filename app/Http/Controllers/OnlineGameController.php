<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RecordVisitorAnalytics;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Games\OnlineGameService;
use App\Support\QueryParam;
use App\Support\StructuredData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Lang;
use Illuminate\View\View;
use Throwable;

class OnlineGameController extends Controller
{
    public function __construct(
        private readonly OnlineGameService $onlineGames,
    ) {}

    public function show(Request $request, DailyAnalyticsService $analytics): View
    {
        $this->recordInviteOpened($request, $analytics);

        return $this->renderPage($request, false);
    }

    public function watch(Request $request): View
    {
        return $this->renderPage($request, true);
    }

    public function token(Request $request): JsonResponse
    {
        try {
            return response()->json([
                'ok' => true,
                'token' => $this->onlineGames->buildSocketToken($request, $request->user()),
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'ok' => false,
                'error' => __('online-game.errors.server_unavailable'),
            ], 503);
        }
    }

    public function translations(Request $request, string $locale): JsonResponse
    {
        abort_unless(
            in_array($locale, array_keys(config('localization.enabled', [])), true),
            404,
        );

        try {
            return response()->json([
                'ok' => true,
                'locale' => $locale,
                'messages' => [
                    ...Lang::get('online-game', [], $locale),
                    'shell' => Lang::get('game_shell', [], $locale),
                ],
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'ok' => false,
                'error' => __('online-game.errors.server_unavailable'),
            ], 503);
        }
    }

    public function catalog(Request $request): JsonResponse
    {
        $this->onlineGames->authorizeInternalRequest($request);

        $user = $this->resolveInternalUser($request);
        if (! $user) {
            return response()->json([
                'ok' => false,
                'error' => OnlineGameService::clientRefusal('online-game.errors.user_not_found'),
            ], 404);
        }

        return response()->json([
            'ok' => true,
            'subjects' => $this->onlineGames->catalogForUser($user, $request->boolean('public_room')),
        ]);
    }

    public function contentSet(Request $request, int $contentSetId): JsonResponse
    {
        $this->onlineGames->authorizeInternalRequest($request);

        $user = $this->resolveInternalUser($request);
        if (! $user) {
            return response()->json([
                'ok' => false,
                'error' => OnlineGameService::clientRefusal('online-game.errors.user_not_found'),
            ], 404);
        }

        $bundle = $this->onlineGames->questionBundleForUser(
            $user,
            $contentSetId,
            $request->boolean('public_room'),
        );

        return response()->json($bundle, $bundle['ok'] ? 200 : 422);
    }

    public function report(Request $request): JsonResponse
    {
        $this->onlineGames->authorizeInternalRequest($request);

        $result = $this->onlineGames->storeRoomReport($request);

        if (! $result['ok']) {
            return response()->json([
                'ok' => false,
                'error' => $result['error'],
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'id' => $result['id'],
        ]);
    }

    /**
     * The invited guest arriving on the page, which is the one room-funnel stage no column
     * carries: it separates a link the host never shared from a link that was opened and
     * not acted on. The host has two share surfaces and the context tells them apart.
     * Neither the invite token nor the room code is recorded.
     */
    private function recordInviteOpened(Request $request, DailyAnalyticsService $analytics): void
    {
        $link = $this->sharedLinkKind($request);

        if ($link === '') {
            return;
        }

        if (RecordVisitorAnalytics::isBotAgent($request->userAgent())) {
            return;
        }

        $mode = strtolower(trim(QueryParam::string($request, 'm')));

        $analytics->recordUserEvent(
            DailyAnalyticsService::EVENT_ONLINE_ROOM_INVITE_OPENED,
            $request->user(),
            (in_array($mode, DailyAnalyticsService::ONLINE_ROOM_MODES, true)
                ? $mode
                : DailyAnalyticsService::ONLINE_ROOM_MODE_UNKNOWN).':'.$link,
        );
    }

    /**
     * `invite` is the QR modal's one-time token, `code` the durable room-code link the
     * Share button builds, also reachable through the legacy `room` parameter. A request
     * carrying both is the token surface: that is the link the guest actually followed.
     */
    private function sharedLinkKind(Request $request): string
    {
        if (trim(QueryParam::string($request, 'invite')) !== '') {
            return 'invite';
        }

        foreach (['code', 'room'] as $key) {
            if (trim(QueryParam::string($request, $key)) !== '') {
                return 'code';
            }
        }

        return '';
    }

    private function renderPage(Request $request, bool $spectatorMode): View
    {
        $user = $request->user();
        $wsAuthToken = '';
        $wsSocketUrl = '';
        $wsSocketPath = '/socket.io';
        $bootError = '';

        try {
            $wsAuthToken = $this->onlineGames->buildSocketToken($request, $user);
            $wsSocketUrl = $this->onlineGames->socketUrl();
            $wsSocketPath = $this->onlineGames->socketPath();

            if (trim($wsSocketUrl) === '') {
                throw new \RuntimeException('Online game socket url is not configured.');
            }
        } catch (Throwable $e) {
            report($e);
            $bootError = __('online-game.errors.server_unavailable');
        }

        return view('pages.games.online', [
            'title' => __('games.online_title'),
            'seo' => $spectatorMode ? [] : [
                'json_ld' => StructuredData::gameBreadcrumbs(
                    (string) __('games.online_title'),
                    route('games.online', ['locale' => app()->getLocale()]),
                ),
            ],
            'currentUser' => $user ? [
                'id' => (int) $user->getAuthIdentifier(),
                'name' => (string) $user->name,
                'username' => (string) ($user->username ?: $user->name),
            ] : null,
            'wsAuthToken' => $wsAuthToken,
            'wsSocketUrl' => $wsSocketUrl,
            'wsSocketPath' => $wsSocketPath,
            'spectatorMode' => $spectatorMode,
            'bootError' => $bootError,
        ]);
    }

    private function resolveInternalUser(Request $request): ?User
    {
        $userId = (int) $request->integer('user_id');
        if ($userId <= 0) {
            return null;
        }

        $user = User::query()->find($userId);

        return $user?->isBanned() ? null : $user;
    }
}
