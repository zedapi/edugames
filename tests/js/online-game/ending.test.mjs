import { test } from "node:test";
import assert from "node:assert/strict";
import { endingOf, playedSeconds, rematchIsOver, rematchOf } from "../../../resources/game-online/room/ending.js";
import { initialState, reduce } from "../../../resources/game-online/room/state.js";

const t = (key, params = {}) => [key, ...Object.values(params).filter(Boolean)].join("~");
const player = (name, score, over = {}) => ({ name, score, connected: true, answered: score, wrong: 0, ...over });

function ended({ side = "host", winner = "host", reason = "rope", forfeitSide = "", host = 7, guest = 1, over = {}, ...rest } = {}) {
    const events = [
        ["connection", { status: "online" }],
        [
            "room:state",
            {
                code: "627248",
                status: "finished",
                matchId: "m1",
                winner,
                finishReason: reason,
                timeLimitSec: 180,
                remainingSec: 95,
                players: { host: player("Aziza", host), guest: player("Bekzod", guest) },
                ...over,
            },
        ],
        ["game:ended", { matchId: "m1", winner, reason, forfeitSide, scores: { host, guest }, ...rest }],
    ];
    return events.reduce((state, [type, payload]) => reduce(state, { type, payload, at: 1000 }), initialState({ mySide: side }));
}

const seen = (given) => {
    const { title, message, tone, moment, celebrate } = endingOf(ended(given), t, "uz");
    return [title, message, tone, moment, celebrate].map((value) => String(value).replace(/screens\.result\./g, "").replace(/reasons\./, "r:")).join(" / ");
};

test("U-40: every reason is told from the view of its reader", () => {
    const table = [
        [{}, "won~Aziza / rope_won~6 / won / blue-win / true"],
        [{ side: "guest" }, "lost~Aziza / rope_host~6 / lost / blue-win / false"],
        [{ side: "" }, "winner~Aziza / rope_host~6 / won / blue-win / false"],
        [{ winner: "guest", host: 1, guest: 7 }, "lost~Bekzod / rope_guest~6 / lost / red-win / false"],
        [{ reason: "time", host: 4, guest: 2 }, "won~Aziza / r:time / won / blue-win / true"],
        [{ reason: "time", winner: "draw", host: 2, guest: 2 }, "draw / r:time / finished / scene / false"],
        [{ reason: "questions" }, "won~Aziza / r:questions / won / blue-win / true"],
        [{ reason: "decided" }, "won~Aziza / r:decided / won / blue-win / true"],
        [{ reason: "tiebreak", side: "guest" }, "lost~Aziza / r:tiebreak / lost / blue-win / false"],
        [{ reason: "tiebreak", winner: "draw", host: 2, guest: 2 }, "draw / r:tiebreak_draw / finished / scene / false"],
        [{ reason: "idle", winner: "draw", host: 0, guest: 0 }, "draw / r:idle / finished / scene / false"],
        [{ reason: "forfeit", forfeitSide: "guest", host: 1, guest: 4 }, "won~Aziza / r:forfeit~Bekzod / won / blue-win / false"],
        [{ reason: "disconnect", forfeitSide: "guest" }, "won~Aziza / r:disconnect~Bekzod / won / blue-win / false"],
        [{ reason: "disconnect", forfeitSide: "guest", side: "guest" }, "lost~Aziza / self_disconnect / lost / blue-win / false"],
        [{ reason: "disconnect", forfeitSide: "guest", side: "" }, "winner~Aziza / r:disconnect~Bekzod / won / blue-win / false"],
        [{ reason: "unfinished", winner: "" }, "unfinished / unfinished_text / finished / scene / false"],
        [{ reason: "unfinished", winner: "", side: "" }, "unfinished / unfinished_text / finished / scene / false"],
    ];
    table.forEach(([given, expected]) => assert.equal(seen(given), expected, JSON.stringify(given)));
});

test("on air a win by answers is celebrated, a match that was left, drawn or broken off is not", () => {
    const celebrated = (given) => endingOf(ended({ side: "", ...given }), t, "uz", true).celebrate;
    ["rope", "time", "questions", "decided", "tiebreak"].forEach((reason) => assert.equal(celebrated({ reason }), true, reason));
    ["forfeit", "disconnect"].forEach((reason) => assert.equal(celebrated({ reason, forfeitSide: "guest" }), false, reason));
    ["time", "tiebreak", "idle"].forEach((reason) => assert.equal(celebrated({ reason, winner: "draw", host: 2, guest: 2 }), false, `draw, ${reason}`));
    assert.equal(celebrated({ reason: "unfinished", winner: "" }), false);
});

test("a page that only knows the room, without the end message, names the side that left", () => {
    const state = reduce(initialState({ mySide: "host" }), {
        type: "room:state",
        payload: { code: "1", status: "finished", matchId: "m1", winner: "host", finishReason: "forfeit", players: { host: player("Aziza", 1), guest: player("Bekzod", 4) } },
        at: 5,
    });
    assert.equal(endingOf(state, t).message, "reasons.forfeit~Bekzod");
});

test("the time of the match is what the clock has spent, and unknown without a limit", () => {
    assert.equal(playedSeconds(ended()), 85);
    assert.equal(playedSeconds(ended({ over: { timeLimitSec: 0, remainingSec: 0 } })), 0);
});

