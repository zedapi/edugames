<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\DeleteRecentSearchRequest;
use App\Http\Requests\RecentSearchIndexRequest;
use App\Http\Requests\StoreRecentSearchRequest;
use App\Services\Search\UserRecentSearchService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

class UserRecentSearchController extends Controller
{
    public function index(RecentSearchIndexRequest $request, UserRecentSearchService $recentSearches): JsonResponse
    {
        return ApiResponse::success(
            'recent_searches_listed',
            'search.recent_listed',
            $recentSearches->list(
                $request->user(),
                $request->searchLocale(),
                $request->searchLimit(),
            ),
        );
    }

    public function store(StoreRecentSearchRequest $request, UserRecentSearchService $recentSearches): JsonResponse
    {
        return ApiResponse::success(
            'recent_search_saved',
            'search.recent_saved',
            $recentSearches->remember(
                $request->user(),
                $request->searchQuery(),
                $request->searchLocale(),
            ),
        );
    }

    public function destroy(DeleteRecentSearchRequest $request, UserRecentSearchService $recentSearches): JsonResponse
    {
        return ApiResponse::success(
            'recent_search_deleted',
            'search.recent_deleted',
            $recentSearches->forget(
                $request->user(),
                $request->searchQuery(),
                $request->searchLocale(),
            ),
        );
    }
}
