import { test } from "node:test";
import assert from "node:assert/strict";

import { createAnnouncer, createRoomApp, NOTE_MS } from "../../resources/game-online/room/view.js";

const settle = () => new Promise((resolve) => setImmediate(resolve));

function node() {
    return { hidden: true, textContent: "", dataset: {} };
}

function room(status, extra = {}) {
    return {
        code: "627248",
        status,
        waitDeadlineAt: 5000,
        stepsToWin: 6,
        players: { host: { name: "Anvar" }, guest: status === "waiting" ? null : { name: "Malika" } },
        ...extra,
    };
}

function harness({ screen = "room", seat = null, replies = {}, agree = true, connected = { ok: true }, use = async () => true, hold = false } = {}) {
    const elements = { join: node(), lobby: node(), match: node(), result: node() };
    const sent = [];
    const seen = { urls: [], assigned: [], written: [], cleared: [], asked: [], notes: [], alarms: [], pushes: 0, reloads: 0, closes: 0, locales: [], replaced: [], questions: [] };
    const listeners = {};
    const renders = [];
    let status = "idle";
    const setStatus = (next) => {
        status = next;
        listeners.status?.(next);
    };
    const connection = {
        clock: { now: () => 1000, toDevice: (at) => at + 7 },
        status: () => status,
        onEvent: (listener) => {
            listeners.event = listener;
        },
        onStatus: (listener) => {
            listeners.status = listener;
        },
        async connect() {
            if (connected.ok) {
                listeners.event("room:sync", seat ? { ok: true, side: seat.side, state: seat.state } : { ok: false, error_code: "not_in_room" });
                setStatus("online");
            }
            return connected;
        },
        async request(event, payload) {
            sent.push([event, payload]);
            return (typeof replies[event] === "function" ? replies[event]() : replies[event]) ?? { ok: true };
        },
        disconnect() {},
    };
    let answerDialog = null;
    const root = {
        dataset: {},
        ownerDocument: { documentElement: {} },
        querySelector: (selector) => elements[/data-view="(\w+)"/.exec(selector)?.[1]] ?? null,
        querySelectorAll: () => [],
    };
    const screens = {
        join: ["checking", "join", "refused", "closed"],
        lobby: ["lobby"],
        match: ["countdown", "question", "hold"],
        result: ["result"],
    };
    const factories = Object.fromEntries(Object.entries(screens).map(([name, list]) => [
        name,
        () => ({ screens: list, render: (state, previous) => renders.push([name, state.screen, previous]), destroy() {} }),
    ]));
    const app = createRoomApp({
        root,
        connection,
        routing: {
            screen,
            code: "627248",
            inviteToken: "",
            watchToken: "watch-token",
            goToRoom: (code) => seen.urls.push(code),
            dropShareMark() {},
            entryUrl: () => "/uz/games/online",
            createUrl: () => "/ru/games/online/new",
            setLocale: (locale) => seen.locales.push(locale),
        },
        i18n: { t: (key) => key, refusalText: (answer) => `refused:${answer.error_code}`, use },
        config: { createUrl: "/uz/games/online/new" },
        factories,
        announce: { note: (text) => seen.notes.push(text), polite() {}, assertive: (text) => seen.alarms.push(text) },
        openDialog: () => ({
            ask: async (question) => {
                seen.asked.push(question.title);
                seen.questions.push(question.text);
                return hold
                    ? new Promise((resolve) => {
                          answerDialog = resolve;
                      })
                    : agree;
            },
            close: () => {
                seen.closes += 1;
                answerDialog?.(false);
                answerDialog = null;
            },
            isOpen: () => answerDialog !== null,
        }),
        openRoom: { write: (record) => seen.written.push(record), clear: (code) => seen.cleared.push(code) },
        history: { pushState: () => { seen.pushes += 1; }, back() {} },
        location: { assign: (url) => seen.assigned.push(url), replace: (url) => seen.replaced.push(url), reload: () => { seen.reloads += 1; } },
        createId: () => "id-1",
    });

    return { app, elements, sent, seen, renders, listeners, setStatus, root };
}