test("S-10: the buttons follow the offer from both sides", () => {
    const offer = { offeredBy: "host", expiresAt: 21000 };
    const away = { players: { host: player("Aziza", 7), guest: player("Bekzod", 1, { connected: false, away: true }) } };
    const gone = { players: { ...away.players, guest: { ...away.players.guest, left: true } } };
    const back = { type: "room:state", payload: { code: "1", status: "finished", matchId: "m1", players: { host: player("Aziza", 7), guest: player("Bekzod", 1) } }, at: 2 };
    const closed = (state, why, by) => reduce(state, { type: "room:rematch:closed", payload: { why, by }, at: 2 });

    assert.deepEqual(rematchOf(ended()), { main: "again" });
    assert.deepEqual(rematchOf(ended({ over: { rematch: offer } })), { main: "waiting", name: "Bekzod", until: 21000 });
    assert.deepEqual(rematchOf(ended({ side: "guest", over: { rematch: offer } })), { main: "accept", line: "offered", name: "Aziza", until: 21000 });
    assert.deepEqual(rematchOf(closed(ended(), "declined", "guest")), { main: "again", line: "declined", name: "Bekzod" });
    assert.deepEqual(rematchOf(closed(ended({ side: "guest" }), "declined", "guest")), { main: "again" });
    assert.deepEqual(rematchOf(closed(ended(), "expired", "host")), { main: "again", line: "expired", name: "Bekzod" });
    assert.deepEqual(rematchOf(closed(ended({ side: "guest" }), "expired", "host")), { main: "again", line: "missed", name: "Aziza" });
    assert.deepEqual(rematchOf(ended({ over: away })), { main: "new", line: "lost", name: "Bekzod" });
    assert.deepEqual(rematchOf(ended({ over: gone })), { main: "new", line: "left", name: "Bekzod" });
    assert.deepEqual(rematchOf(reduce(ended({ over: away }), back)), { main: "again" });
    assert.deepEqual(rematchOf(ended({ reason: "forfeit", forfeitSide: "guest", over: away })), { main: "new", line: "", name: "Bekzod" });
    assert.deepEqual(rematchOf(ended(), true), { main: "new", line: "over" });
    assert.deepEqual(rematchOf(ended({ side: "" })), { main: "new" });
    const signedOut = (given) => reduce(ended(given), { type: "connection", payload: { status: "session_ended" }, at: 3 });
    assert.deepEqual(rematchOf(signedOut()), { main: "new", line: "over" });
    assert.deepEqual(rematchOf(signedOut({ side: "guest", over: { rematch: offer } })), { main: "new", line: "over" });
    assert.equal(signedOut().screen, "result");
});

test("S-10: a rematch is over at the time the server named, on the clock of the server", () => {
    const at = (now) => ({ remaining: (until) => Math.max(0, until - now) });
    const byState = ended({ over: { rematchUntil: 40000 } });
    const byMessage = ended({ rematchUntil: 40000 });

    for (const state of [byState, byMessage]) {
        assert.equal(state.rematchUntil, 40000);
        assert.equal(rematchIsOver(state, at(39999)), false);
        assert.equal(rematchIsOver(state, at(40000)), true);
        assert.equal(rematchIsOver(state, at(0), "m1"), true);
        assert.equal(rematchIsOver(state, at(0), "m0"), false);
    }

    assert.equal(rematchIsOver(ended(), at(9e12)), false);
});

test("QA-20: a room that is gone after a reconnect takes the offer with it, a living one keeps it", () => {
    const at = (now) => ({ remaining: (until) => Math.max(0, until - now) });
    const offer = { offeredBy: "host", expiresAt: 21000 };
    const sync = (state, payload) => reduce(state, { type: "room:sync", payload, at: 9000 });
    const gone = (state) => sync(state, { ok: false, error_code: "not_in_room" });
    const buttons = (state) => rematchOf(state, rematchIsOver(state, at(9000)));
    const players = { host: player("Aziza", 7), guest: player("Bekzod", 1) };
    const living = { code: "627248", status: "finished", matchId: "m1", winner: "host", finishReason: "rope", rematchUntil: 40000, players };
    const left = { ...players, guest: { ...players.guest, connected: false, left: true } };
    const closed = (why) => reduce(ended({ over: { rematch: offer } }), { type: "room:rematch:closed", payload: { why, by: "guest" }, at: 2 });

    for (const side of ["host", "guest"]) {
        const open = ended({ side, over: { rematch: offer, rematchUntil: 40000 } });
        const over = gone(open);
        assert.deepEqual([over.screen, over.rematch, over.ending], ["result", null, open.ending], side);
        assert.deepEqual(buttons(over), { main: "new", line: "over" }, side);

        const back = sync(open, { ok: true, side, code: "627248", state: { ...living, rematch: offer } });
        assert.deepEqual(buttons(back), buttons(open), side);
        assert.notEqual(buttons(back).main, "new", side);
        assert.deepEqual(buttons(sync(over, { ok: true, side, code: "627248", state: living })), { main: "again" }, side);
    }

    assert.deepEqual([ended(), closed("declined"), closed("expired")].map((state) => buttons(gone(state))), Array(3).fill({ main: "new", line: "over" }));
    assert.deepEqual(buttons(gone(ended({ over: { players: left } }))), { main: "new", line: "left", name: "Bekzod" });
});
