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

function harness({ screen = "room", seat = null, replies = {}, agree = true, connected = { ok: true } } = {}) {
    const elements = { join: node(), lobby: node(), match: node(), result: node() };
    const sent = [];
    const seen = { urls: [], assigned: [], written: [], cleared: [], asked: [], notes: [], alarms: [], pushes: 0, reloads: 0, closes: 0 };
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
        },
        i18n: { t: (key) => key, refusalText: (answer) => `refused:${answer.error_code}`, use: async () => true },
        config: { createUrl: "/uz/games/online/new" },
        factories,
        announce: { note: (text) => seen.notes.push(text), polite() {}, assertive: (text) => seen.alarms.push(text) },
        openDialog: () => ({
            ask: async (question) => {
                seen.asked.push(question.title);
                return agree;
            },
            close: () => {
                seen.closes += 1;
            },
            isOpen: () => false,
        }),
        openRoom: { write: (record) => seen.written.push(record), clear: (code) => seen.cleared.push(code) },
        history: { pushState: () => { seen.pushes += 1; }, back() {} },
        location: { assign: (url) => seen.assigned.push(url), reload: () => { seen.reloads += 1; } },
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

test("U-50: a viewer who has a result or a refusal is not sent to the server again", async () => {
    const over = harness({ screen: "watch", replies: { "room:watch:join": seat("finished", { matchId: "m1", winner: "host", finishReason: "rope" }) } });
    await over.app.start();
    await settle();
    assert.equal(over.app.state().screen, "result");
    over.setStatus("reconnecting");
    over.setStatus("online");
    await settle();
    assert.equal(asks(over).length, 1);

    for (const error_code of ["watch_invalid", "watch_ended", "kicked"]) {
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
    const answers = [seat("active"), { ok: false, error_code: "watch_ended" }];
    const h = harness({ screen: "watch", replies: { "room:watch:join": () => answers.shift() } });
    await h.app.start();
    await settle();
    h.setStatus("reconnecting");
    h.setStatus("online");
    await settle();

    assert.deepEqual([h.app.state().screen, h.app.state().refusal.error_code], ["refused", "watch_ended"]);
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
