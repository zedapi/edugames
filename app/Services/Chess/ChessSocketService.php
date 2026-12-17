<?php

namespace App\Services\Chess;

use App\Models\ChessBlock;
use App\Models\User;
use App\Services\Games\OnlineGameService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

class ChessSocketService
{
    public function __construct(
        private readonly OnlineGameService $tokens,
        private readonly ChessRatingService $ratings,
    ) {}

    public function buildToken(Request $request, User $user): string
    {
        return $this->tokens->buildSocketToken(
            $request,
            $user,
            (int) config('chess.token_ttl_seconds'),
            (string) config('chess.token_secret'),
            'chess',
            [
                'pid' => ChessIdentity::pid($user->getKey()),
                'handle' => ChessIdentity::handle((int) $user->getKey(), $user->username),
                'ratings' => $this->ratings->claimsFor((int) $user->getKey()),
                'blocked' => $this->blockedPids((int) $user->getKey()),
            ],
        );
    }

    /**
     * @return list<string>
     */
    public function blockedPids(int $userId): array
    {
        return ChessBlock::query()
            ->where('user_id', $userId)
            ->orderBy('id')
            ->limit((int) config('chess.limits.blocks'))
            ->pluck('blocked_user_id')
            ->map(fn (int $id): string => ChessIdentity::pid($id))
            ->all();
    }

    public function expiresIn(): int
    {
        return (int) config('chess.token_ttl_seconds');
    }

    /**
     * @return array{url: string, path: string}|null
     */
    public function socket(): ?array
    {
        $url = $this->socketUrl();

        return $url === '' ? null : ['url' => $url, 'path' => $this->socketPath()];
    }

    public function socketUrl(): string
    {
        $configured = rtrim(trim((string) config('chess.socket_url', '')), '/');

        if ($configured !== '') {
            return $configured;
        }

        $host = trim((string) config('chess.host', ''));
        $port = (int) config('chess.port', 0);

        if ($host === '' || $port <= 0) {
            return '';
        }

        $scheme = trim((string) config('chess.socket_scheme'))
            ?: (parse_url((string) config('chess.app_url', config('app.url')), PHP_URL_SCHEME) ?: 'http');
        $defaultPort = $scheme === 'https' ? 443 : 80;

        return sprintf('%s://%s%s', $scheme, $host, $port === $defaultPort ? '' : ':'.$port);
    }

    public function socketPath(): string
    {
        $path = trim((string) config('chess.socket_path', '/socket.io-chess'));

        if ($path === '') {
            return '/socket.io-chess';
        }

        return str_starts_with($path, '/') ? $path : '/'.$path;
    }

    public function authorizeInternalRequest(Request $request): void
    {
        $expected = trim((string) config('chess.internal_secret', ''));
        $provided = trim((string) $request->header('X-Chess-Secret', ''));

        abort_if($expected === '' || $provided === '' || ! hash_equals($expected, $provided), 403);

        $allowlist = $this->internalAllowlist();

        if ($allowlist !== []) {
            abort_unless(IpUtils::checkIp((string) $request->ip(), $allowlist), 403);
        }
    }

    /**
     * @return list<string>
     */
    private function internalAllowlist(): array
    {
        $raw = config('chess.internal_allowlist', '');
        $list = is_array($raw) ? $raw : preg_split('/[\s,]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_filter(
            array_map(static fn ($ip): string => trim((string) $ip), $list ?: []),
            static fn (string $ip): bool => $ip !== '',
        ));
    }
}
