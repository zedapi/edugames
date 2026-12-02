<?php

use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->recorded = [];
    $recorded = &$this->recorded;
    $this->partialMock(DailyAnalyticsService::class, function ($mock) use (&$recorded): void {
        $mock->shouldReceive('recordUserEvent')->andReturnUsing(
            function (string $event, $user = null, ?string $context = null) use (&$recorded): void {
                $recorded[] = [$event, $user?->getKey(), $context];
            },
        );
    });
});

function inviteOpens(array $recorded): array
{
    return array_values(array_filter(
        $recorded,
        fn (array $row): bool => $row[0] === DailyAnalyticsService::EVENT_ONLINE_ROOM_INVITE_OPENED,
    ));
}

it('records an opened invite under the room mode the link carries, signed in or not', function (): void {
    $this->withHeader('User-Agent', 'Mozilla/5.0 Chrome/140')
        ->get('/uz/games/online?invite=abcdef123456&m=math')
        ->assertOk();

    $user = User::factory()->create();
    $this->actingAs($user)
        ->withHeader('User-Agent', 'Mozilla/5.0 Chrome/140')
        ->get('/uz/games/online?invite=abcdef123456&m=subject')
        ->assertOk();

    expect(inviteOpens($this->recorded))->toBe([
        [DailyAnalyticsService::EVENT_ONLINE_ROOM_INVITE_OPENED, null, 'math:invite'],
        [DailyAnalyticsService::EVENT_ONLINE_ROOM_INVITE_OPENED, $user->getKey(), 'subject:invite'],
    ]);
});

it('records nothing when the page is opened without a shared link', function (string $uri): void {
    $this->withHeader('User-Agent', 'Mozilla/5.0 Chrome/140')->get($uri)->assertOk();

    expect(inviteOpens($this->recorded))->toBe([]);
})->with([
    'the plain room page' => ['/uz/games/online'],
    'a mode with no link' => ['/uz/games/online?m=math'],
    'an empty invite parameter' => ['/uz/games/online?invite='],
    'an empty room code' => ['/uz/games/online?code='],
]);

// The Share button a host on a phone presses builds the room-code link, not the QR
// modal's invite token, so counting only the token surface counts the rarer one.
it('records the room-code link the Share button builds, told apart from the invite token', function (string $uri, string $context): void {
    $this->withHeader('User-Agent', 'Mozilla/5.0 Chrome/140')->get($uri)->assertOk();

    expect(inviteOpens($this->recorded))->toBe([
        [DailyAnalyticsService::EVENT_ONLINE_ROOM_INVITE_OPENED, null, $context],
    ]);
})->with([
    'the shared room-code link' => ['/uz/games/online?code=123456&m=math', 'math:code'],
    'the legacy room parameter' => ['/uz/games/online?room=123456&m=subject', 'subject:code'],
    'a room-code link with no mode' => ['/uz/games/online?code=123456', 'unknown:code'],
    'the invite token link' => ['/uz/games/online?invite=abcdef123456&m=math', 'math:invite'],
    'both, the token wins' => ['/uz/games/online?invite=abcdef123456&code=123456&m=math', 'math:invite'],
]);

// A shared invite link is fetched by link-preview crawlers before any person opens it,
// so a crawler counted as an opener would answer the question with its own traffic.
it('records nothing for a fetcher that prefetches the shared link', function (string $agent): void {
    $this->withHeader('User-Agent', $agent)
        ->get('/uz/games/online?invite=abcdef123456&m=math')
        ->assertOk();

    expect(inviteOpens($this->recorded))->toBe([]);
})->with([
    'Googlebot' => ['Googlebot/2.1'],
    'Telegram' => ['TelegramBot (like TwitterBot)'],
    'WhatsApp' => ['WhatsApp/2.23.20.0 A'],
    'Viber' => ['Viber/22.4.0.0'],
    'no agent at all' => [''],
]);

it('records an unrecognised or absent mode as unknown and never guesses one', function (string $uri): void {
    $this->withHeader('User-Agent', 'Mozilla/5.0 Chrome/140')->get($uri)->assertOk();

    expect(inviteOpens($this->recorded))->toBe([
        [DailyAnalyticsService::EVENT_ONLINE_ROOM_INVITE_OPENED, null, 'unknown:invite'],
    ]);
})->with([
    'no mode' => ['/uz/games/online?invite=abcdef123456'],
    'a mode outside the vocabulary' => ['/uz/games/online?invite=abcdef123456&m=quiz'],
    'an array instead of a mode' => ['/uz/games/online?invite=abcdef123456&m[]=math'],
]);

it('never records the invite token or anything else identifying in the event', function (): void {
    $this->withHeader('User-Agent', 'Mozilla/5.0 Chrome/140')
        ->get('/uz/games/online?invite=abcdef123456&m=math')
        ->assertOk();

    $contexts = array_map(fn (array $row): ?string => $row[2], inviteOpens($this->recorded));

    expect($contexts)->toBe(['math:invite']);
    expect(DailyAnalyticsService::ONLINE_ROOM_MODES)->toBe(['math', 'subject']);
    expect(DailyAnalyticsService::ONLINE_ROOM_LINKS)->toBe(['invite', 'code']);
});
