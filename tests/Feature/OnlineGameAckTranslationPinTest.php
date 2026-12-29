<?php

use Illuminate\Support\Facades\Lang;

const ONLINE_GAME_TEXT_LOCALES = ['uz', 'en', 'ru', 'de', 'es'];

const ONLINE_GAME_PAGE_ONLY_ERRORS = ['server_unavailable', 'offline', 'timeout', 'replaced'];

const ONLINE_GAME_END_REASONS = [
    'rope', 'time', 'questions', 'decided', 'tiebreak', 'tiebreak_draw', 'idle', 'forfeit', 'disconnect', 'unfinished',
];

const ONLINE_GAME_CLOSED_CODES = ['wait_timeout', 'host_left', 'kicked', 'server_restart'];

/** @return array<string, string> */
function onlineGameServerSentences(): array
{
    $source = (string) file_get_contents(base_path('realtime/lib/online-match/codes.cjs'));

    expect(preg_match('/const SENTENCES = Object\.freeze\(\{(.*?)\n\}\);/s', $source, $block))->toBe(1);

    preg_match_all('/^  ([a-z_]+): ("(?:[^"\\\\]|\\\\.)*"),$/m', $block[1], $matches, PREG_SET_ORDER);

    expect(count($matches))->toBe(substr_count(trim($block[1]), "\n") + 1);

    return array_column(array_map(
        fn (array $match): array => [$match[1], json_decode($match[2], true)],
        $matches,
    ), 1, 0);
}

it('writes a text for every code of the room server and none for a code it does not know', function (string $locale): void {
    $codes = array_keys(onlineGameServerSentences());
    $written = array_keys(array_diff_key(
        Lang::get('online-game.errors', [], $locale),
        array_flip(ONLINE_GAME_PAGE_ONLY_ERRORS),
    ));

    expect(array_values(array_diff($codes, $written)))->toBe([])
        ->and(array_values(array_diff($written, $codes)))->toBe([])
        ->and(array_values(array_diff(ONLINE_GAME_PAGE_ONLY_ERRORS, array_keys(Lang::get('online-game.errors', [], $locale)))))->toBe([])
        ->and(array_values(array_intersect(ONLINE_GAME_PAGE_ONLY_ERRORS, $codes)))->toBe([]);
})->with(ONLINE_GAME_TEXT_LOCALES);

it('uses the sentence of the room server as the Uzbek text', function (): void {
    foreach (onlineGameServerSentences() as $code => $sentence) {
        expect(Lang::get('online-game.errors.'.$code, [], 'uz'))->toBe($sentence);
    }
});

it('names every ending and every closing in each language', function (string $locale): void {
    expect(array_keys(Lang::get('online-game.reasons', [], $locale)))->toEqualCanonicalizing(ONLINE_GAME_END_REASONS)
        ->and(array_keys(Lang::get('online-game.closed', [], $locale)))->toEqualCanonicalizing(ONLINE_GAME_CLOSED_CODES);
})->with(ONLINE_GAME_TEXT_LOCALES);

it('leaves no language on the English text merged in under it', function (string $locale): void {
    foreach (['errors', 'internal', 'reasons', 'closed', 'screens.entry'] as $group) {
        $english = Lang::get('online-game.'.$group, [], 'en');
        $own = Lang::get('online-game.'.$group, [], $locale);

        foreach ($english as $key => $text) {
            expect($own[$key])->not->toBe($text, "{$locale} {$group}.{$key}");
        }
    }
})->with(['uz', 'ru', 'de', 'es']);