const shown = (elements) => Object.keys(elements).filter((name) => !elements[name].hidden);

test("only the view of the present screen is shown, and the first paint has no previous state", async () => {
    const h = harness({ seat: { side: "host", state: room("waiting") } });
    await h.app.start();
    await settle();

    assert.equal(h.renders[0][2], null);
    assert.deepEqual(shown(h.elements), ["lobby"]);
    assert.equal(h.root.dataset.state, "lobby");
});

test("a seat gives the room its address once and writes the open room in device time", async () => {
    const h = harness({ seat: { side: "host", state: room("waiting") } });
    await h.app.start();
    h.listeners.event("room:state", room("ready"));

    assert.deepEqual(h.seen.urls, ["627248"]);
    assert.equal(h.seen.pushes, 1);
    assert.deepEqual(h.seen.written.at(-1), { code: "627248", endsAt: 5007 });
    assert.equal(h.sent.some(([event]) => event === "room:resolve"), false);
});

test("without a seat the room is asked for once the connection stands", async () => {
    const h = harness({ replies: { "room:resolve": { ok: true, code: "627248", hostName: "Anvar" } } });
    await h.app.start();
    await settle();

    assert.deepEqual(h.sent, [["room:resolve", { code: "627248" }]]);
    assert.equal(h.app.state().screen, "join");
    assert.deepEqual(shown(h.elements), ["join"]);
});

test("a server that does not answer is a refusal of the card, asked again when it is back", async () => {
    const h = harness({
        connected: { ok: false, error_code: "offline", params: {} },
        replies: { "room:resolve": { ok: true, code: "627248" } },
    });
    await h.app.start();
    assert.equal(h.app.state().screen, "refused");
    assert.equal(h.app.state().refusal.error_code, "offline");

    h.setStatus("online");
    await settle();

    assert.equal(h.app.state().screen, "join");
});

test("leaving a lobby asks first and stays on a no", async () => {
    const h = harness({ seat: { side: "host", state: room("waiting") }, agree: false });
    await h.app.start();
    const answer = await h.app.actions.leave();

    assert.equal(answer.ok, false);
    assert.deepEqual(h.seen.asked, ["screens.dialogs.leave_host_title"]);
    assert.equal(h.sent.some(([event]) => event === "room:leave"), false);
    assert.deepEqual(h.seen.assigned, []);
});

test("the question about leaving goes when the thing it asks about is over", async () => {
    const h = harness({ seat: { side: "guest", state: room("waiting") } });
    await h.app.start();
    const closes = (status, extra) => {
        const before = h.seen.closes;
        h.listeners.event("room:state", room(status, extra));
        return h.seen.closes - before;
    };

    assert.deepEqual([closes("ready"), closes("active", { phase: "countdown" }), closes("active", { phase: "play" }), closes("paused"), closes("active", { phase: "countdown" }), closes("finished", { winner: "host" })], [0, 1, 0, 0, 0, 1]);
});

test("leaving a match after a yes gives up the seat and goes to the entry page", async () => {
    const h = harness({ seat: { side: "guest", state: room("active", { phase: "countdown" }) } });
    await h.app.start();
    await h.app.actions.leave();

    assert.deepEqual(h.seen.asked, ["screens.dialogs.leave_match_title"]);
    assert.deepEqual(h.sent.at(-1), ["room:leave", {}]);
    assert.deepEqual(h.seen.cleared, ["627248"]);
    assert.deepEqual(h.seen.assigned, ["/uz/games/online"]);
});

