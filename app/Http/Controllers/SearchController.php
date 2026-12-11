<?php

namespace App\Http\Controllers;

use App\Http\Requests\SearchRequest;
use App\Services\Search\SearchService;
use App\Services\Search\UserRecentSearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;

class SearchController extends Controller
{
    public function index(SearchRequest $request, SearchService $search, UserRecentSearchService $recentSearches): View|JsonResponse
    {
        $payload = $this->payload($request, $search, 20, 'blocks');

        if (! $request->expectsJson() && $request->user() && $request->searchQuery()) {
            $recentSearches->remember($request->user(), $request->searchQuery(), $request->searchLocale());
        }

        if ($request->expectsJson()) {
            return response()->json($payload);
        }

        return view('pages.search.index', [
            'title' => __('search.page_title'),
            'search' => $payload,
        ]);
    }

    public function api(SearchRequest $request, SearchService $search): JsonResponse
    {
        return response()->json($this->payload($request, $search));
    }

    private function payload(SearchRequest $request, SearchService $search, int $defaultLimit = 12, string $defaultLayout = 'flat'): array
    {
        return $search->search(
            $request->user(),
            $request->searchQuery(),
            $request->searchType(),
            $request->searchLocale(),
            $request->has('limit') ? $request->searchLimit() : $defaultLimit,
            $request->searchPage(),
            $request->searchLayout($defaultLayout),
        );
    }
}
