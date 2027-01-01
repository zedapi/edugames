import { test } from "node:test";
import assert from "node:assert/strict";
import {
    initialState, reduce, myPlayer, otherPlayer, canAnswer, stepsAhead, outcomeFor, rightAnswers,
} from "../../../resources/game-online/room/state.js";

const player = (over = {}) => ({
    name: "Ali", score: 0, connected: true, ready: true, exhausted: false, voiceEnabled: false,
    isBot: false, nextAt: null, wrong: 0, answered: 0, total: 20, away: false, left: false, ...over,
});

const room = (status, phase = null, over = {}) => ({
    code: "627248", mode: "math", status, phase, matchId: "m2", winner: "", finishReason: "",
    timeLimitSec: 180, remainingSec: 180, serverNow: 1000, startsAt: null, endsAt: null, pausedUntil: null,
    lead: 0, stepsToWin: 6, rematch: null, subject: { name: "" }, math: { operations: ["+"], difficulty: "1" },
    players: { host: player(), guest: player({ name: "Vali" }) }, ...over,
});

const event = (type, payload = {}, at = 5000) => ({ type, payload, at });
const run = (state, ...events) => events.reduce(reduce, state);
const question = (seq = 1, over = {}) =>
    event("game:question", { side: "host", seq, question: "2 + 2", options: ["3", "4"], matchId: "m2", total: 20, ...over });
const selfAnswer = (seq = 1, over = {}, at = 6000) =>
    event("game:answer:self", { seq, selectedIndex: 0, correctIndex: 1, isCorrect: false, nextAt: 7000, waitMs: 1000, ...over }, at);
const ended = (over = {}, at = 9000) =>
    event("game:ended", { winner: "host", reason: "rope", matchId: "m2", forfeitSide: "", scores: { host: 6, guest: 0 }, mistakes: [], ...over }, at);

const online = run(initialState({ mySide: "host" }), event("connection", { status: "online" }));
const inRoom = (status, phase, over) => run(online, event("room:state", room(status, phase, over)));
const asked = run(inRoom("active", "play"), question());

const screens = {
    checking: online,
    join: run(online, event("entry", { screen: "join" })),
    refused: run(online, event("room:resolve", { ok: false, error_code: "room_full" })),
    lobby: inRoom("ready"),
    countdown: inRoom("active", "countdown", { startsAt: 8000 }),
    question: asked,
    hold: run(asked, selfAnswer()),
    paused: inRoom("paused", null, { pausedUntil: 50000 }),
    finished_waiting: run(asked, event("game:question", { side: "host", exhausted: true })),
    tiebreak: run(inRoom("active", "tiebreak", { startsAt: 4000, endsAt: 24000 }), question(9)),
    result: run(asked, ended()),
    replaced: run(asked, event("seat:replaced")),
    closed: run(asked, event("room:closed", { code: "server_restart" })),
    updating: run(initialState(), event("connection", { status: "updating" })),
    session_ended: run(asked, event("connection", { status: "session_ended" })),
};

const incoming = {
    "room:state": event("room:state", room("ready")),
    "room:you": event("room:you", { side: "guest", code: "627248" }),
    "room:sync": event("room:sync", { ok: true, side: "host", code: "627248", state: room("paused") }),
    "room:create": event("room:create", { ok: true, youSide: "host", code: "627248", state: room("waiting") }),
    "room:join": event("room:join", { ok: true, youSide: "guest", code: "627248", state: room("ready") }),
    "room:joinByInvite": event("room:joinByInvite", { ok: true, youSide: "guest", code: "627248", state: room("ready") }),
    "room:return": event("room:return", { ok: true, youSide: "host", code: "627248", state: room("paused") }),
    "room:resolve": event("room:resolve", { ok: true, code: "627248", ownSeat: "" }),
    "invite:resolve": event("invite:resolve", { ok: false, error_code: "invite_closed" }),
    "match:countdown": event("match:countdown", { startsAt: 12000, why: "resume" }),
    "game:question": question(3),
    "game:answer:self": selfAnswer(),
    "game:answer:opponent": event("game:answer:opponent", { side: "guest", isCorrect: true }),
    "game:question:spectator": event("game:question:spectator", { side: "host", seq: 4, question: "1+1", options: [] }),
    "game:answer:spectator": event("game:answer:spectator", { side: "host", seq: 4, question: "1+1", options: [] }),
    "game:tick": event("game:tick", { remainingSec: 42 }),
    "game:ended": ended(),
    "room:rematch:closed": event("room:rematch:closed", { why: "declined", by: "guest" }),
    "room:closed": event("room:closed", { code: "kicked" }),
    "seat:replaced": event("seat:replaced"),
    "room:guest:joined": event("room:guest:joined", { code: "627248" }),
    "game:ropeUpdate": event("game:ropeUpdate", { ropePosition: 50 }),
    "session:ready": event("session:ready", { proto: 2 }),
    "answer:chosen": event("answer:chosen", { optionIndex: 1 }),
    "answer:failed": event("answer:failed", { seq: 1 }),
    "connection": event("connection", { status: "reconnecting" }),
    "entry": event("entry", { screen: "checking" }),
    "nonsense": event("nonsense", { anything: true }),
};

