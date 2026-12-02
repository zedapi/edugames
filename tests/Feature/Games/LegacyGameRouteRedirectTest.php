<?php

use Illuminate\Support\Str;

// A play page opened before the game routes were renamed keeps calling the old
// sub-endpoints; without these redirects every grading call 404s mid-lesson.
it('redirects the legacy play page to its canonical url', function (): void {
    $uuid = (string) Str::uuid();

    $this->get('/uz/games/'.$uuid.'/true-false')
        ->assertRedirect('/uz/games/true-false/'.$uuid)
        ->assertStatus(301);
});

it('redirects every legacy play sub-endpoint without dropping the request method', function (string $method, string $legacy, string $canonical): void {
    $uuid = (string) Str::uuid();

    $this->call($method, str_replace('{uuid}', $uuid, $legacy))
        ->assertRedirect(str_replace('{uuid}', $uuid, $canonical))
        ->assertStatus(308);
})->with([
    ['get', '/uz/games/{uuid}/tug-of-war/questions', '/uz/games/tug-of-war/{uuid}/questions'],
    ['post', '/uz/games/{uuid}/tug-of-war/rounds', '/uz/games/tug-of-war/{uuid}/rounds'],
    ['post', '/uz/games/{uuid}/tug-of-war/results', '/uz/games/tug-of-war/{uuid}/results'],
    ['get', '/uz/games/{uuid}/baraban/questions', '/uz/games/baraban/{uuid}/questions'],
    ['post', '/uz/games/{uuid}/grouping/check', '/uz/games/grouping/{uuid}/check'],
    ['get', '/uz/games/{uuid}/jeopardy/board', '/uz/games/jeopardy/{uuid}/board'],
    ['post', '/uz/games/{uuid}/true-false/check', '/uz/games/true-false/{uuid}/check'],
    ['post', '/uz/games/{uuid}/true-false/restart', '/uz/games/true-false/{uuid}/restart'],
]);
