import { test } from "node:test";
import assert from "node:assert/strict";
import { createSpeaker, noticeOf } from "../../../resources/game-online/room/messages.js";
import { initialState, reduce } from "../../../resources/game-online/room/state.js";
import { missedNow, watchedView } from "../../../resources/game-online/room/watch.js";

const t = (key, params = {}) => [key.split(".").at(-1), ...Object.values(params)].join("|");
const player = (name, over = {}) => ({ name, score: 0, connected: true, ready: true, exhausted: false, ...over });
const entry = (side, over = {}) => ({
    side,
    seq: 1,
    question: `${side}?`,
    options: ["1", "2"],
    playerName: "",
    answered: false,
    selectedIndex: -1,
    correctIndex: -1,
    isCorrect: false,
    ...over,
});
const room = (status, phase = null, over = {}) => ({
    code: "627248",
    status,
    phase,
    matchId: "m1",
    players: { host: player("Aziza"), guest: status === "waiting" ? null : player("Bekzod") },
    spectatorQuestions: { host: null, guest: null, activeSide: "" },
    ...over,
});
const events = (state, ...list) => list.reduce((now, [type, payload, at = 1000]) => reduce(now, { type, payload, at }), state);
const join = (state) => events(initialState(), ["connection", { status: "online" }], ["room:watch:join", { ok: true, youSide: "spectator", code: "627248", state }]);
const playing = () => events(
    join(room("active", "play")),
    ["game:question:spectator", entry("host", { seq: 4 })],
    ["game:question:spectator", entry("guest", { seq: 7 })],
);
const wrong = entry("guest", { seq: 7, answered: true });

test("U-50: the followed side is the last active one, or the chosen one", () => {
    const state = playing();

    assert.equal(state.mySide, "");
    assert.equal(watchedView(state, "auto").question.text, "guest?");
    assert.equal(watchedView(state, "host").question.text, "host?");
    assert.deepEqual(watchedView(state, "host").turn, { side: "host", seq: "host:4", name: "Aziza", outcome: "thinking" });
    assert.deepEqual(watchedView(join(room("active", "play")), "guest"), { question: null, chosenIndex: null, answer: null, turn: null });
});

test("U-50: right or wrong is told during the match, the option only after it", () => {
    const answered = events(playing(), ["game:answer:spectator", wrong]);
    const live = watchedView(answered, "auto");

    assert.deepEqual([live.turn.outcome, live.answer, live.chosenIndex], ["wrong", null, null]);

    const over = events(answered, ["room:state", room("finished", null, {
        spectatorQuestions: { host: entry("host", { seq: 4 }), guest: { ...wrong, selectedIndex: 0, correctIndex: 1 }, activeSide: "guest" },
    })]);

    assert.deepEqual(watchedView(over, "auto").answer, { chosenIndex: 0, rightIndex: 1, isCorrect: false });
    assert.equal(watchedView(over, "host").answer, null);
});

test("U-50: a miss is shown once", () => {
    const before = playing();
    const after = events(before, ["game:answer:spectator", wrong]);

    assert.equal(missedNow(before.watched.guest, after.watched.guest), true);
    assert.equal(missedNow(after.watched.guest, after.watched.guest), false);
    assert.equal(missedNow(before.watched.guest, { ...after.watched.guest, isCorrect: true }), false);
    assert.equal(missedNow(null, null), false);
});

test("U-50: the uncovered question stands before the result, a page opened after the end shows the result at once", () => {
    const over = room("finished", null, { winner: "host", finishReason: "rope", spectatorQuestions: { host: entry("host", { answered: true, isCorrect: true, selectedIndex: 0, correctIndex: 0 }), guest: null, activeSide: "host" } });

    assert.equal(events(playing(), ["room:state", over, 5000]).resultAt, 5900);
    assert.equal(join(over).resultAt, 1000);
    assert.equal(events(join(room("paused")), ["room:state", over, 5000]).resultAt, 5000);
});

test("U-50: a viewer reads the state of the match in every state that has no question", () => {
    const seen = (state) => {
        const notice = noticeOf(state, { watched: watchedView(state, "auto").question, offersFullScreen: true });

        return notice && [notice.title, notice.name || ""];
    };
    const away = { host: player("Aziza"), guest: player("Bekzod", { away: true, connected: false }) };

    assert.equal(seen(playing()), null);
    assert.deepEqual(seen(join(room("waiting"))), ["waiting_opponent", ""]);
    assert.deepEqual(seen(join(room("ready"))), ["both_ready", ""]);
    assert.deepEqual(seen(join(room("active", "play"))), ["next", ""]);
    assert.deepEqual(seen(join(room("active", "tiebreak"))), ["tiebreak", ""]);
    assert.deepEqual(seen(join(room("paused", null, { players: away }))), ["paused", "Bekzod"]);
    assert.equal(seen(events(join(room("active", "countdown")), ["match:countdown", { why: "start", startsAt: 9000, matchId: "m1" }]))[1], "");
    assert.deepEqual(seen(events(playing(), ["connection", { status: "reconnecting" }])), ["reconnecting", ""]);
    assert.equal(noticeOf(join(room("active", "play"))), null);
});

test("X-03: the answer of the followed player is told once", () => {
    const lines = [];
    const made = createSpeaker({
        t,
        announce: { polite: (line) => lines.push(line) },
        clock: { remaining: () => 0 },
        schedule: () => 0,
        cancel: () => {},
    });
    const before = playing();
    const after = events(before, ["game:answer:spectator", wrong]);
    const draw = (state, previous) => made.render(state, previous, { question: null, notice: null, turn: watchedView(state, "auto").turn });

    draw(before, null);
    draw(after, before);
    draw({ ...after, lead: 1 }, after);
    assert.deepEqual(lines, ["wrong|Bekzod"]);
});
