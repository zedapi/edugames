<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RecordVisitorAnalytics;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Games\OnlineGameService;
use App\Support\QueryParam;
use App\Support\StructuredData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Lang;
use Illuminate\View\View;
use Throwable;

class OnlineGameController extends Controller
{
    public function __construct(
        private readonly OnlineGameService $onlineGames,
    ) {}

    public function show(Request $request, string $locale): View|RedirectResponse
    {
        return $this->oldLinkRedirect($request, $locale) ?? view('pages.games.online.index', [
            'title' => __('games.online_title'),
            'seo' => [
                'json_ld' => StructuredData::gameBreadcrumbs(
                    (string) __('games.online_title'),
                    route('games.online', ['locale' => $locale]),
                ),
            ],
        ]);
    }

    public function create(Request $request, string $locale): View|RedirectResponse
    {
        if ($request->user() === null) {
            return redirect()->route('games.guest-gate.login', [
                'locale' => $locale,
                'path' => route('games.online.create', ['locale' => $locale], false),
            ]);
        }

        return $this->renderScreen($request, 'pages.games.online.create', 'create');
    }

    public function room(Request $request, string $locale, string $code, DailyAnalyticsService $analytics): View
    {
        $this->recordInviteOpened($request, $analytics, 'code');

        return $this->renderScreen($request, 'pages.games.online.room', 'room', roomCode: $code);
    }

    public function invite(Request $request, string $locale, string $token, DailyAnalyticsService $analytics): View
    {
        $this->recordInviteOpened($request, $analytics, 'invite');

        return $this->renderScreen($request, 'pages.games.online.room', 'invite', inviteToken: $token);
    }

    public function watch(Request $request, string $locale): View
    {
        $user = $request->user();

        return view('pages.games.online', [
            'title' => __('games.online_title'),
            'seo' => [],
            'currentUser' => $user ? [
                'id' => (int) $user->getAuthIdentifier(),
                'name' => (string) $user->name,
                'username' => (string) ($user->username ?: $user->name),
            ] : null,
            'spectatorMode' => true,
            ...$this->realtimeBoot($request),
        ]);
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
                'error' => OnlineGameService::clientRefusal('online-game.internal.user_not_found'),
                'error_code' => 'user_not_found',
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
                'error' => OnlineGameService::clientRefusal('online-game.internal.user_not_found'),
                'error_code' => 'user_not_found',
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
     * carries. Shared links carry `m` and the page drops it afterwards, so a reload is not
     * counted. Neither the invite token nor the room code is recorded.
     */
    private function recordInviteOpened(Request $request, DailyAnalyticsService $analytics, string $link): void
    {
        if (! $request->query->has('m') || RecordVisitorAnalytics::isBotAgent($request->userAgent())) {
            return;
        }

        $analytics->recordUserEvent(
            DailyAnalyticsService::EVENT_ONLINE_ROOM_INVITE_OPENED,
            $request->user(),
            $this->sharedMode($request).':'.$link,
        );
    }

    private function sharedMode(Request $request): string
    {
        $mode = strtolower(trim(QueryParam::string($request, 'm')));

        return in_array($mode, DailyAnalyticsService::ONLINE_ROOM_MODES, true)
            ? $mode
            : DailyAnalyticsService::ONLINE_ROOM_MODE_UNKNOWN;
    }

    private function oldLinkRedirect(Request $request, string $locale): ?RedirectResponse
    {
        $token = trim(QueryParam::string($request, 'invite'));

        if (preg_match('/\A[A-Za-z0-9_-]{8,80}\z/', $token) === 1) {
            return redirect()->route('games.online.invite', [
                'locale' => $locale,
                'token' => $token,
                'm' => $this->sharedMode($request),
            ]);
        }

        $refusal = $token !== '' ? 'invite_invalid' : null;

        foreach (['code', 'room'] as $key) {
            $value = trim(QueryParam::string($request, $key));
            $code = $this->roomCode($value);

            if ($code !== null) {
                return redirect()->route('games.online.room', [
                    'locale' => $locale,
                    'code' => $code,
                    'm' => $this->sharedMode($request),
                ]);
            }

            $refusal ??= $value !== '' ? 'room_code_invalid' : null;
        }

        if ($request->query->has('typed_code')) {
            $code = $this->roomCode(QueryParam::string($request, 'typed_code'));

            if ($code !== null) {
                return redirect()->route('games.online.room', ['locale' => $locale, 'code' => $code]);
            }

            $refusal ??= 'room_code_invalid';
        }

        return $refusal === null
            ? null
            : redirect()->route('games.online', ['locale' => $locale])->with('online_game_notice', $refusal);
    }

    private function roomCode(string $value): ?string
    {
        $digits = (string) preg_replace('/[\s\p{Pd}]+/u', '', $value);

        return preg_match('/\A[0-9]{6}\z/', $digits) === 1 ? $digits : null;
    }

    private function renderScreen(Request $request, string $view, string $screen, string $roomCode = '', string $inviteToken = ''): View
    {
        return view($view, [
            'title' => __('games.online_title'),
            'seo' => [],
            'screen' => $screen,
            'roomCode' => $roomCode,
            'inviteToken' => $inviteToken,
            'isAuthenticated' => $request->user() !== null,
            'chosenName' => (string) $request->user()?->username,
            ...$this->realtimeBoot($request),
        ]);
    }

    /**
     * @return array{wsAuthToken: string, wsSocketUrl: string, wsSocketPath: string, bootError: string}
     */
    private function realtimeBoot(Request $request): array
    {
        $boot = ['wsAuthToken' => '', 'wsSocketUrl' => '', 'wsSocketPath' => '/socket.io', 'bootError' => ''];

        try {
            $boot['wsAuthToken'] = $this->onlineGames->buildSocketToken($request, $request->user());
            $boot['wsSocketUrl'] = $this->onlineGames->socketUrl();
            $boot['wsSocketPath'] = $this->onlineGames->socketPath();

            if (trim($boot['wsSocketUrl']) === '') {
                throw new \RuntimeException('Online game socket url is not configured.');
            }
        } catch (Throwable $e) {
            report($e);
            $boot['bootError'] = (string) __('online-game.errors.server_unavailable');
        }

        return $boot;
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