test("a yes gets the player out without a connection, and only a match forgets the open room", async () => {
    for (const code of ["offline", "timeout"]) {
        for (const [status, cleared] of [["active", ["627248"]], ["waiting", []]]) {
            const h = harness({
                seat: { side: "host", state: room(status, status === "active" ? { phase: "play" } : {}) },
                replies: { "room:leave": { ok: false, error_code: code, params: {} } },
            });
            await h.app.start();
            await h.app.actions.leave();

            assert.deepEqual(h.seen.assigned, ["/uz/games/online"]);
            assert.deepEqual(h.seen.cleared, cleared);
            assert.deepEqual(h.seen.notes, []);
        }
    }
});

test("any other refusal of leaving keeps the player where he is", async () => {
    const h = harness({
        seat: { side: "host", state: room("waiting") },
        replies: { "room:leave": { ok: false, error_code: "rate_limited", params: {} } },
    });
    await h.app.start();
    await h.app.actions.leave();

    assert.deepEqual(h.seen.assigned, []);
    assert.deepEqual(h.seen.notes, ["refused:rate_limited"]);
});

test("an answer is marked at once, sent once, and freed again when it is refused", async () => {
    const h = harness({
        seat: { side: "host", state: room("active", { phase: "play", matchId: "m1" }) },
        replies: { "game:answer": { ok: false, error_code: "answer_too_early", params: {} } },
    });
    await h.app.start();
    h.listeners.event("game:question", { matchId: "m1", side: "host", seq: 4, question: "2+2", options: ["3", "4"] });
    h.setStatus("online");
    h.app.dispatch("connection", { status: "online" });

    const first = h.app.actions.answer(1);
    assert.equal(h.app.state().chosenIndex, 1);
    const second = await h.app.actions.answer(0);
    await first;

    assert.equal(second.error_code, "not_now");
    assert.deepEqual(h.sent.filter(([event]) => event === "game:answer"), [
        ["game:answer", { matchId: "m1", seq: 4, optionIndex: 1, actionId: "id-1" }],
    ]);
    assert.equal(h.app.state().chosenIndex, null);
    assert.deepEqual(h.seen.notes, []);
});

test("a refused start is said in a note, a refused join is left to the card", async () => {
    const h = harness({
        replies: {
            "room:resolve": { ok: true, code: "627248" },
            "room:join": { ok: false, error_code: "room_full", params: {} },
            "room:start": { ok: false, error_code: "opponent_offline", params: {} },
        },
    });
    await h.app.start();
    await settle();
    await h.app.actions.join("Malika", { leaveOpenRoom: true });
    await h.app.actions.start();

    assert.deepEqual(h.sent.find(([event]) => event === "room:join")[1], { code: "627248", teamName: "Malika", ready: true, leaveOpenRoom: true });
    assert.equal(h.app.state().screen, "refused");
    assert.deepEqual(h.seen.notes, ["refused:opponent_offline"]);
});

test("a note goes away after its time", () => {
    const note = node();
    let run = null;
    let wait = 0;
    const announce = createAnnouncer({ querySelector: () => note }, {
        schedule: (callback, ms) => {
            run = callback;
            wait = ms;
        },
        cancel() {},
    });
    announce.note("Salom");

    assert.equal(note.hidden, false);
    assert.equal(wait, NOTE_MS);
    run();
    assert.equal(note.hidden, true);
});

test("a session that ended is told once, and its button asks for the page again", async () => {
    const h = harness({ seat: { side: "host", state: room("active") } });
    await h.app.start();
    await settle();
    h.setStatus("session_ended");

    assert.equal(h.root.dataset.state, "session_ended");
    assert.deepEqual(h.seen.alarms, ["screens.match.session_ended"]);
    h.app.actions.reload();
    assert.equal(h.seen.reloads, 1);
});

const seat = (status, extra = {}) => ({ ok: true, code: "627248", youSide: "spectator", state: room(status, extra) });
const asks = (h) => h.sent.filter(([event]) => event === "room:watch:join");

