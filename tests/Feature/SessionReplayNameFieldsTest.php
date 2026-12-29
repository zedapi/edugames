<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * @return array<string, list<string>> the class list of every input and textarea, keyed by id
 */
function fieldClassesById(string $html): array
{
    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$html);
    libxml_clear_errors();
    $classes = [];

    foreach (['input', 'textarea'] as $tag) {
        foreach ($document->getElementsByTagName($tag) as $field) {
            $classes[$field->getAttribute('id')] = preg_split('/\s+/', trim($field->getAttribute('class'))) ?: [];
        }
    }

    return $classes;
}

it('keeps typed names out of session replay on the rendered page', function (string $path, array $fields): void {
    $classes = fieldClassesById((string) $this->get($path)->assertOk()->getContent());

    foreach ($fields as $field) {
        expect($classes)->toHaveKey($field)
            ->and($classes[$field])->toContain('ym-disable-keys');
    }
})->with([
    'colours' => ['/uz/games/colors', ['player-name', 'mp-name-1', 'mp-name-2']],
    'memory' => ['/uz/games/memory', ['player-name', 'mp-name-1', 'mp-name-2']],
    'flags' => ['/uz/games/flags', ['player-name']],
    'mental arithmetic' => ['/uz/games/mental-arithmetic', ['player-name']],
    'online game' => ['/uz/games/online/627248', ['onlineJoinName', 'onlineJoinCode']],
    'quiz host' => ['/uz/games/online-quiz/live', ['oqHostName']],
    'quiz join' => ['/uz/games/online-quiz/room', ['oqPlayerName']],
]);

it('keeps typed names out of session replay in the play templates', function (string $file, string $marker): void {
    $source = (string) file_get_contents(resource_path($file));

    expect(preg_match_all('/<(?:input|textarea)\b[^>]*?'.preg_quote($marker, '/').'[^>]*/s', $source, $tags))->toBe(1)
        ->and(preg_match_all('/\sclass="([^"]*)"/', $tags[0][0], $class))->toBe(1)
        ->and(explode(' ', $class[1][0]))->toContain('ym-disable-keys');
})->with([
    'online tug name' => ['views/pages/games/online/create.blade.php', 'id="onlineSetupName"'],
    'online tug join name' => ['views/pages/games/online/partials/join.blade.php', 'id="onlineJoinName"'],
    'class list name' => ['views/pages/games/baraban.blade.php', 'id="rosterNameInput"'],
    'class list pupils' => ['views/pages/games/baraban.blade.php', 'id="rosterStudentsInput"'],
    'odd one out' => ['views/pages/games/odd-one-out.blade.php', 'name="username"'],
    'reading' => ['views/pages/games/speed-reading-board.blade.php', 'id="speed-reading-reader"'],
    'tug of war left' => ['views/pages/games/tug-of-war.blade.php', 'id="teamLeftName"'],
    'tug of war right' => ['views/pages/games/tug-of-war.blade.php', 'id="teamRightName"'],
    'tug of war maths left' => ['views/pages/games/tug-of-war.blade.php', 'id="teamLeftNameMath"'],
    'tug of war maths right' => ['views/pages/games/tug-of-war.blade.php', 'id="teamRightNameMath"'],
    'jeopardy team' => ['jeopardy/script.js', 'value="${escapeHtml(team.name)}"'],
]);

it('leaves session replay off when no setting names it', function (): void {
    config()->set('edugames.analytics.yandex', []);

    $this->get('/uz/games/colors')->assertOk()->assertSee('webvisor: false', false);
});
