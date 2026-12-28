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

const INVITE_PAGE = '/uz/games/online/invite/abcdef123456';

const ROOM_PAGE = '/uz/games/online/123456';

const PERSON_AGENT = 'Mozilla/5.0 Chrome/140';

it('records an opened invite under the room mode the link carries, signed in or not', function (): void {
    $this->withHeader('User-Agent', PERSON_AGENT)->get(INVITE_PAGE.'?m=math')->assertOk();

    $user = User::factory()->create();
    $this->actingAs($user)->withHeader('User-Agent', PERSON_AGENT)->get(INVITE_PAGE.'?m=subject')->assertOk();

    expect(inviteOpens($this->recorded))->toBe([
        [DailyAnalyticsService::EVENT_ONLINE_ROOM_INVITE_OPENED, null, 'math:invite'],
        [DailyAnalyticsService::EVENT_ONLINE_ROOM_INVITE_OPENED, $user->getKey(), 'subject:invite'],
    ]);
});

it('records nothing for a page opened without the link mark, so a reload or a typed code is not counted', function (string $uri): void {
    $this->followingRedirects()->withHeader('User-Agent', PERSON_AGENT)->get($uri)->assertOk();

    expect(inviteOpens($this->recorded))->toBe([]);
})->with([
    'the entry page' => ['/uz/games/online'],
    'a mode with no link' => ['/uz/games/online?m=math'],
    'an empty invite parameter' => ['/uz/games/online?invite='],
    'an empty room code' => ['/uz/games/online?code='],
    'a reload of the room' => [ROOM_PAGE],
    'a reload of the invitation' => [INVITE_PAGE],
    'a typed code' => ['/uz/games/online?typed_code=123+456'],
    'a typed code with a forged mode' => ['/uz/games/online?typed_code=123456&m=math'],
]);

it('sends every old form of a link to its new address and counts it once', function (string $uri, string $target, string $context): void {
    $response = $this->withHeader('User-Agent', PERSON_AGENT)->get($uri)
        ->assertStatus(302)
        ->assertRedirect('http://localhost'.$target);

    expect(inviteOpens($this->recorded))->toBe([]);

    $this->withHeader('User-Agent', PERSON_AGENT)->get((string) $response->headers->get('Location'))->assertOk();

    expect(inviteOpens($this->recorded))->toBe([
        [DailyAnalyticsService::EVENT_ONLINE_ROOM_INVITE_OPENED, null, $context],
    ]);
})->with([
    'the shared room-code link' => ['/uz/games/online?code=123456&m=math', ROOM_PAGE.'?m=math', 'math:code'],
    'the legacy room parameter' => ['/uz/games/online?room=123456&m=subject', ROOM_PAGE.'?m=subject', 'subject:code'],
    'a code with spaces and dashes' => ['/uz/games/online?code=12-34+56&m=math', ROOM_PAGE.'?m=math', 'math:code'],
    'a room-code link with no mode' => ['/uz/games/online?code=123456', ROOM_PAGE.'?m=unknown', 'unknown:code'],
    'the invite token link' => ['/uz/games/online?invite=abcdef123456&m=math', INVITE_PAGE.'?m=math', 'math:invite'],
    'both, the token wins' => ['/uz/games/online?invite=abcdef123456&code=123456&m=math', INVITE_PAGE.'?m=math', 'math:invite'],
    'a mode outside the vocabulary' => ['/uz/games/online?invite=abcdef123456&m=quiz', INVITE_PAGE.'?m=unknown', 'unknown:invite'],
    'an array instead of a mode' => ['/uz/games/online?invite=abcdef123456&m[]=math', INVITE_PAGE.'?m=unknown', 'unknown:invite'],
    'an unknown parameter beside it' => ['/uz/games/online?code=123456&m=math&utm_source=x', ROOM_PAGE.'?m=math', 'math:code'],
]);

it('sends a typed code to the room without the link mark', function (): void {
    $this->get('/uz/games/online?typed_code=123%20456')
        ->assertStatus(302)
        ->assertRedirect('http://localhost'.ROOM_PAGE);
});

it('sends a bad value back to the clean entry page with the message at the code field', function (string $query, string $code = 'room_code_invalid'): void {
    $this->get('/uz/games/online?'.$query)
        ->assertStatus(302)
        ->assertRedirect('http://localhost/uz/games/online')
        ->assertSessionHas('online_game_notice', $code);

    $this->followingRedirects()->get('/uz/games/online?'.$query)
        ->assertOk()
        ->assertSee('id="onlineCodeNotice" role="alert"', false)
        ->assertSee(__('online-game.errors.'.$code, [], 'uz'));
})->with([
    'five digits' => ['code=12345'],
    'seven digits' => ['room=1234567'],
    'letters' => ['code=abc123'],
    'a short token' => ['invite=abc', 'invite_invalid'],
    'a token with other signs' => ['invite=abcdef%2F123456', 'invite_invalid'],
    'a typed word' => ['typed_code=salom'],
    'an empty typed code' => ['typed_code='],
]);

it('moves the old address without the plural to the entry page for good', function (): void {
    $this->get('/uz/game/online')->assertStatus(301)->assertRedirect('http://localhost/uz/games/online');
    $this->get('/uz/game/online?code=123456&m=math')
        ->assertStatus(301)
        ->assertRedirect('http://localhost/uz/games/online?code=123456&m=math');
});

it('records nothing for a fetcher that prefetches the shared link', function (string $agent): void {
    $this->withHeader('User-Agent', $agent)->get(INVITE_PAGE.'?m=math')->assertOk();
    $this->withHeader('User-Agent', $agent)->get(ROOM_PAGE.'?m=math')->assertOk();

    expect(inviteOpens($this->recorded))->toBe([]);
})->with([
    'Googlebot' => ['Googlebot/2.1'],
    'Telegram' => ['TelegramBot (like TwitterBot)'],
    'WhatsApp' => ['WhatsApp/2.23.20.0 A'],
    'Viber' => ['Viber/22.4.0.0'],
    'no agent at all' => [''],
]);

it('never records the invite token or anything else identifying in the event', function (): void {
    $this->withHeader('User-Agent', PERSON_AGENT)->get(INVITE_PAGE.'?m=math')->assertOk();

    $contexts = array_map(fn (array $row): ?string => $row[2], inviteOpens($this->recorded));

    expect($contexts)->toBe(['math:invite']);
    expect(DailyAnalyticsService::ONLINE_ROOM_MODES)->toBe(['math', 'subject']);
    expect(DailyAnalyticsService::ONLINE_ROOM_LINKS)->toBe(['invite', 'code']);
});
