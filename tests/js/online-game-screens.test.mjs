import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";

import { createPayload, normalizeChoice, readChoice, widensNumbers, writeChoice } from "../../resources/game-online/lobby/setup.js";
import { groupedCode, matchLine, seated, telegramHref, untilNextWrite, withMode } from "../../resources/game-online/lobby/invite.js";
import { clockText, SETUP_KEY, usableName } from "../../resources/game-online/shared.js";
import { joinCard } from "../../resources/game-online/lobby/join.js";

const memory = (initial = {}) => {
    const values = new Map(Object.entries(initial));
    return {
        getItem: (key) => (values.has(key) ? values.get(key) : null),
        setItem: (key, value) => values.set(key, String(value)),
    };
};

test("a first visit gets three minutes, mathematics and addition", () => {
    const choice = normalizeChoice();
    assert.equal(choice.time, 180);
    assert.equal(choice.mode, "math");
    assert.deepEqual(choice.operations, ["+"]);
    assert.equal(choice.opponent, "human");
    assert.equal(readChoice(memory()), null);
});

test("a stored choice comes back, rubbish in it does not", () => {
    const storage = memory();
    writeChoice(storage, { ...normalizeChoice(), opponent: "bot", time: 0, operations: ["*", "+"], name: "Ali" }, "Anvar");
    const stored = readChoice(storage);
    assert.equal(stored.opponent, "bot");
    assert.equal(stored.time, 0);
    assert.deepEqual(stored.operations, ["+", "*"]);
    assert.equal(stored.name, "Ali");
    const bad = readChoice(memory({ [SETUP_KEY]: JSON.stringify({ version: 1, time: 61, level: "god", accuracy: 101 }) }));
    assert.equal(bad.time, 180);
    assert.equal(bad.level, "medium");
    assert.equal(bad.accuracy, null);
    assert.equal(readChoice(memory({ [SETUP_KEY]: "{" })), null);
    assert.equal(readChoice(memory({ [SETUP_KEY]: JSON.stringify({ version: 2 }) })), null);
});

test("the chosen account name is never written to the device", () => {
    const storage = memory();
    writeChoice(storage, { ...normalizeChoice(), name: "Anvar" }, "Anvar");
    assert.equal(JSON.parse(storage.getItem(SETUP_KEY)).name, "");
});

test("own bot numbers are sent only when they were changed", () => {
    const bot = { ...normalizeChoice(), opponent: "bot", name: "Ali" };
    assert.deepEqual(createPayload(bot, { botName: "Bot" }).bot, { difficulty: "medium", name: "Bot" });
    assert.deepEqual(createPayload({ ...bot, accuracy: 60, reaction: 100 }, { botName: "Bot" }).bot, {
        difficulty: "medium",
        name: "Bot",
        accuracy: 0.6,
        minDelayMs: 360,
        maxDelayMs: 800,
    });
});

test("a bot room is never offered as public, a set room names its set", () => {
    const choice = { ...normalizeChoice(), name: " Ali ", mode: "subject", setId: 7 };
    const payload = createPayload(choice, { language: "uz", visibility: "public" });
    assert.equal(payload.subjectId, 7);
    assert.equal(payload.math, undefined);
    assert.equal(payload.teamName, "Ali");
    assert.equal(payload.visibility, "public");
    assert.equal(createPayload({ ...choice, opponent: "bot" }, { visibility: "public" }).visibility, "private");
    assert.equal("visibility" in createPayload(choice), false);
});

test("names are two to thirty two characters", () => {
    assert.equal(usableName(" a "), false);
    assert.equal(usableName("Al"), true);
    assert.equal(usableName("a".repeat(32)), true);
    assert.equal(usableName("a".repeat(33)), false);
});

test("the widened line stands only for a chosen operation at the chosen digits", () => {
    const widened = [{ operation: "/", difficulty: "1" }];
    assert.equal(widensNumbers({ operations: ["/"], digits: 1 }, widened), true);
    assert.equal(widensNumbers({ operations: ["/"], digits: 2 }, widened), false);
    assert.equal(widensNumbers({ operations: ["+"], digits: 1 }, widened), false);
});

test("the code, the time and the share links are written as the lobby shows them", () => {
    assert.equal(groupedCode("627248"), "627 248");
    assert.equal(clockText(760), "12:40");
    assert.equal(clockText(9), "0:09");
    assert.equal(withMode("https://a/uz/games/online/1", "math"), "https://a/uz/games/online/1?m=math");
    assert.equal(telegramHref("https://a/?m=math", "O'yin 627 248"), "https://t.me/share/url?url=https%3A%2F%2Fa%2F%3Fm%3Dmath&text=O'yin%20627%20248");
});

test("the time line is written once a minute and every second in the last two", () => {
    assert.equal(untilNextWrite(900000), 60000);
    assert.equal(untilNextWrite(150000), 30000);
    assert.equal(untilNextWrite(120000), 1000);
    assert.equal(untilNextWrite(61500), 500);
});

test("an empty seat is one that nobody holds", () => {
    assert.equal(seated({ connected: false, away: false }), false);
    assert.equal(seated({ connected: false, away: true }), true);
    assert.equal(seated(null), false);
});

test("the match line names operations and digits, or the set", () => {
    const t = (key) => key.split(".").pop();
    assert.equal(matchLine({ mode: "math", operations: ["+", "compare"], difficulty: "2", timeLimitSec: 0 }, t), "op_add, op_compare · digit_2 · time_0");
    assert.equal(matchLine({ mode: "subject", subjectName: "Ranglar", timeLimitSec: 60 }, t), "Ranglar · time_60");
});

