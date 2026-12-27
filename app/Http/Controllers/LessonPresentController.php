<?php

namespace App\Http\Controllers;

use App\Models\Lesson;
use App\Services\Lessons\LessonAccess;
use App\Services\Lessons\LessonCatalog;
use App\Support\ReturnPath;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class LessonPresentController extends Controller
{
    public function __invoke(Request $request, string $locale, string $slug, LessonCatalog $catalog, LessonAccess $access): Response
    {
        abort_unless($locale === LessonCatalog::LANGUAGE, 404);

        $user = $request->user();
        $lesson = $catalog->find($slug, $user);
        abort_if($lesson === null, 404);

        $full = $access->hasFull($user);
        $slides = $access->slides($user, $lesson);
        $total = count((array) ($lesson->document['slides'] ?? []));
        $left = $total - count($slides);
        $draft = $lesson->status === Lesson::STATUS_DRAFT;

        if ($left > 0 && $user === null) {
            ReturnPath::remember($request, $request->fullUrl());
        }

        $response = response()->view('pages.lessons.present', [
            'title' => $lesson->title.' - '.__('lessons.present.suffix'),
            'seo' => [
                'description' => $lesson->summary,
                'canonical' => route('lessons.show', ['locale' => $locale, 'slug' => $lesson->slug]),
                'robots' => $draft ? 'noindex, nofollow' : 'noindex, follow',
            ],
            'lesson' => $this->cut($lesson, $slides),
            'slides' => $slides,
            'total' => $total,
            'left' => $left,
            'full' => $full,
            'draft' => $draft,
            'guest' => $user === null,
        ]);

        if ($full) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }

    /**
     * @param  list<array<string, mixed>>  $slides
     */
    private function cut(Lesson $lesson, array $slides): Lesson
    {
        $document = $lesson->document;
        $shown = clone $lesson;
        $shown->document = [
            ...$document,
            'slides' => $slides,
            'art' => array_intersect_key($document['art'] ?? [], array_flip(array_column($slides, 'art'))),
        ];

        return $shown;
    }
}