const table = {
    checking: "lobby checking paused lobby lobby lobby paused join refused countdown checking checking checking checking checking checking result checking closed replaced",
    join: "lobby join paused lobby lobby lobby paused join refused countdown join join join join join join result join closed replaced",
    refused: "lobby refused paused lobby lobby lobby paused join refused countdown refused refused refused refused refused refused result refused closed replaced",
    lobby: "lobby lobby paused lobby lobby lobby paused lobby lobby countdown lobby lobby lobby lobby lobby lobby result lobby closed replaced",
    countdown: "lobby countdown paused lobby lobby lobby paused countdown countdown countdown question countdown countdown countdown countdown countdown result countdown closed replaced",
    question: "lobby question paused lobby lobby lobby paused question question countdown question hold question question question question result question closed replaced",
    hold: "lobby hold paused lobby lobby lobby paused hold hold countdown question hold hold hold hold hold result hold closed replaced",
    paused: "lobby paused paused lobby lobby lobby paused paused paused countdown paused paused paused paused paused paused result paused closed replaced",
    finished_waiting: "lobby question paused lobby lobby lobby paused finished_waiting finished_waiting countdown finished_waiting finished_waiting finished_waiting finished_waiting finished_waiting finished_waiting result finished_waiting closed replaced",
    tiebreak: "lobby tiebreak paused lobby lobby lobby paused tiebreak tiebreak countdown tiebreak tiebreak tiebreak tiebreak tiebreak tiebreak result tiebreak closed replaced",
    result: "lobby result paused lobby lobby lobby paused result result countdown result result result result result result result result result replaced",
    replaced: "replaced replaced paused lobby lobby lobby paused replaced replaced replaced replaced replaced replaced replaced replaced replaced replaced replaced closed replaced",
    closed: "closed closed closed closed closed closed paused closed closed closed closed closed closed closed closed closed closed closed closed closed",
    updating: "updating updating updating updating updating updating updating updating updating updating updating updating updating updating updating updating updating updating closed replaced",
    session_ended: "session_ended session_ended session_ended session_ended session_ended session_ended session_ended session_ended session_ended session_ended session_ended session_ended session_ended session_ended session_ended session_ended result session_ended closed replaced",
};

const columns = [
    "room:state", "room:you", "room:sync", "room:create", "room:join", "room:joinByInvite", "room:return",
    "room:resolve", "invite:resolve", "match:countdown", "game:question", "game:answer:self", "game:answer:opponent",
    "game:question:spectator", "game:answer:spectator", "game:tick", "game:ended", "room:rematch:closed",
    "room:closed", "seat:replaced",
];
const inert = ["game:answer:opponent", "room:guest:joined", "game:ropeUpdate", "session:ready", "nonsense"];

test("30: every screen of the fixture is the screen it names", () => {
    for (const [name, state] of Object.entries(screens)) {
        assert.equal(state.screen, name);
    }
});

test("30: every event in every screen", () => {
    for (const [name, state] of Object.entries(screens)) {
        const expected = table[name].split(" ");
        assert.equal(expected.length, columns.length, name);
        columns.forEach((type, index) => {
            const before = JSON.stringify(state);
            const next = reduce(state, incoming[type]);
            assert.equal(next.screen, expected[index], `${type} in ${name}`);
            assert.equal(JSON.stringify(state), before, `${type} mutated ${name}`);
        });
    }
});

test("30: unknown and view-irrelevant events return the same object in every screen", () => {
    for (const [name, state] of Object.entries(screens)) {
        for (const type of inert) {
            assert.equal(reduce(state, incoming[type]), state, `${type} in ${name}`);
        }
    }
});

