<?php

use Illuminate\Support\Facades\Lang;

/**
 * The online-quiz server acks refusals as hardcoded Uzbek sentences and the client's
 * `serverMessageMap` (resources/online-quiz/script.js) looks each translation up by that
 * exact sentence. A sentence the map does not carry reaches every locale as raw Uzbek
 * (`reports/full-audit/2026-09-24-qa.md` QA-01), so this scan holds the two files together
 * the way `OnlineGameAckTranslationPinTest` does for the game server.
 */

/** Ack values that are protocol codes the client branches on, not sentences a player reads. */
const ONLINE_QUIZ_ACK_CODES = ['unauthorized'];

function onlineQuizServerAckLiterals(): array
{
    $source = (string) file_get_contents(base_path('realtime/online-quiz-server.cjs'));

    preg_match_all('/\berror:\s*"([^"]+)"/u', $source, $matches);

    return array_values(array_unique($matches[1]));
}

function onlineQuizClientMessageMap(): array
{
    $source = (string) file_get_contents(base_path('resources/online-quiz/script.js'));

    if (! preg_match('/var serverMessageMap = \{(.*?)\n  \};/su', $source, $block)) {
        throw new RuntimeException('serverMessageMap not found in resources/online-quiz/script.js');
    }

    preg_match_all('/"([^"]+)":\s*\n?\s*"([a-z0-9_]+)"/u', $block[1], $matches, PREG_SET_ORDER);

    $map = [];

    foreach ($matches as $match) {
        $map[$match[1]] = $match[2];
    }

    return $map;
}

it('maps every refusal the quiz server acks to a client key', function (): void {
    $map = onlineQuizClientMessageMap();
    $unmapped = array_values(array_filter(
        onlineQuizServerAckLiterals(),
        static fn (string $sentence): bool => ! array_key_exists($sentence, $map)
            && ! in_array($sentence, ONLINE_QUIZ_ACK_CODES, true),
    ));

    expect($unmapped)->toBe([]);
});

it('translates every mapped quiz refusal in all five locales', function (): void {
    $missing = [];

    foreach (array_unique(array_values(onlineQuizClientMessageMap())) as $key) {
        foreach (['en', 'uz', 'ru', 'de', 'es'] as $locale) {
            if (! Lang::has('online-quiz.js.'.$key, $locale, false)) {
                $missing[] = $locale.':'.$key;
            }
        }
    }

    expect($missing)->toBe([]);
});
