<?php

use App\Models\OnlineGameRoomReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

const REPORT_INTERNAL_SECRET = 'internal-secret-room-report-o92';

beforeEach(function (): void {
    config()->set('edugames.game_online.internal_secret', REPORT_INTERNAL_SECRET);
    config()->set('edugames.game_online.internal_allowlist', '');
});

it('rejects report posts that omit the internal secret', function (): void {
    $this->postJson('/api/game-online/reports', [
        'reporter_user_id' => 1,
        'reported_user_id' => 2,
        'room_code' => 'ABC123',
        'reason_code' => OnlineGameRoomReport::REASON_OTHER,
    ])->assertForbidden();
});

it('stores a report with a fixed reason code and no free text', function (): void {
    $reporter = User::factory()->create();
    $reported = User::factory()->create();

    $response = $this->withHeaders(['X-Game-Online-Secret' => REPORT_INTERNAL_SECRET])
        ->postJson('/api/game-online/reports', [
            'reporter_user_id' => $reporter->id,
            'reported_user_id' => $reported->id,
            'room_code' => 'abc123',
            'reason_code' => OnlineGameRoomReport::REASON_INAPPROPRIATE_NAME,
            'note' => 'this free text must be ignored',
        ]);

    $response->assertOk()->assertJsonPath('ok', true);

    $row = OnlineGameRoomReport::query()->first();
    expect($row)->not->toBeNull()
        ->and($row->reporter_user_id)->toBe($reporter->id)
        ->and($row->reported_user_id)->toBe($reported->id)
        ->and($row->room_code)->toBe('ABC123')
        ->and($row->reason_code)->toBe(OnlineGameRoomReport::REASON_INAPPROPRIATE_NAME)
        ->and($row->getAttributes())->not->toHaveKey('note');
});

it('refuses an unknown reason code', function (): void {
    $reporter = User::factory()->create();
    $reported = User::factory()->create();

    $this->withHeaders(['X-Game-Online-Secret' => REPORT_INTERNAL_SECRET])
        ->postJson('/api/game-online/reports', [
            'reporter_user_id' => $reporter->id,
            'reported_user_id' => $reported->id,
            'room_code' => 'ABC123',
            'reason_code' => 'free_text_abuse',
        ])
        ->assertStatus(422)
        ->assertJsonPath('ok', false)
        ->assertJsonPath('error', 'invalid_reason');

    expect(OnlineGameRoomReport::query()->count())->toBe(0);
});

it('refuses a room code that Node also refuses instead of repairing it', function (): void {
    $reporter = User::factory()->create();
    $reported = User::factory()->create();

    $this->withHeaders(['X-Game-Online-Secret' => REPORT_INTERNAL_SECRET])
        ->postJson('/api/game-online/reports', [
            'reporter_user_id' => $reporter->id,
            'reported_user_id' => $reported->id,
            'room_code' => 'ABC-123',
            'reason_code' => OnlineGameRoomReport::REASON_OTHER,
        ])
        ->assertStatus(422)
        ->assertJsonPath('error', 'invalid_room');

    expect(OnlineGameRoomReport::query()->count())->toBe(0);
});

it('refuses a self-report', function (): void {
    $user = User::factory()->create();

    $this->withHeaders(['X-Game-Online-Secret' => REPORT_INTERNAL_SECRET])
        ->postJson('/api/game-online/reports', [
            'reporter_user_id' => $user->id,
            'reported_user_id' => $user->id,
            'room_code' => 'ABC123',
            'reason_code' => OnlineGameRoomReport::REASON_OTHER,
        ])
        ->assertStatus(422)
        ->assertJsonPath('error', 'self_report');
});

it('keeps PHP and Node reason-code lists in lockstep', function (): void {
    $store = file_get_contents(base_path('realtime/lib/room-report-store.cjs'));
    expect($store)->not->toBeFalse();

    foreach (OnlineGameRoomReport::REASON_CODES as $code) {
        expect($store)->toContain('"'.$code.'"');
    }

    expect($store)->not->toContain('cheating');
});