test("30: a repeated event returns the same object", () => {
    for (const [name, state] of Object.entries(screens)) {
        for (const [type, one] of Object.entries(incoming)) {
            const once = reduce(state, one);
            assert.equal(reduce(once, one), once, `${type} twice in ${name}`);
        }
    }
});

test("30: events of an old matchId change nothing", () => {
    const fresh = run(asked, event("match:countdown", { startsAt: 9000, why: "rematch" }),
        event("room:state", room("active", "play", { matchId: "m3" })), question(2, { matchId: "m3" }));
    for (const old of [question(8), ended(), event("room:state", room("finished"))]) {
        assert.equal(reduce(fresh, old), fresh, old.type);
    }
    assert.equal(fresh.matchId, "m3");
});

test("30: the server order of a rope ending keeps the last answer and waits 900 ms", () => {
    const state = run(asked,
        selfAnswer(1, { isCorrect: true, selectedIndex: 1 }, 6000),
        event("room:state", room("finished", null, { winner: "host", finishReason: "rope" }), 6001),
        ended({}, 6002));
    assert.equal(state.screen, "result");
    assert.equal(state.resultAt, 6900);
    assert.equal(state.answer.rightIndex, 1);
    assert.equal(state.question.seq, 1);
    assert.deepEqual([state.ending.reason, state.ending.winner, state.players.host.score, state.lead], ["rope", "host", 6, 6]);
});

test("30: an answer long ago does not delay the result, a replay carries the own mistakes", () => {
    assert.equal(run(asked, selfAnswer(), ended({}, 60000)).resultAt, 60000);
    const mistakes = [{ question: "2 + 2", chosen: "3", right: "4" }];
    const state = run(online, event("room:state", room("finished"), 100), ended({ replay: true, mistakes, forfeitSide: "guest" }, 100));
    assert.deepEqual([state.ending.replay, state.ending.forfeitSide, state.ending.mistakes], [true, "guest", mistakes]);
});

test("30: an answer for another question and a second one are ignored", () => {
    assert.equal(reduce(asked, selfAnswer(7)), asked);
    const held = reduce(asked, selfAnswer());
    assert.equal(reduce(held, selfAnswer(1, { selectedIndex: 1 }, 6500)), held);
    assert.equal(reduce(held, question(1)), held);
    assert.equal(reduce(held, question(2)).chosenIndex, null);
});

test("30: no question survives a pause, a reload in a wait is a hold", () => {
    const paused = run(asked, event("room:state", room("paused")));
    assert.deepEqual([paused.question, paused.answer, paused.chosenIndex], [null, null, null]);
    const reloaded = inRoom("active", "play", { players: { host: player({ nextAt: 9000 }), guest: player() } });
    assert.deepEqual([reloaded.screen, reloaded.nextAt], ["hold", 9000]);
    assert.equal(reduce(reloaded, question(4)).screen, "question");
});

test("30: who is away, the rematch offer and its end", () => {
    const state = inRoom("paused", null, { players: { host: player(), guest: player({ away: true }) } });
    assert.equal(state.away, "guest");
    const offered = inRoom("finished", null, { rematch: { offeredBy: "guest", expiresAt: 30000 } });
    assert.deepEqual(offered.rematch, { offeredBy: "guest", expiresAt: 30000 });
    const closed = reduce(offered, event("room:rematch:closed", { why: "expired", by: "guest" }));
    assert.deepEqual([closed.rematch, closed.rematchClosed], [null, { why: "expired", by: "guest" }]);
});

test("30: a viewer follows both sides and never gets a player question", () => {
    const viewer = run(initialState(), event("room:you", { side: "spectator", code: "627248" }),
        event("room:state", room("active", "play")));
    assert.equal(reduce(viewer, question()), viewer);
    const state = run(viewer,
        event("game:question:spectator", { side: "guest", seq: 2, question: "3+3", options: ["6"], selectedIndex: -1, correctIndex: -1 }),
        event("game:answer:spectator", { side: "host", seq: 1, question: "1+1", options: ["2"], answered: true, isCorrect: true, correctIndex: -1, selectedIndex: -1 }));
    assert.equal(state.watched.guest.text, "3+3");
    assert.equal(state.watched.host.isCorrect, true);
    assert.equal(state.watched.activeSide, "host");
});

