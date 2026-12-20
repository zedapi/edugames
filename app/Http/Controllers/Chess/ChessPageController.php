<?php

namespace App\Http\Controllers\Chess;

use App\Http\Controllers\Controller;
use App\Models\ChessArena;
use App\Models\ChessGame;
use App\Services\Chess\ChessPageData;
use App\Support\QueryParam;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ChessPageController extends Controller
{
    public function __construct(private readonly ChessPageData $pages) {}

    public function hub(Request $request, string $locale): View
    {
        return $this->render($request, $locale, 'hub', $this->pages->hub($request->user()));
    }

    public function ratings(Request $request, string $locale): View
    {
        return $this->render($request, $locale, 'ratings', [], ['boards' => $this->pages->boards($request->user())]);
    }

    public function bot(Request $request, string $locale): View|RedirectResponse
    {
        if (QueryParam::string($request, 'level') === '') {
            return redirect()->route('games.chess.hub', ['locale' => $locale, 'setup' => 'computer']);
        }

        return $this->render($request, $locale, 'bot', []);
    }

    public function play(Request $request, string $locale): RedirectResponse
    {
        $query = [];

        foreach (['code', 'control', 'challenge'] as $key) {
            $value = QueryParam::string($request, $key);

            if ($value !== '' && strlen($value) <= 64) {
                $query[$key] = $value;
            }
        }

        return redirect()->route('games.chess.hub', ['locale' => $locale, ...$query]);
    }

    public function game(Request $request, string $locale, string $game): View
    {
        $user = $request->user();
        $stored = ChessGame::query()->where('public_id', $game)->first();

        abort_if($stored !== null && $stored->sideOf((int) $user->getKey()) === null, 404);

        return $this->render($request, $locale, 'game', $this->pages->game($game, $stored, $user));
    }

    public function learn(Request $request, string $locale): View
    {
        return $this->render($request, $locale, 'learn', $this->pages->learn($request->user()));
    }

    public function lesson(Request $request, string $locale, string $lesson): View
    {
        abort_unless(in_array($lesson, (array) config('chess.lesson_slugs'), true), 404);

        return $this->render($request, $locale, 'lesson', $this->pages->lesson($request->user(), $lesson));
    }

    public function arenas(Request $request, string $locale): View
    {
        return $this->render($request, $locale, 'arenas', $this->pages->arenaLists());
    }

    public function arena(Request $request, string $locale, string $arena): View
    {
        $record = ChessArena::query()->where('public_id', $arena)->firstOrFail();

        return $this->render($request, $locale, 'arena', $this->pages->arena($record, $request->user()));
    }

    public function history(Request $request, string $locale): View
    {
        return $this->render($request, $locale, 'history', [], ['games' => $this->pages->history($request->user())]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $extra
     */
    private function render(Request $request, string $locale, string $page, array $data, array $extra = []): View
    {
        return view('pages.games.chess.'.$page, [
            'boot' => $this->pages->boot($locale, $request->user(), $data),
            'title' => __('chess.meta.title'),
            ...$extra,
        ]);
    }
}