test("U-50: a viewer joins with the link of the address, and again after every lost connection", async () => {
    const h = harness({ screen: "watch", replies: { "room:watch:join": seat("active") } });
    await h.app.start();
    await settle();

    assert.deepEqual(h.sent, [["room:watch:join", { token: "watch-token" }]]);
    assert.deepEqual([h.app.state().mySide, h.app.state().status], ["", "active"]);
    assert.deepEqual(h.seen.urls, []);
    assert.deepEqual(h.seen.written, []);

    h.setStatus("reconnecting");
    h.listeners.event("room:sync", { ok: false, error_code: "not_in_room" });
    assert.equal(h.app.state().status, "active");
    h.setStatus("online");
    await settle();
    assert.equal(asks(h).length, 2);

    h.setStatus("online");
    await settle();
    assert.equal(asks(h).length, 2);
});

const won = () => seat("finished", { matchId: "m1", winner: "host", finishReason: "rope" });

test("CR-03: a viewer on the result asks again when the line comes back and follows the rematch", async () => {
    const answers = [won(), won(), seat("active", { matchId: "m2", phase: "countdown", startsAt: 4000 })];
    const h = harness({ screen: "watch", replies: { "room:watch:join": () => answers.shift() } });
    await h.app.start();
    await settle();
    assert.equal(h.app.state().screen, "result");

    h.setStatus("reconnecting");
    h.setStatus("online");
    await settle();
    assert.deepEqual([asks(h).length, h.app.state().screen], [2, "result"]);

    h.setStatus("reconnecting");
    h.setStatus("online");
    await settle();
    assert.deepEqual([asks(h).length, h.app.state().matchId, h.app.state().screen], [3, "m2", "countdown"]);
});

test("CR-03: a result stays when the question of the viewer gets no answer", async () => {
    for (const error_code of ["timeout", "offline"]) {
        const answers = [won(), { ok: false, error_code }];
        const h = harness({ screen: "watch", replies: { "room:watch:join": () => answers.shift() } });
        await h.app.start();
        await settle();
        h.setStatus("reconnecting");
        h.setStatus("online");
        await settle();
        assert.deepEqual([asks(h).length, h.app.state().screen], [2, "result"]);
    }
});

test("U-50: a viewer who has a refusal is not sent to the server again", async () => {
    for (const error_code of ["watch_invalid", "room_not_found", "kicked"]) {
        const h = harness({ screen: "watch", replies: { "room:watch:join": { ok: false, error_code } } });
        await h.app.start();
        await settle();
        assert.deepEqual([h.app.state().screen, h.app.state().refusal.error_code], ["refused", error_code]);
        h.setStatus("reconnecting");
        h.setStatus("online");
        await settle();
        assert.equal(asks(h).length, 1);
    }
});

test("U-50: the link that ran out while the connection was away ends the watching", async () => {
    const answers = [seat("active"), { ok: false, error_code: "watch_invalid" }];
    const h = harness({ screen: "watch", replies: { "room:watch:join": () => answers.shift() } });
    await h.app.start();
    await settle();
    h.setStatus("reconnecting");
    h.setStatus("online");
    await settle();

    assert.deepEqual([h.app.state().screen, h.app.state().refusal.error_code], ["refused", "watch_invalid"]);
    assert.deepEqual(shown(h.elements), ["join"]);
});

test("U-50: a request lost with the connection leaves the match on the screen and is asked again", async () => {
    const answers = [seat("active"), { ok: false, error_code: "offline" }, seat("active")];
    const h = harness({ screen: "watch", replies: { "room:watch:join": () => answers.shift() } });
    await h.app.start();
    await settle();

    for (const count of [2, 3]) {
        h.setStatus("reconnecting");
        h.setStatus("online");
        await settle();
        assert.equal(asks(h).length, count);
        assert.equal(h.app.state().status, "active");
    }
});