test("U-50: a viewer gets the first question of a second match after one that nobody answered", () => {
    const first = (text, matchId) => event("game:question:spectator", { side: "host", seq: 1, question: text, options: ["6"], selectedIndex: -1, correctIndex: -1, matchId });
    const over = run(initialState(), event("room:you", { side: "spectator", code: "627248" }), event("room:state", room("active", "play")),
        first("3+3", "m2"), ended({ winner: "", reason: "unfinished" }), event("room:state", room("finished", null, { winner: "", finishReason: "unfinished" })));
    assert.equal(over.screen, "result");
    const counted = run(over, event("match:countdown", { startsAt: 12000, why: "rematch", matchId: "m3" }), event("room:state", room("active", "countdown", { matchId: "m3", startsAt: 12000 })));
    assert.deepEqual([counted.screen, counted.watched.host], ["countdown", null]);
    const next = run(counted, event("room:state", room("active", "play", { matchId: "m3" })), first("4+2", "m3"));
    assert.deepEqual([next.screen, next.watched.host.text, next.watched.activeSide], ["question", "4+2", "host"]);
});

test("30: the answer of a resolve and of a join", () => {
    const resolved = run(online, event("room:resolve", { ok: true, code: "627248", status: "waiting", subjectName: "Ranglar", hostName: "Ali", ownSeat: "" }));
    assert.deepEqual([resolved.screen, resolved.offer.hostName, resolved.status], ["join", "Ali", ""]);
    const own = run(online, event("room:resolve", { ok: true, ownSeat: "host" }));
    assert.deepEqual([own.screen, own.refusal.error_code], ["refused", "same_account"]);
    const named = reduce(resolved, event("room:join", { ok: false, error_code: "name_not_allowed" }));
    assert.deepEqual([named.screen, named.refusal.error_code], ["join", "name_not_allowed"]);
    const other = reduce(resolved, event("room:join", { ok: false, error_code: "already_in_room", params: { code: "111111", status: "open" } }));
    assert.deepEqual([other.screen, other.refusal.params.code], ["refused", "111111"]);
});

test("30: a room that is gone after a reconnect is asked about again", () => {
    const gone = event("room:sync", { ok: false, error_code: "not_in_room" });
    const state = reduce(asked, gone);
    assert.deepEqual([state.screen, state.status, state.question, state.mySide], ["checking", "", null, ""]);
    const over = reduce(screens.result, gone);
    assert.deepEqual([over.screen, over.mySide, over.ending, over.rematchUntil], ["result", "host", screens.result.ending, 5000]);
    assert.equal(reduce(screens.result, event("room:sync", { ok: false, error_code: "rate_limited" })), screens.result);
});

test("30: the last answer stays until the server says the questions are over", () => {
    const over = { players: { host: player({ exhausted: true, nextAt: 7000 }), guest: player() } };
    const held = run(asked, selfAnswer(), event("room:state", room("active", "play", over)));
    assert.equal(held.screen, "hold");
    const done = reduce(held, event("game:question", { side: "host", exhausted: true }));
    assert.deepEqual([done.screen, done.answer.rightIndex], ["finished_waiting", 1]);
    assert.equal(reduce(done, event("room:state", room("active", "play", over))).screen, "finished_waiting");
    const reloaded = inRoom("active", "play", over);
    assert.equal(reloaded.screen, "hold");
    assert.equal(reduce(reloaded, event("game:question", { side: "host", exhausted: true })).screen, "finished_waiting");
    const late = inRoom("active", "play", { players: { host: player({ exhausted: true }), guest: player() } });
    assert.equal(late.screen, "finished_waiting");
});

test("30: a wrong answer to the deciding question shows no right one", () => {
    const state = reduce(screens.tiebreak, selfAnswer(9, { correctIndex: -1, nextAt: null, waitMs: 0 }));
    assert.deepEqual([state.screen, state.answer.rightIndex, canAnswer(state, 5000)], ["tiebreak", -1, false]);
});

test("E-07: a maths match has no subject name, only the parameters", () => {
    const state = inRoom("ready", null, { math: { operations: ["*", "/"], difficulty: "2" } });
    assert.deepEqual([state.mode, state.subjectName, state.math], ["math", "", { operations: ["*", "/"], difficulty: "2" }]);
});

