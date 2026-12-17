<?php

namespace App\Http\Middleware;

use App\Support\QueryParam;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class LogGameRoundRefusals
{
    private const STATUSES = [403, 409, 422, 429];

    private const WINDOW_SECONDS = 60;

    public function handle(Request $request, Closure $next, string $game, string $endpoint): Response
    {
        $response = $next($request);
        $status = $response->getStatusCode();

        $unranked = $this->unrankedReason($response);

        if (in_array($status, self::STATUSES, true) || $unranked !== null) {
            $this->report(
                $game === '*' ? (string) $request->route('game') : $game,
                $endpoint,
                $unranked ?? $this->reason($response),
                $status,
                QueryParam::string($request, 'retry') === '1',
            );
        }

        return $response;
    }

    private function report(string $game, string $endpoint, string $reason, int $status, bool $retry): void
    {
        $context = [
            'game' => $game,
            'endpoint' => $endpoint,
            'reason' => $reason,
            'status' => $status,
        ];

        if ($retry) {
            $context['attempt'] = 'retry';
        }

        try {
            if (! Cache::add('games:round-refused:'.sha1($game.'|'.$endpoint.'|'.$reason.($retry ? '|retry' : '')), true, now()->addSeconds(self::WINDOW_SECONDS))) {
                return;
            }
        } catch (Throwable) {
            return;
        }

        Log::warning('games.round_refused', $context);
    }

    /**
     * A round the server declined to rank answers 200 with its cause in the body, so the
     * status alone cannot see it.
     */
    private function unrankedReason(Response $response): ?string
    {
        if (! $response instanceof JsonResponse) {
            return null;
        }

        $data = $response->getData(true);
        $payload = is_array($data) ? ($data['data'] ?? null) : null;

        if (! is_array($payload) || ($payload['ranked'] ?? null) !== false) {
            return null;
        }

        $reason = $payload['reason'] ?? null;

        return is_string($reason) && preg_match('/^[a-z0-9_]{1,48}$/', $reason) === 1
            ? 'unranked_'.$reason
            : 'unranked';
    }

    private function reason(Response $response): string
    {
        $data = $response instanceof JsonResponse ? $response->getData(true) : null;

        if (is_array($data)) {
            $code = $data['code'] ?? null;

            if (is_string($code) && preg_match('/^[a-z0-9_]{1,48}$/', $code) === 1) {
                return $code;
            }

            $error = $data['error'] ?? null;

            if (is_string($error) && preg_match('/^[A-Za-z ]{1,48}$/', $error) === 1) {
                return str_replace(' ', '_', strtolower(trim($error)));
            }

            if ($response->getStatusCode() === 422 && isset($data['errors'])) {
                return 'validation';
            }
        }

        return 'http_'.$response->getStatusCode();
    }
}