test("CR-02: a guest whose seat was cleared asks by the room code and sits down with room:join", async () => {
    const offer = { ok: true, code: "627248", hostName: "Anvar", status: "waiting" };
    const seated = { ok: true, code: "627248", youSide: "guest", state: room("waiting", { players: { host: { name: "Anvar" }, guest: { name: "Malika" } } }) };
    const h = harness({ screen: "invite", replies: { "invite:resolve": offer, "room:joinByInvite": seated, "room:resolve": offer, "room:join": seated } });
    await h.app.start();
    await settle();
    await h.app.actions.takeInvite("Malika");
    assert.equal(h.app.state().screen, "lobby");

    h.listeners.event("room:sync", { ok: false, error_code: "not_in_room" });
    await settle();
    assert.deepEqual(h.sent.at(-1), ["room:resolve", { code: "627248" }]);
    assert.equal(h.app.state().screen, "join");

    await h.app.actions.takeInvite("Malika");
    assert.deepEqual(h.sent.at(-1), ["room:join", { code: "627248", teamName: "Malika", ready: true }]);
    assert.equal(h.app.state().screen, "lobby");
    assert.equal(h.sent.filter(([event]) => event === "invite:resolve").length, 1);
});

test("CR-07: a room that closes takes the question away, and nothing is left to leave", async () => {
    const h = harness({ seat: { side: "host", state: room("active", { phase: "play", matchId: "m1" }) }, hold: true });
    await h.app.start();
    await settle();

    const leaving = h.app.actions.leave();
    assert.equal(h.seen.asked.length, 1);
    h.listeners.event("room:closed", { code: "expired" });
    const answered = await Promise.race([leaving, settle().then(() => ({ error_code: "still_asking" }))]);
    assert.equal(answered.error_code, "cancelled");
    assert.equal(h.app.state().screen, "closed");

    await h.app.actions.leave();
    assert.equal(h.seen.asked.length, 1);
    assert.deepEqual(h.seen.assigned, ["/uz/games/online"]);
    assert.equal(h.sent.some(([event]) => event === "room:leave"), false);
});

test("CR-07: Back on a closed room goes to the entry page, from a lobby and from a match", async () => {
    for (const seat of [room("waiting"), room("active", { phase: "play", matchId: "m1" })]) {
        const h = harness({ seat: { side: "host", state: seat } });
        await h.app.start();
        await settle();
        h.listeners.event("room:closed", { code: "expired" });

        h.app.guard.handlePopState();
        await settle();
        assert.deepEqual([h.seen.asked, h.seen.assigned, h.seen.replaced], [[], [], ["/uz/games/online"]]);
    }
});

test("CR-08: an answer that came after the time is not shown as an error", async () => {
    const h = harness({
        seat: { side: "host", state: room("active", { phase: "play", matchId: "m1" }) },
        replies: { "game:answer": { ok: false, error_code: "time_over", params: {} } },
    });
    await h.app.start();
    await settle();
    h.listeners.event("game:question", { matchId: "m1", side: "host", seq: 1, question: "1 + 1", options: ["2", "3"] });
    h.setStatus("online");
    h.app.dispatch("connection", { status: "online" });

    assert.equal((await h.app.actions.answer(0)).error_code, "time_over");
    assert.deepEqual([h.app.state().chosenIndex, h.seen.notes], [null, []]);
});

test("CR-09: an overtaken choice of language is not reported as a lost connection", async () => {
    const waiting = [];
    const h = harness({ seat: { side: "host", state: room("waiting") }, use: () => new Promise((resolve) => waiting.push(resolve)) });
    await h.app.start();
    const first = h.app.actions.setLocale("ru");
    const second = h.app.actions.setLocale("de");
    waiting[1](true);
    waiting[0](false);

    assert.deepEqual([(await first).ok, (await second).ok], [true, true]);
    assert.deepEqual([h.seen.locales, h.seen.notes], [["de"], []]);
});

