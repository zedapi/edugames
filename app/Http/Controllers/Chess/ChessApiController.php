<?php

namespace App\Http\Controllers\Chess;

use App\Http\Controllers\Controller;
use App\Http\Requests\Chess\BotGameRequest;
use App\Http\Requests\Chess\ReportGameRequest;
use App\Models\ChessBlock;
use App\Models\ChessGame;
use App\Models\ChessLessonProgress;
use App\Models\ChessReport;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Chess\ChessIdentity;
use App\Services\Chess\ChessSocketService;
use App\Services\Games\PlayCooldown;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Throwable;

class ChessApiController extends Controller
{
    public function __construct(
        private readonly ChessSocketService $socket,
        private readonly DailyAnalyticsService $analytics,
        private readonly PlayCooldown $cooldown,
    ) {}

    public function token(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->isBanned()) {
            return response()->json(['ok' => false, 'code' => 'account_banned'], 403);
        }

        try {
            return response()->json([
                'ok' => true,
                'token' => $this->socket->buildToken($request, $user),
                'expires_in' => $this->socket->expiresIn(),
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['ok' => false, 'code' => 'server_unavailable'], 503);
        }
    }

    public function botGame(BotGameRequest $request): Response
    {
        if ($this->cooldown->claim('free:chess')) {
            $this->analytics->recordGamePlay(DailyAnalyticsService::CONTEXT_FREE_GAME, 'chess');
        }

        return response()->noContent();
    }

    public function lesson(Request $request, string $lesson): JsonResponse
    {
        abort_unless(in_array($lesson, (array) config('chess.lesson_slugs'), true), 404);

        ChessLessonProgress::query()->firstOrCreate(
            ['user_id' => $request->user()->getKey(), 'lesson' => $lesson],
            ['completed_at' => now()],
        );

        return response()->json(['ok' => true, 'completed' => true]);
    }

    public function report(ReportGameRequest $request, string $game): JsonResponse
    {
        $user = $request->user();
        $stored = ChessGame::query()->where('public_id', $game)->first();

        abort_if($stored === null || $stored->sideOf((int) $user->getKey()) === null, 404);

        $opponentId = $stored->sideOf((int) $user->getKey()) === 'white' ? $stored->black_user_id : $stored->white_user_id;

        if ($opponentId === null) {
            return response()->json(['ok' => false, 'code' => 'opponent_unavailable'], 422);
        }

        $keys = ['chess_game_id' => $stored->getKey(), 'reporter_user_id' => $user->getKey()];

        try {
            return DB::transaction(function () use ($keys, $opponentId, $request): JsonResponse {
                $present = DB::table('users')->where('id', $opponentId)->whereNull('deleted_at')->sharedLock()->exists();

                if (! $present) {
                    return response()->json(['ok' => false, 'code' => 'opponent_unavailable'], 422);
                }

                if (ChessReport::query()->where($keys)->exists()) {
                    return response()->json(['ok' => true]);
                }

                ChessReport::query()->create([
                    ...$keys,
                    'reported_user_id' => $opponentId,
                    'reason' => (string) $request->validated('reason'),
                    'created_at' => now(),
                ]);

                return response()->json(['ok' => true], 201);
            });
        } catch (UniqueConstraintViolationException) {
            return response()->json(['ok' => true]);
        }
    }

    public function blocks(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->getKey();

        $blocked = ChessBlock::query()
            ->with('blocked:id,username')
            ->where('user_id', $userId)
            ->orderBy('id')
            ->limit((int) config('chess.limits.blocks'))
            ->get()
            ->filter(fn (ChessBlock $block): bool => $block->blocked !== null);

        $ids = $blocked->pluck('blocked_user_id')->map(fn (mixed $id): int => (int) $id)->all();

        $played = [];

        if ($ids !== []) {
            $asWhite = ChessGame::query()->where('white_user_id', $userId)->whereIn('black_user_id', $ids)->distinct()->pluck('black_user_id');
            $asBlack = ChessGame::query()->where('black_user_id', $userId)->whereIn('white_user_id', $ids)->distinct()->pluck('white_user_id');

            foreach ($asWhite->merge($asBlack) as $opponentId) {
                $played[(int) $opponentId] = true;
            }
        }

        return response()->json([
            'ok' => true,
            'blocked' => $blocked
                ->map(fn (ChessBlock $block): array => [
                    'pid' => ChessIdentity::pid($block->blocked_user_id),
                    'handle' => isset($played[(int) $block->blocked_user_id])
                        ? ChessIdentity::handle((int) $block->blocked_user_id, $block->blocked->username)
                        : ChessIdentity::handle((int) $block->blocked_user_id, null),
                ])
                ->values()
                ->all(),
        ]);
    }

    public function block(Request $request, string $publicUserId): JsonResponse
    {
        $user = $request->user();
        $targetId = ChessIdentity::userIdFromPid($publicUserId);

        if ($targetId === (int) $user->getKey()) {
            return response()->json(['ok' => false, 'code' => 'cannot_block_self'], 422);
        }

        if ($targetId === null) {
            return response()->json(['ok' => true]);
        }

        $keys = ['user_id' => $user->getKey(), 'blocked_user_id' => $targetId];

        try {
            return DB::transaction(function () use ($keys, $targetId, $user): JsonResponse {
                if (! DB::table('users')->where('id', $targetId)->whereNull('deleted_at')->sharedLock()->exists()) {
                    return response()->json(['ok' => true]);
                }

                if (ChessBlock::query()->where($keys)->exists()) {
                    return response()->json(['ok' => true]);
                }

                if (ChessBlock::query()->where('user_id', $user->getKey())->count() >= (int) config('chess.limits.blocks')) {
                    return response()->json(['ok' => false, 'code' => 'limit_reached'], 422);
                }

                ChessBlock::query()->create([...$keys, 'created_at' => now()]);

                return response()->json(['ok' => true]);
            });
        } catch (UniqueConstraintViolationException) {
            return response()->json(['ok' => true]);
        }
    }

    public function unblock(Request $request, string $publicUserId): JsonResponse
    {
        $targetId = ChessIdentity::userIdFromPid($publicUserId);

        if ($targetId !== null) {
            ChessBlock::query()
                ->where('user_id', $request->user()->getKey())
                ->where('blocked_user_id', $targetId)
                ->delete();
        }

        return response()->json(['ok' => true]);
    }
}