test("30: a foreign matchId the state has never seen changes nothing", () => {
    const held = run(asked, selfAnswer());
    const foreign = [
        [asked, selfAnswer(1, { matchId: "m9" })],
        [asked, event("game:answer:opponent", { side: "guest", isCorrect: true, matchId: "m9" })],
        [asked, event("game:tick", { remainingSec: 3, matchId: "m9" })],
        [asked, ended({ matchId: "m9" })],
        [held, ended({ matchId: "m9" })],
        [asked, event("game:question", { side: "host", exhausted: true, matchId: "m9" })],
    ];
    for (const [state, one] of foreign) {
        assert.equal(reduce(state, one), state, one.type);
    }
    assert.equal(reduce(asked, event("game:tick", { remainingSec: 3, matchId: "m2" })).remainingSec, 3);
});

test("30: a countdown or a question with a new matchId opens a new match", () => {
    const over = run(asked, selfAnswer(), ended());
    const counted = reduce(over, event("match:countdown", { startsAt: 12000, why: "rematch", matchId: "m3" }));
    assert.deepEqual([counted.screen, counted.matchId, counted.pastMatches, counted.ending], ["countdown", "m3", ["m2"], null]);
    assert.equal(reduce(counted, ended()), counted);
    const finished = run(inRoom("finished", null, { players: { host: player({ exhausted: true }), guest: player() } }));
    const opened = reduce(finished, question(1, { matchId: "m3" }));
    assert.deepEqual([opened.screen, opened.matchId, opened.ending, opened.resultAt], ["question", "m3", null, null]);
});

test("W-04: the language of the set comes from the subject", () => {
    assert.equal(inRoom("ready", null, { subject: { name: "Ranglar", language: "ru" } }).language, "ru");
    assert.equal(inRoom("ready").language, "");
});

test("right answers are the answered ones without the wrong ones, never the score", () => {
    assert.equal(rightAnswers(player({ answered: 7, wrong: 2, score: 6 })), 5);
    assert.equal(rightAnswers(null), 0);
});

test("own choice is kept until the answer and freed when the request fails", () => {
    const chosen = reduce(asked, incoming["answer:chosen"]);
    assert.equal(chosen.chosenIndex, 1);
    assert.equal(reduce(chosen, event("answer:chosen", { optionIndex: 0 })), chosen);
    assert.equal(reduce(chosen, incoming["answer:failed"]).chosenIndex, null);
});

test("selectors", () => {
    assert.equal(myPlayer(asked).name, "Ali");
    assert.equal(otherPlayer(asked).name, "Vali");
    assert.equal(otherPlayer(initialState()), null);
    assert.equal(canAnswer(asked, 5000), true);
    assert.equal(canAnswer(reduce(asked, incoming["answer:chosen"]), 5000), false);
    assert.equal(canAnswer(reduce(asked, incoming.connection), 5000), false);
    assert.equal(canAnswer({ ...asked, endsAt: 5000 }, 5000), false);
    assert.equal(canAnswer(screens.tiebreak, 3999), false);
    assert.equal(canAnswer(screens.tiebreak, 4000), true);
    const led = inRoom("active", "play", { lead: -2 });
    assert.deepEqual([stepsAhead(led, "host"), stepsAhead(led, "guest")], [0, 2]);
    const won = screens.result;
    assert.deepEqual([outcomeFor(won, "host"), outcomeFor(won, "guest"), outcomeFor(won, "")], ["won", "lost", "host"]);
    assert.equal(outcomeFor(run(asked, ended({ winner: "draw" })), "guest"), "draw");
    assert.equal(outcomeFor(run(asked, ended({ winner: "" })), "guest"), "");
});

test("CR-06: a return that is refused keeps the card while the seat may still be there, and leaves it when the room is gone", () => {
    const halted = run(asked, event("seat:replaced"), event("connection", { status: "replaced" }));
    const answered = (error_code) => reduce(halted, event("room:return", { ok: false, error_code }));

    for (const code of ["offline", "timeout", "rate_limited", "server_error", "already_in_room", "replaced"]) {
        const next = answered(code);
        assert.deepEqual([next.screen, next.status, next.mySide, next.refusal.error_code], ["replaced", "active", "host", code]);
        assert.equal(reduce(next, incoming["room:return"]).screen, "paused");
    }
    for (const code of ["room_not_found", "not_in_room", "kicked", "room_finished", "room_full", "match_in_progress"]) {
        const next = answered(code);
        assert.deepEqual([next.screen, next.status, next.code, next.mySide, next.refusal.error_code], ["refused", "", "", "", code]);
    }
});
