<?php

use App\Models\ChessArena;
use App\Models\User;
use App\Services\Chess\ChessResultService;
use Illuminate\Support\Str;

function chessContract(): array
{
    return json_decode((string) file_get_contents(base_path('tests/Fixtures/chess/contract.json')), true, 512, JSON_THROW_ON_ERROR);
}

function chessEnable(): void
{
    config()->set('chess.enabled', true);
    config()->set('chess.token_secret', 'chess-test-token-secret-0123456789abcdef');
    config()->set('chess.internal_secret', 'chess-test-internal-secret-0123456789ab');
    config()->set('chess.internal_allowlist', '');
    config()->set('chess.socket_url', 'https://chess.example.test');
}

function chessUser(int $id, string $username, array $attributes = []): User
{
    return User::factory()->create(['id' => $id, 'username' => $username, ...$attributes]);
}

function chessArena(array $attributes = []): ChessArena
{
    return ChessArena::query()->create([
        'public_id' => (string) Str::uuid(),
        'title' => 'Test arena',
        'time_control' => '5+3',
        'starts_at' => now()->subMinutes(10),
        'ends_at' => now()->addMinutes(50),
        ...$attributes,
    ]);
}

function chessMoves(int $plies): array
{
    $cycle = ['e2e4', 'e7e5', 'g1f3', 'b8c6', 'f1c4', 'f8c5', 'b1c3', 'g8f6', 'e1g1', 'd7d6'];

    return array_map(fn (int $i): string => $cycle[$i % 10], range(0, max(0, $plies - 1)));
}

function chessResultPayload(array $overrides = []): array
{
    $base = [
        'id' => (string) Str::uuid(),
        'mode' => 'quick',
        'control' => '5+3',
        'rated' => true,
        'rating_class' => 'blitz',
        'white_user_id' => 11,
        'black_user_id' => 12,
        'result' => 'white',
        'reason' => 'resign',
        'moves' => chessMoves(12),
        'ply_count' => 12,
        'arena_id' => null,
        'started_at' => 1797434000000,
        'ended_at' => 1797434300000,
    ];
    $payload = [...$base, ...$overrides];

    if (array_key_exists('ply_count', $overrides) && ! array_key_exists('moves', $overrides)) {
        $payload['moves'] = chessMoves((int) $overrides['ply_count']);
    }

    return $payload;
}

function chessStore(array $overrides = []): array
{
    return app(ChessResultService::class)->store(chessResultPayload($overrides));
}

function chessInternalHeaders(): array
{
    return ['X-Chess-Secret' => (string) config('chess.internal_secret')];
}
