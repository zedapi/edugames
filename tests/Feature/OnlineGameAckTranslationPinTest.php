<?php

use Tests\Support\OnlineGameAckLiterals;

/**
 * Every refusal the realtime server acks with is a hardcoded Uzbek sentence, and
 * translateText() (resources/game-online/script.js:334) looks its translation up
 * by that exact sentence — the sentence is the key. Edit a comma in
 * realtime/online-game-server.cjs and the lookup misses, translateText() returns
 * the source unchanged, and all five locales fall back to raw Uzbek with every
 * other test still green. These cases are the only thing holding the two files
 * together.
 */

/** Ack values the extractor cannot read as a static key, each deliberate. */
const ONLINE_GAME_ACK_UNREADABLE = [
    // The waiting-timeout sentence is built from a duration label and a tail,
    // so no whole sentence exists for translateText() to look up and no key can
    // pin it; only rewriting it server-side as one sentence would.
    'concatenation: formatWaitTimeoutLabel(roomWaitTimeoutSecondsFor(liveRoom)) + " ichida o\'yin boshlanmagani uchun room yopildi."',
    // `error: err.message.trim()` in getSubjectWithQuestions() forwards a refusal
    // Laravel itself worded, and only when `err.fromApp` marks it as such; an
    // internal throw is logged and replaced with the generic sentence below it.
    'dynamic expression: err.message.trim()',
    // `message: String(msg.message == null ? "" : msg.message)` — the support
    // relay carries a user's own text, not a refusal.
    'empty literal: message',
    // `var visibilityNotice = ""` — the deliberate "no notice" state.
    'empty literal: visibilityNotice',
    // `visibilityNotice: visibilityNotice` forwards the variable whose own
    // assignments this scan already reads.
    'pass-through: visibilityNotice',
];

/** Literals inside an ack expression that test a value instead of reaching a user. */
const ONLINE_GAME_ACK_COMPARISONS = [
    // `published.reason === "full" ? … : …`
    'full',
];

/**
 * Refusals the server acks that `lang/en/online-game.php` -> `js` does not carry.
 * Emptied on 2026-09-16: all 55 were translated into the five locales, so every
 * ack this scan reads is pinned. The list only ever shrinks — an entry added here
 * is a sentence four locales display in raw Uzbek.
 */
const ONLINE_GAME_ACK_ALLOWANCE = [];

/**
 * The refusals written somewhere other than the `reply()` call: a module const
 * reached through an identifier, and the two branches of a ternary. A scanner
 * that only reads literals sitting at `error:` reports green while leaving all
 * three unpinned.
 */
const ONLINE_GAME_INDIRECT_ACKS = [
    "Ochiq roomga qo'shilish uchun tizimga kiring.",
    "Ochiq roomlar ro'yxati to'lgan, room yopiq yaratildi.",
    "Room ro'yxatga qo'shilmadi, room yopiq yaratildi.",
];

/**
 * The three refusals lobbyAccessError() can return, in the order it tests them.
 * They are one enumeration behind one identifier, so a branch dropped from the
 * function leaves no literal at either ack site and only a list can see it.
 */
const ONLINE_GAME_LOBBY_ACCESS_ACKS = [
    'Ochiq roomlar hozircha yoqilmagan.',
    "Ochiq roomlar ro'yxatini ko'rish uchun tizimga kiring.",
    "O'yin xonasidan chiqmaguningizcha ro'yxat ochilmaydi.",
];

function onlineGameAckExtraction(): array
{
    return OnlineGameAckLiterals::extract(
        (string) file_get_contents(base_path('realtime/online-game-server.cjs')),
    );
}

/** @return array<string, string> */
function onlineGameJsMessages(): array
{
    $messages = require base_path('lang/en/online-game.php');

    return $messages['js'];
}

/**
 * The string literals one locale file writes itself. Reading the returned array
 * instead would merge en in through array_replace_recursive and report a key three
 * locales do not actually override.
 *
 * @return array<int, string>
 */
function onlineGameLocaleLiterals(string $locale): array
{
    $literals = [];

    foreach (token_get_all((string) file_get_contents(base_path("lang/{$locale}/online-game.php"))) as $token) {
        if (! is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
            continue;
        }

        $body = substr($token[1], 1, -1);
        $literals[] = $token[1][0] === "'"
            ? str_replace(["\\'", '\\\\'], ["'", '\\'], $body)
            : stripcslashes($body);
    }

    return $literals;
}

