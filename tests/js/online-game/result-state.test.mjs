import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { initialState, outcomeFor, reduce } from "../../../resources/game-online/room/state.js";

const run = (state, ...events) => events.reduce(reduce, state);
const event = (type, payload, at = 5000) => ({ type, payload, at });
const player = (name, score) => ({ name, score, connected: true, ready: true });
const room = (status, over = {}) => ({
    code: "627248",
    status,
    matchId: "m1",
    winner: "",
    finishReason: "",
    players: { host: player("Anvar", 5), guest: player("Malika", 2) },
    ...over,
});
const ended = (winner, reason, matchId = "m1") =>
    event("game:ended", { winner, reason, matchId, scores: { host: 5, guest: 2 } });
const at = (side) => run(initialState({ mySide: side }), event("connection", { status: "online" }));

test("a player who returns to an unfinished match learns that nobody won", () => {
    const state = run(at("host"), event("room:state", room("finished", { finishReason: "unfinished" })));
    assert.deepEqual([state.screen, state.ending.winner, state.ending.reason], ["result", "", "unfinished"]);
    assert.equal(outcomeFor(state, "host"), "");
});

test("a page that is open when the match ends unfinished learns that nobody won", () => {
    const state = run(at("host"), event("room:state", room("paused")), ended("", "unfinished"));
    assert.deepEqual([state.screen, state.ending.winner, outcomeFor(state, "host")], ["result", "", ""]);
});

test("a decided match names its winner, the loser and the watcher each get their own outcome", () => {
    const decided = room("finished", { winner: "guest", finishReason: "disconnect" });
    const state = run(at("host"), event("room:state", decided));
    assert.deepEqual([state.players.guest.name, state.players.guest.score, state.players.host.score], ["Malika", 2, 5]);
    assert.equal(outcomeFor(state, "host"), "lost");
    assert.equal(outcomeFor(state, "guest"), "won");
    assert.equal(outcomeFor(run(at(""), event("room:state", decided)), ""), "guest");
});

test("a draw stays a draw", () => {
    const state = run(at("host"), event("room:state", room("active")), ended("draw", "time"));
    assert.equal(outcomeFor(state, "host"), "draw");
});

test("the state and the end message of one match are one ending", () => {
    const state = run(at("host"), event("room:state", room("finished", { winner: "host", finishReason: "rope" })));
    const again = run(state, ended("host", "rope"));
    assert.equal(again.resultAt, state.resultAt);
    assert.equal(again.ending.winner, "host");
});

test("an end message of the match before changes nothing in the next one", () => {
    const next = run(
        at("host"),
        event("room:state", room("active")),
        event("room:state", room("active", { matchId: "m2" })),
    );
    assert.equal(run(next, ended("host", "rope", "m1")), next);
    assert.equal(next.ending, null);
});

test("a question whose picture cannot be served says so, another one does not", () => {
    const active = run(at("host"), event("room:state", room("active")));
    const asked = (seq, imageUnavailable) =>
        event("game:question", { side: "host", seq, question: "?", options: ["1", "2"], matchId: "m1", imageUnavailable });
    assert.equal(run(active, asked(1, true)).question.imageUnavailable, true);
    assert.equal(run(active, asked(1, false)).question.imageUnavailable, false);
});

test("the reason of an unfinished match is written in all five locales", () => {
    for (const locale of ["en", "uz", "ru", "de", "es"]) {
        const lang = readFileSync(new URL(`../../../lang/${locale}/online-game.php`, import.meta.url), "utf8");
        const reasons = lang.slice(lang.indexOf("\n    'reasons' => ["));
        assert.match(reasons.slice(0, reasons.indexOf("\n    ],")), /'unfinished' => '.+',/, locale);
    }
});
