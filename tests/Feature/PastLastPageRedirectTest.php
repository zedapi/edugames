<?php

use App\Http\Controllers\Concerns\RedirectsPastLastPage;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Games\GameHubCacheService;
use App\Support\BannedAccounts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\LengthAwarePaginator;

uses(RefreshDatabase::class);

function pastLastPageCaller(): object
{
    return new class
    {
        use RedirectsPastLastPage;

        public function call(LengthAwarePaginator $paginator): ?Illuminate\Http\RedirectResponse
        {
            return $this->redirectPastLastPage($paginator);
        }
    };
}

function paginatorOn(int $page, int $total): LengthAwarePaginator
{
    return new LengthAwarePaginator([], $total, 5, $page, ['path' => 'https://edugames.uz/uz/games']);
}

it('redirects a page number past the last page to the last page', function (): void {
    $redirect = pastLastPageCaller()->call(paginatorOn(page: 7, total: 10));

    expect($redirect)->not->toBeNull()
        ->and($redirect->getTargetUrl())->toBe('https://edugames.uz/uz/games?page=2');
});

it('serves an empty page that is still inside the declared range', function (): void {
    expect(pastLastPageCaller()->call(paginatorOn(page: 2, total: 10)))->toBeNull()
        ->and(pastLastPageCaller()->call(paginatorOn(page: 1, total: 0)))->toBeNull();
});

it('serves a hub page that a stale count left empty inside the range, instead of redirecting to itself', function (): void {
    $this->app->bind(GameHubCacheService::class, fn (): GameHubCacheService => new class(app(DailyAnalyticsService::class), app(BannedAccounts::class)) extends GameHubCacheService
    {
        public function rememberPublicPage(string $gameKey, array $filters, int $page, int $perPage, Closure $resolver): array
        {
            // What a stale hub entry looks like: a count from before the sets were unpublished.
            return ['ids' => [], 'total' => 50];
        }
    });

    $this->get('/uz/games/jeopardy?public_page=2')->assertOk();
});
