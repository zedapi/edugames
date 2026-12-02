<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\RedirectResponse;
use Illuminate\Pagination\LengthAwarePaginator;

trait RedirectsPastLastPage
{
    private function redirectPastLastPage(LengthAwarePaginator $paginator): ?RedirectResponse
    {
        // The declared range, not emptiness: a page that is empty *at* lastPage()
        // would otherwise redirect to itself for as long as the count is cached.
        if ($paginator->currentPage() <= $paginator->lastPage()) {
            return null;
        }

        return redirect()->to($paginator->url($paginator->lastPage()));
    }
}
