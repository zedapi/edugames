<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

class InternalHealthController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $token = (string) config('edugames.internal_health.token', '');

        if ($token === '') {
            return response()->json(['message' => 'Not Found'], 404);
        }

        $provided = (string) $request->bearerToken();

        if ($provided === '' || ! hash_equals($token, $provided)) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $db = $this->databaseHealthy();
        $redis = $this->redisHealthy();

        return response()->json(
            ['db' => $db, 'redis' => $redis],
            $db && $redis ? 200 : 503,
        );
    }

    private function databaseHealthy(): bool
    {
        try {
            DB::select('select 1');

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function redisHealthy(): bool
    {
        try {
            return in_array((string) Redis::connection()->ping(), ['1', 'PONG'], true);
        } catch (\Throwable) {
            return false;
        }
    }
}
