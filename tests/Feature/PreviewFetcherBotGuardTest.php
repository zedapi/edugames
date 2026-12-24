<?php

use App\Http\Middleware\RecordVisitorAnalytics;
use App\Services\Analytics\DailyAnalyticsService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `RecordVisitorAnalytics::isBotAgent()` is a shared refusal helper: eight callers read it, and
 * every one of them counts humans - the page-view counter (`isCountable()`), the pricing view,
 * the opened-invite event, `recordUserEvent()`'s gameplay events, `GamePlayStatsService`,
 * `FreeGameLeaderboardService` and `DailyAnalyticsService::visitorCountry()`. Widening it refuses
 * one more agent on all of them at once, which is the direction that cannot overstate a human.
 * The two seams pinned here are the page-view counter and the helper itself; the opened-invite
 * seam carries its own cases in `OnlineRoomInviteFunnelTest`.
 */
function guardedPageView(string $userAgent, bool $counted): void
{
    config(['edugames.analytics.visitor_cookie_enabled' => true]);

    $request = Request::create('/uz/games/online', 'GET');
    $request->headers->set('User-Agent', $userAgent);

    $analytics = Mockery::mock(DailyAnalyticsService::class);
    $analytics->shouldReceive('recordPageView')->times($counted ? 1 : 0);

    (new RecordVisitorAnalytics($analytics))->terminate(
        $request,
        new Response('<p>ok</p>', 200, ['Content-Type' => 'text/html; charset=UTF-8']),
    );
}

it('refuses a messenger that fetches a shared link for its preview', function (string $agent): void {
    expect(RecordVisitorAnalytics::isBotAgent($agent))->toBeTrue();
})->with([
    'WhatsApp' => ['WhatsApp/2.23.20.0 A'],
    'WhatsApp, iOS build' => ['WhatsApp/2.24.3.78 N'],
    'Viber' => ['Viber/22.4.0.0'],
]);

it('refuses the agents Google declares without the word bot', function (string $agent): void {
    expect(RecordVisitorAnalytics::isBotAgent($agent))->toBeTrue();
})->with([
    'Google-InspectionTool, mobile' => ['Mozilla/5.0 (Linux; Android 6.0.1; Nexus 5X Build/MMB29P) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Mobile Safari/537.36 (compatible; Google-InspectionTool/1.0)'],
    'Google-InspectionTool, desktop' => ['Mozilla/5.0 (compatible; Google-InspectionTool/1.0)'],
    'GoogleOther' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GoogleOther) Chrome/140.0.0.0 Safari/537.36'],
    'GoogleOther-Image' => ['GoogleOther-Image/1.0'],
    'Mediapartners-Google' => ['Mediapartners-Google'],
]);

it('still refuses every marker it carried before', function (string $agent): void {
    expect(RecordVisitorAnalytics::isBotAgent($agent))->toBeTrue();
})->with([
    'bot' => ['TelegramBot (like TwitterBot)'],
    'crawl' => ['Mozilla/5.0 (compatible; AhrefsSiteAudit/6.1; +crawler)'],
    'spider' => ['Mozilla/5.0 (compatible; YandexBot/3.0; spider)'],
    'slurp' => ['Mozilla/5.0 (compatible; Yahoo! Slurp)'],
    'facebookexternalhit' => ['facebookexternalhit/1.1'],
    'preview' => ['Mozilla/5.0 (compatible; Snapchat preview)'],
    'monitor' => ['UptimeRobot monitor/2.0'],
    'headless' => ['Mozilla/5.0 HeadlessChrome/140.0.0.0'],
    'wget' => ['Wget/1.21.3'],
    'curl' => ['curl/8.5.0'],
    'python-requests' => ['python-requests/2.31.0'],
    'httpclient' => ['Apache-HttpClient/4.5.13'],
    'no agent at all' => [''],
]);

// The widening must not swallow a person: a human arriving from a messenger carries the
// platform browser's agent, not the fetcher's bare "<App>/<version>".
it('still counts a person, including one who tapped the link inside a messenger', function (string $agent): void {
    expect(RecordVisitorAnalytics::isBotAgent($agent))->toBeFalse();
})->with([
    'Chrome on Android' => ['Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Mobile Safari/537.36'],
    'Safari on iOS' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1'],
    'Firefox on desktop' => ['Mozilla/5.0 (Windows NT 10.0; rv:129.0) Gecko/20100101 Firefox/129.0'],
    'the Google app on iOS' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) GSA/340.0.0 Mobile/15E148 Safari/604.1'],
    'the browser of a Google TV' => ['Mozilla/5.0 (X11; U; Linux i686; en-US) AppleWebKit/533.4 (KHTML, like Gecko) Chrome/5.0.375.127 Large Screen Safari/533.4 GoogleTV/162671'],
]);

it('keeps the page-view counter and the guard answering the same way', function (string $agent, bool $counted): void {
    guardedPageView($agent, $counted);

    expect(RecordVisitorAnalytics::isBotAgent($agent))->toBe(! $counted);
})->with([
    'WhatsApp preview fetch' => ['WhatsApp/2.23.20.0 A', false],
    'Viber preview fetch' => ['Viber/22.4.0.0', false],
    'GoogleOther fetch' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GoogleOther) Chrome/140.0.0.0 Safari/537.36', false],
    'a person on Android' => ['Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Mobile Safari/537.36', true],
]);
