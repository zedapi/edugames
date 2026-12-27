<?php

namespace App\Http\Middleware;

use App\Services\Lessons\LessonRatings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureLessonRatingEnabled
{
    public function __construct(private readonly LessonRatings $ratings) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->ratings->enabled(), 404);

        return $next($request);
    }
}
