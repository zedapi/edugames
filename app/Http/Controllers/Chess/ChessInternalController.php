<?php

namespace App\Http\Controllers\Chess;

use App\Http\Controllers\Controller;
use App\Http\Requests\Chess\StoreChessResultRequest;
use App\Models\ChessArena;
use App\Services\Chess\ChessArenaService;
use App\Services\Chess\ChessResultService;
use App\Services\Chess\ChessSocketService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ChessInternalController extends Controller
{
    public function __construct(
        private readonly ChessSocketService $socket,
        private readonly ChessArenaService $arenas,
        private readonly ChessResultService $results,
    ) {}

    public function arenas(Request $request): JsonResponse
    {
        $this->socket->authorizeInternalRequest($request);

        $now = now();

        $rows = ChessArena::query()
            ->whereNull('cancelled_at')
            ->where('ends_at', '>', $now)
            ->where('starts_at', '<=', $now->copy()->addMinutes((int) config('chess.arena.join_window_minutes')))
            ->orderBy('starts_at')
            ->limit(50)
            ->get()
            ->map(fn (ChessArena $arena): array => [
                'id' => $arena->public_id,
                'title' => $arena->title,
                'time_control' => $arena->time_control,
                'starts_at' => $arena->starts_at->getTimestampMs(),
                'ends_at' => $arena->ends_at->getTimestampMs(),
            ])
            ->all();

        return response()->json(['ok' => true, 'arenas' => $rows]);
    }

    public function standings(Request $request, string $arena): JsonResponse
    {
        $this->socket->authorizeInternalRequest($request);

        $record = ChessArena::query()->where('public_id', $arena)->firstOrFail();

        return response()->json(['ok' => true, 'rows' => $this->arenas->standings($record)]);
    }

    public function store(StoreChessResultRequest $request): JsonResponse
    {
        return response()->json($this->results->store($request->validated()));
    }
}