test("CR-09: a new game opens the setup page of the chosen language", async () => {
    const h = harness({ seat: { side: "host", state: room("finished", { matchId: "m1", winner: "host", finishReason: "rope" }) } });
    await h.app.start();
    await h.app.actions.newGame();
    assert.deepEqual([h.seen.assigned, h.seen.replaced], [[], ["/ru/games/online/new"]]);
});

test("QA-07: Back on the result replaces the address, so it does not go round", async () => {
    const h = harness({ seat: { side: "host", state: room("finished", { matchId: "m1", winner: "host", finishReason: "rope" }) } });
    await h.app.start();
    await settle();
    h.app.guard.handlePopState();
    assert.deepEqual([h.seen.assigned, h.seen.replaced], [[], ["/uz/games/online"]]);
});

const finishedSide = (status, extra = {}) =>
    room(status, { phase: status === "active" ? "play" : null, matchId: "m1", players: { host: { name: "Anvar", exhausted: true }, guest: { name: "Malika" } }, ...extra });

test("QA-08: a side that has nothing left to play is told that leaving costs nothing", async () => {
    const rows = [
        [finishedSide("active"), "finished"],
        [finishedSide("paused", { absenceMs: null }), "finished"],
        [finishedSide("paused", { absenceMs: 30000 }), "match"],
        [finishedSide("active", { phase: "tiebreak", attemptUsed: false }), "match"],
        [finishedSide("active", { phase: "tiebreak", attemptUsed: true }), "finished"],
        [room("active", { phase: "play", matchId: "m1" }), "match"],
    ];
    for (const [state, kind] of rows) {
        const h = harness({ seat: { side: "host", state } });
        await h.app.start();
        await settle();
        const texts = [];
        h.seen.asked.length = 0;
        await h.app.actions.leave();
        texts.push(h.seen.questions.at(-1));
        assert.deepEqual(texts, [`screens.dialogs.leave_${kind}_text`], JSON.stringify(state));
    }
});

test("QA-10: a press that crossed the end of the match is silent", async () => {
    let ended = () => {};
    const h = harness({
        seat: { side: "host", state: room("active", { phase: "play", matchId: "m1" }) },
        replies: {
            "game:answer": () => {
                ended();
                return { ok: false, error_code: "match_not_active", params: {} };
            },
        },
    });
    await h.app.start();
    await settle();
    h.listeners.event("game:question", { matchId: "m1", side: "host", seq: 1, question: "1 + 1", options: ["2", "3"] });
    h.setStatus("online");
    h.app.dispatch("connection", { status: "online" });
    ended = () => h.listeners.event("room:state", room("finished", { matchId: "m1", winner: "guest", finishReason: "time" }));

    await h.app.actions.answer(0);
    assert.deepEqual([h.app.state().screen, h.seen.notes], ["result", []]);
});

test("REG-01: a viewer keeps the result whatever the server says when he asks again", async () => {
    for (const error_code of ["room_not_found", "watch_invalid", "kicked", "rate_limited"]) {
        const answers = [won(), { ok: false, error_code }];
        const h = harness({ screen: "watch", replies: { "room:watch:join": () => answers.shift() } });
        await h.app.start();
        await settle();
        h.setStatus("reconnecting");
        h.setStatus("online");
        await settle();
        assert.deepEqual([asks(h).length, h.app.state().screen], [2, "result"], error_code);
    }
});

test("REG-06: Leave on the result replaces the address, so Back does not bring the finished room", async () => {
    const h = harness({ seat: { side: "host", state: room("finished", { matchId: "m1", winner: "host", finishReason: "rope" }) } });
    await h.app.start();
    await settle();
    await h.app.actions.leave();
    assert.deepEqual([h.seen.assigned, h.seen.replaced], [[], ["/uz/games/online"]]);

    const lobby = harness({ seat: { side: "host", state: room("waiting") } });
    await lobby.app.start();
    await settle();
    await lobby.app.actions.leave();
    assert.deepEqual([lobby.seen.assigned, lobby.seen.replaced], [["/uz/games/online"], []]);
});