const offer = { code: "111111", visibility: "private", ownSeat: "", hostName: "Anvar" };
const refused = (error_code, params = {}, more = {}) => ({ screen: "refused", offer: null, refusal: { error_code, params }, ...more });

test("every way of not getting in has one state and one way on", () => {
    const rows = [
        [{ screen: "checking", offer: null, refusal: null }, "wait", undefined, undefined],
        [refused("room_not_found"), "message", "errors.room_not_found", undefined],
        [refused("invite_invalid"), "message", "errors.invite_invalid", undefined],
        [refused("room_full"), "message", "errors.room_full", "new"],
        [refused("match_in_progress"), "message", "errors.room_full", "new"],
        [refused("same_account", {}, { offer: { ...offer, ownSeat: "host" } }), "message", "screens.join.same_account", "take-back"],
        [refused("same_account", {}, { offer: { ...offer, ownSeat: "guest" } }), "message", "screens.join.own_seat", "take-back"],
        [refused("room_finished"), "message", "errors.room_finished", "new"],
        [refused("already_in_room", { status: "open", code: "222222" }), "message", "screens.dialogs.switch_title", "join-leaving"],
        [refused("already_in_room", { status: "match", code: "222222" }), "message", "errors.already_in_room", "go-room"],
        [refused("server_error"), "message", "screens.join.server_away", "retry"],
        [refused("offline"), "message", "screens.join.server_away", "retry"],
        [refused("sign_in_required"), "message", "screens.join.public_sign_in", "sign-in"],
        [{ screen: "join", offer: { ...offer, visibility: "public" }, refusal: null }, "message", "screens.join.public_sign_in", "sign-in"],
        [{ screen: "closed", closed: { code: "kicked" } }, "message", "closed.kicked", "new"],
        [{ screen: "replaced" }, "message", "screens.join.replaced", "take-back"],
        [{ screen: "updating" }, "message", "screens.join.updating", undefined],
        [{ screen: "session_ended" }, "message", "screens.match.session_ended", "reload"],
    ];
    for (const [state, kind, title, run] of rows) {
        const card = joinCard(state, { signedIn: true });
        if (title === "screens.join.public_sign_in") {
            assert.equal(joinCard(state).primary.run, run, title);
            continue;
        }
        assert.equal(card.kind, kind, title);
        assert.equal(card.title, title);
        assert.equal(card.primary?.run, run, title);
    }
    assert.equal(joinCard(refused("room_not_found")).codeField, true);
    assert.equal(joinCard(refused("already_in_room", { status: "open", code: "222222" })).secondary.run, "go-room");
});

test("UI-09: a visitor finds the code field before the wall and is told about it", () => {
    for (const state of [refused("room_full"), refused("room_finished"), { screen: "closed", closed: { code: "kicked" } }]) {
        const card = joinCard(state);
        assert.deepEqual([card.primary, card.secondary.run, card.codeField, card.visitor], [undefined, "new", true, "screens.join.visitor_create"]);
        assert.equal(joinCard(state, { signedIn: true }).visitor, undefined);
    }
});

test("U-50: a viewer reads why he sees nothing, and his one way leads to the entry page", () => {
    const rows = [
        [refused("watch_invalid"), "screens.watch.expired", "screens.watch.expired_text"],
        [refused("room_not_found"), "screens.watch.expired", "screens.watch.expired_text"],
        [refused("watch_ended"), "errors.watch_ended", ""],
        [refused("watch_own_match"), "errors.watch_own_match", ""],
        [refused("kicked"), "closed.kicked", ""],
        [{ screen: "closed", closed: { code: "kicked" } }, "closed.kicked", ""],
        [{ screen: "closed", closed: { code: "server_restart" } }, "closed.server_restart", ""],
    ];
    for (const [state, title, note] of rows) {
        const card = joinCard(state, { viewer: true });
        assert.deepEqual([card.kind, card.title, card.note || ""], ["message", title, note]);
        assert.deepEqual([card.primary.label, card.primary.run], ["screens.watch.entry", "entry"], title);
        assert.equal(card.codeField, undefined, title);
        assert.equal(card.secondary, undefined, title);
    }
    assert.equal(joinCard(refused("offline"), { viewer: true }).primary.run, "retry");
    assert.equal(joinCard({ screen: "checking", offer: null, refusal: null }, { viewer: true }).kind, "wait");
});

test("the form stays for a refused name and comes back when the seat is free", () => {
    const named = joinCard({ screen: "join", offer, refusal: { error_code: "name_not_allowed" } });
    assert.equal(named.kind, "form");
    assert.equal(named.error, "name_not_allowed");
    const freed = joinCard(refused("not_in_room", {}, { offer }));
    assert.equal(freed.kind, "form");
    assert.equal(freed.error, "");
    assert.equal(joinCard({ screen: "join", offer: { ...offer, visibility: "public" }, refusal: null }, { signedIn: true }).kind, "form");
});

test("the room page takes the name rule, the code and the clock from the shared module and not from the setup", () => {
    const read = (path) => readFileSync(new URL(`../../resources/game-online/${path}`, import.meta.url), "utf8");
    for (const path of ["lobby/join.js", "lobby/invite.js", "room/match.js", "room/result.js", "routing.js"]) {
        assert.doesNotMatch(read(path), /from "\.\/setup\.js"/, path);
    }
    for (const path of ["routing.js", "entry-lobby.js", "lobby/scan.js", "lobby/join.js"]) {
        assert.doesNotMatch(read(path), /\/\^\[0-9\]\{6\}\$\//, path);
    }
});