it('acks only sentences the js translation map can look up', function (): void {
    $extraction = onlineGameAckExtraction();
    $messages = onlineGameJsMessages();

    // An extractor that stopped seeing the server would make the assertions below
    // vacuous, so the scan states how much of the file it read. Both floors come
    // from what blinding one ack key actually costs, measured rather than guessed:
    // without `visibilityNotice` the scan reports 108 sites and 62 distinct acks,
    // without `message` 108 and 64, against 113 and 65 whole — so neither blinded
    // scan clears either floor.
    expect($extraction['sites'])->toBeGreaterThan(110);
    expect(count($extraction['acks']))->toBeGreaterThan(64);

    $unpinned = array_values(array_filter(
        array_keys($extraction['acks']),
        static fn (string $sentence): bool => ! array_key_exists($sentence, $messages),
    ));

    $missing = array_intersect_key(
        $extraction['acks'],
        array_flip(array_diff($unpinned, ONLINE_GAME_ACK_ALLOWANCE)),
    );

    // The boundary: a refusal absent from this map is displayed in raw Uzbek to
    // an English, Russian, German or Spanish player. Reword one of the allowed
    // sentences and it lands here too — the allowance is keyed on the text.
    expect($missing)->toBe([]);

    // The inversion: an entry the file no longer leaves unpinned is cover for
    // nothing and has to be removed.
    expect(array_values(array_diff(ONLINE_GAME_ACK_ALLOWANCE, $unpinned)))->toBe([]);
});

it('carries every acked sentence in all five locales', function (): void {
    $sentences = array_keys(onlineGameAckExtraction()['acks']);

    foreach (['uz', 'en', 'ru', 'de', 'es'] as $locale) {
        // The boundary the en-only pin above cannot see: lang/ru, lang/de and lang/es
        // are array_replace_recursive over lang/en, so a sentence added to en alone
        // reads green on all three merged arrays while they display English.
        expect(array_values(array_diff($sentences, onlineGameLocaleLiterals($locale))))->toBe([]);
    }
});

it('reads the refusals that are not written at the reply', function (): void {
    $extraction = onlineGameAckExtraction();
    $messages = onlineGameJsMessages();

    foreach (ONLINE_GAME_INDIRECT_ACKS as $sentence) {
        expect($extraction['acks'])->toHaveKey($sentence);
        expect($messages)->toHaveKey($sentence);
    }

    // The guest-join refusal is the most-seen sentence in the public-room build
    // and it is acked from both join paths; one const, two sites.
    expect($extraction['acks']["Ochiq roomga qo'shilish uchun tizimga kiring."])
        ->toHaveCount(2);
});

it('pins every branch the lobby access rule can refuse with', function (): void {
    $extraction = onlineGameAckExtraction();
    $messages = onlineGameJsMessages();

    foreach (ONLINE_GAME_LOBBY_ACCESS_ACKS as $sentence) {
        expect($extraction['acks'])->toHaveKey($sentence);
        expect($messages)->toHaveKey($sentence);

        // lobby:subscribe and lobby:page both refuse through the same helper, so
        // a branch reaching only one of them is a sentence one entry path never
        // shows.
        expect($extraction['acks'][$sentence])->toHaveCount(2);
    }

    foreach (['uz', 'ru', 'de', 'es'] as $locale) {
        expect(array_values(array_diff(
            ONLINE_GAME_LOBBY_ACCESS_ACKS,
            onlineGameLocaleLiterals($locale),
        )))->toBe([]);
    }
});

it('names every ack expression it could not read as a static key', function (): void {
    $extraction = onlineGameAckExtraction();

    // A concatenated or interpolated refusal is not a key and cannot be pinned;
    // the scan has to say so rather than pass over it.
    expect($extraction['skipped'])->toBe(ONLINE_GAME_ACK_UNREADABLE);
    expect($extraction['comparisons'])->toBe(ONLINE_GAME_ACK_COMPARISONS);
});

it('reports a concatenated ack whole instead of pinning its fragments', function (): void {
    $extraction = OnlineGameAckLiterals::extract(<<<'JS'
        socket.on("room:join", function (payload, ack) {
          if (!room) return ack({ ok: false, error: "Room " + code + " topilmadi." });
          ack({ ok: false, error: "Room topilmadi." });
        });
        JS);

    // Fragments of a built sentence are not keys. Recorded as acks, `"Room "`
    // and `" topilmadi."` would be allowed or pinned half a sentence at a time
    // while the sentence the player actually reads stayed untranslatable, so the
    // expression is reported unread and only the whole literal beside it is an ack.
    expect($extraction['acks'])->toBe(['Room topilmadi.' => [3]]);
    expect($extraction['skipped'])->toBe(['concatenation: "Room " + code + " topilmadi."']);
});
