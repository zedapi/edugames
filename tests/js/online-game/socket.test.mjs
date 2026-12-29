import { test } from "node:test";
import assert from "node:assert/strict";
import { createConnection, UPDATE_MARK_KEY } from "../../../resources/game-online/net/socket.js";
import { createFakeServer, createStorage, createTimers } from "./fakes.mjs";

function page({ proto = 2, tokens = [], storage = createStorage(), roomCode = () => "627248", onlineTarget = null, leaves = true, start = 0 } = {}) {
    const timers = createTimers(start);
    const server = createFakeServer({ proto });
    const calls = [];
    const statuses = [];
    let departures = 0;
    let loads = 0;
    const connection = createConnection({
        url: "https://play.test",
        token: "first",
        tokenRefreshUrl: "/token",
        csrfToken: "csrf",
        roomCode,
        loadIo: async () => {
            loads += 1;
            return server.io;
        },
        fetch: async (url, init) => {
            calls.push({ url, init, at: timers.now() });
            const next = tokens.length > 1 ? tokens.shift() : tokens[0];
            if (next === "network") {
                throw new Error("offline");
            }
            const status = typeof next === "number" ? next : 200;
            return { status, json: async () => (status === 200 ? { ok: true, token: next || "renewed" } : { ok: false }) };
        },
        schedule: timers.schedule,
        now: timers.now,
        random: () => 0,
        onlineTarget,
        storage,
        goToEntry: leaves
            ? () => {
                  departures += 1;
              }
            : null,
    });
    connection.onStatus((status) => statuses.push(status));
    return { timers, server, connection, calls, statuses, storage, departures: () => departures, loads: () => loads };
}

async function online(view) {
    const answer = view.connection.connect();
    await view.timers.advance(0);
    return answer;
}

test("the client library is loaded at the first connect and auth is read for every attempt", async () => {
    let code = "111111";
    const view = page({ roomCode: () => code });
    assert.equal(view.loads(), 0);
    assert.equal((await online(view)).ok, true);
    code = "222222";
    view.server.socket().drop();
    view.server.socket().connect();
    await view.timers.advance(0);
    assert.equal(view.loads(), 1);
    assert.deepEqual(view.server.auths, [
        { token: "first", roomCode: "111111", proto: 2 },
        { token: "first", roomCode: "222222", proto: 2 },
    ]);
    assert.deepEqual(view.statuses, ["connecting", "online", "reconnecting", "online"]);
});

test("room:sync goes first and nothing else leaves before its answer", async () => {
    const view = page();
    let release;
    view.server.answers["room:sync"] = () => {
        release = true;
    };
    view.connection.connect();
    await view.timers.advance(0);
    assert.equal(release, true);
    const early = await view.connection.request("game:answer", {});
    assert.equal(early.error_code, "offline");
    assert.deepEqual(view.server.sent(), ["room:sync"]);
});

test("31: a request without an answer ends after 8 s", async () => {
    const view = page();
    await online(view);
    let answer = null;
    view.connection.request("room:start", {}).then((result) => {
        answer = result;
    });
    await view.timers.advance(7999);
    assert.equal(answer, null);
    await view.timers.advance(1);
    assert.deepEqual(answer, { ok: false, error_code: "timeout", params: {} });
});

test("S-11: a drop ends the waiting requests and empties the buffer", async () => {
    const view = page();
    await online(view);
    const waiting = view.connection.request("game:answer", {});
    view.server.socket().sendBuffer.push("packet");
    view.server.socket().drop();
    assert.equal((await waiting).error_code, "offline");
    assert.equal(view.server.socket().sendBuffer.length, 0);
    assert.equal((await view.connection.request("game:answer", {})).error_code, "offline");
    assert.equal(view.server.sent().filter((type) => type === "game:answer").length, 1);
});

test("31: a network error or a 5xx renews the token after 1, 3, 9 and 27 s", async () => {
    const view = page({ tokens: ["network", 503, "network", 502, "late"] });
    await online(view);
    view.server.socket().drop("io server disconnect");
    await view.timers.advance(41000);
    assert.deepEqual(view.calls.map((call) => call.at), [0, 1000, 4000, 13000, 40000]);
    assert.equal(view.connection.status(), "online");
    assert.equal(view.server.auths.at(-1).token, "late");
    assert.equal(view.calls[0].init.headers["X-CSRF-TOKEN"], "csrf");
});

for (const status of [401, 419]) {
    test(`31: ${status} ends the session`, async () => {
        const view = page({ tokens: [status] });
        await online(view);
        view.server.socket().drop("io server disconnect");
        await view.timers.advance(120000);
        assert.equal(view.connection.status(), "session_ended");
        assert.equal(view.calls.length, 1);
        assert.equal(view.server.auths.length, 1);
        assert.equal((await view.connection.connect()).error_code, "unauthorized");
    });
}

test("31: a refused token is renewed three times at most", async () => {
    const view = page({ tokens: ["again"] });
    view.server.refuse = { message: "unauthorized", active: false };
    const answer = view.connection.connect();
    await view.timers.advance(600000);
    assert.equal(view.calls.length, 3);
    assert.equal(view.server.auths.length, 4);
    assert.equal(view.connection.status(), "session_ended");
    assert.equal((await answer).ok, false);
});

test("31: a connection that stands gives the three renewals back", async () => {
    const view = page({ tokens: ["again"] });
    view.server.refuse = { message: "unauthorized", active: false };
    view.connection.connect();
    await view.timers.advance(700);
    view.server.refuse = null;
    await view.timers.advance(400);
    assert.equal(view.connection.status(), "online");
    const before = view.calls.length;
    view.server.refuse = { message: "unauthorized", active: false };
    view.server.socket().drop();
    view.server.socket().connect();
    await view.timers.advance(600000);
    assert.equal(view.calls.length - before, 3);
});

test("31: no proto means three tries at 5 s, one move to the entry page and never a second", async () => {
    const storage = createStorage();
    const first = page({ proto: 0, storage });
    first.connection.connect();
    await first.timers.advance(14999);
    assert.equal(first.connection.status(), "updating");
    assert.equal(first.server.auths.length, 3);
    assert.equal(first.departures(), 0);
    await first.timers.advance(1);
    assert.equal(first.server.auths.length, 4);
    assert.equal(first.departures(), 1);

    const second = page({ proto: 0, storage });
    second.connection.connect();
    await second.timers.advance(60000);
    assert.equal(second.departures(), 0);
    assert.equal(second.connection.status(), "updating");
    second.server.proto = 2;
    await second.timers.advance(5000);
    assert.equal(second.connection.status(), "online");
});

test("E-03: a good session forgets the departure, so the next release in the same tab leaves again", async () => {
    const storage = createStorage();
    const release = async () => {
        const view = page({ proto: 0, storage });
        view.connection.connect();
        await view.timers.advance(20000);
        return view.departures();
    };
    assert.equal(await release(), 1);
    assert.equal(await release(), 0);
    await online(page({ storage }));
    assert.equal(await release(), 1);
});

test("E-03: a page with no way to leave keeps trying, marks nothing and gets through", async () => {
    const storage = createStorage();
    const view = page({ proto: 0, storage, leaves: false });
    view.connection.connect();
    await view.timers.advance(20000);
    assert.equal(storage.getItem(UPDATE_MARK_KEY), null);
    view.server.proto = 2;
    await view.timers.advance(5000);
    assert.equal(view.connection.status(), "online");
});

test("E-03: without a storage for the mark the page stays", async () => {
    const view = page({ proto: 0, storage: null });
    view.connection.connect();
    await view.timers.advance(60000);
    assert.equal(view.departures(), 0);
});

test("S-02: room:alive is acknowledged", async () => {
    const view = page();
    await online(view);
    let answer = null;
    view.server.socket().receive("room:alive", {}, (value) => {
        answer = value;
    });
    assert.deepEqual(answer, { ok: true });
});

test("S-04: a replaced seat stops the reconnect until takeBack sends room:return", async () => {
    const target = { addEventListener: (type, listener) => (target.listener = listener) };
    const view = page({ onlineTarget: target });
    const events = [];
    view.connection.onEvent((type) => events.push(type));
    await online(view);
    view.server.socket().receive("seat:replaced", { code: "627248" });
    target.listener();
    await view.timers.advance(600000);
    assert.equal(view.connection.status(), "replaced");
    assert.equal(view.server.auths.length, 1);
    assert.equal((await view.connection.connect()).error_code, "replaced");
    assert.ok(events.includes("seat:replaced"));

    view.server.answers["room:return"] = (payload) => ({ ok: true, code: payload.code, youSide: "host" });
    const back = view.connection.takeBack();
    await view.timers.advance(0);
    assert.equal((await back).ok, true);
    assert.deepEqual(view.server.log.at(-3), ["room:return", { code: "627248" }]);
    assert.equal(view.connection.status(), "online");
    assert.ok(events.includes("room:return"));
});

test("S-04: a refused takeBack leaves the page replaced", async () => {
    const view = page();
    await online(view);
    view.server.socket().receive("seat:replaced", {});
    view.server.answers["room:return"] = () => ({ ok: false, error_code: "room_not_found" });
    const back = view.connection.takeBack();
    await view.timers.advance(0);
    assert.equal((await back).error_code, "room_not_found");
    assert.equal(view.connection.status(), "replaced");
});

test("S-05: a refused return from the card of the same account does not mark the page replaced", async () => {
    const view = page();
    await online(view);
    view.server.answers["room:return"] = () => ({ ok: false, error_code: "room_not_found" });
    const back = view.connection.takeBack();
    await view.timers.advance(0);
    assert.equal((await back).error_code, "room_not_found");
    assert.equal(view.connection.status(), "online");
});

test("S-02: room:alive is answered on every status", async () => {
    const view = page({ proto: 0 });
    view.connection.connect();
    await view.timers.advance(0);
    let answer = null;
    view.server.socket().receive("room:alive", (value) => {
        answer = value;
    });
    assert.equal(view.connection.status(), "updating");
    assert.deepEqual(answer, { ok: true });
});

test("S-12: a connection the server turns away waits longer each time, a minute at most, and starts over once it stood", async () => {
    const view = page();
    const { server, timers } = view;
    const waits = async (count) => {
        const found = [];
        let last = timers.now();
        while (found.length < count) {
            const seen = server.auths.length;
            await timers.advance(1000);
            if (server.auths.length > seen) {
                found.push(timers.now() - last);
                last = timers.now();
            }
        }
        return found;
    };
    server.refuse = { message: "too_many_connections", active: false };
    view.connection.connect();
    await timers.advance(0);
    assert.deepEqual(await waits(6), [5000, 10000, 20000, 40000, 60000, 60000]);
    assert.equal(view.calls.length, 0);
    server.refuse = null;
    await timers.advance(60000);
    assert.equal(view.connection.status(), "online");
    server.refuse = { message: "too_many_connections", active: false };
    server.socket().drop("io server disconnect");
    assert.deepEqual((await waits(3)).slice(1), [5000, 10000]);
});

test("S-12: the browser's online event reconnects at once", async () => {
    const target = { addEventListener: (type, listener) => (target.listener = listener) };
    const view = page({ onlineTarget: target });
    view.server.refuse = { message: "down", active: false };
    view.connection.connect();
    await view.timers.advance(0);
    view.server.refuse = null;
    target.listener();
    await view.timers.advance(0);
    assert.equal(view.connection.status(), "online");
    assert.equal(view.timers.now(), 0);
});

test("S-12: connect() on a connection that is down tries at once, once a second at most", async () => {
    const view = page();
    view.server.refuse = { message: "down", active: false };
    view.connection.connect();
    await view.timers.advance(0);
    assert.equal(view.server.auths.length, 1);

    view.connection.connect();
    await view.timers.advance(0);
    assert.equal(view.server.auths.length, 2);
    view.connection.connect();
    await view.timers.advance(999);
    view.connection.connect();
    await view.timers.advance(0);
    assert.equal(view.server.auths.length, 2);

    await view.timers.advance(1);
    view.server.refuse = null;
    const answer = view.connection.connect();
    await view.timers.advance(0);
    assert.equal((await answer).ok, true);
    assert.equal(view.server.auths.length, 3);
});

test("S-12: connect() leaves an attempt that is running and drops the planned one", async () => {
    const view = page();
    view.connection.connect();
    await view.timers.advance(0);
    view.server.socket().drop();
    view.server.socket().io.reconnectAttempt();
    view.connection.connect();
    await view.timers.advance(0);
    assert.equal(view.server.auths.length, 1);

    const refusedView = page();
    refusedView.server.refuse = { message: "down", active: false };
    refusedView.connection.connect();
    await refusedView.timers.advance(0);
    refusedView.server.refuse = null;
    refusedView.connection.connect();
    await refusedView.timers.advance(600000);
    assert.equal(refusedView.server.auths.length, 2);
});

test("S-12: connect() wakes a waiting token renewal", async () => {
    const view = page({ tokens: ["network", "back"] });
    await online(view);
    view.server.socket().drop("io server disconnect");
    await view.timers.advance(0);
    view.connection.connect();
    await view.timers.advance(350);
    assert.equal(view.connection.status(), "online");
});

test("S-12: the online event cuts a token wait short", async () => {
    const target = { addEventListener: (type, listener) => (target.listener = listener) };
    const view = page({ onlineTarget: target, tokens: ["network", "back"] });
    await online(view);
    view.server.socket().drop("io server disconnect");
    await view.timers.advance(0);
    target.listener();
    await view.timers.advance(350);
    assert.equal(view.connection.status(), "online");
});

test("the token is rotated a minute before it ends", async () => {
    const view = page({ tokens: ["rotated"] });
    view.server.answers["session:refresh"] = () => ({ ok: true, expiresAt: 0 });
    await online(view);
    view.server.socket().receive("session:ready", { proto: 2, expiresAt: 120 });
    await view.timers.advance(59999);
    assert.equal(view.calls.length, 0);
    await view.timers.advance(1);
    assert.deepEqual(view.server.log.at(-1), ["session:refresh", { token: "rotated" }]);
});

const creations = (view) => view.server.log.filter(([type]) => type === "room:create").map(([, payload]) => payload);

test("S-11: the same press repeats its requestId while the outcome is unknown", async () => {
    const view = page();
    await online(view);
    const lost = view.connection.createRoom({ mode: "math" });
    await view.timers.advance(8000);
    assert.equal((await lost).error_code, "timeout");
    view.server.socket().drop();
    assert.equal((await view.connection.createRoom({ mode: "math" })).error_code, "offline");
    view.server.socket().connect();
    await view.timers.advance(0);
    view.server.answers["room:create"] = () => ({ ok: true, recovered: true, code: "627248", youSide: "host" });
    const again = view.connection.createRoom({ mode: "math" });
    await view.timers.advance(0);
    assert.equal((await again).recovered, true);
    const [first, second] = creations(view);
    assert.equal(first.requestId, second.requestId);
    assert.match(first.requestId, /^.{8,64}$/);
    assert.equal(first.mode, "math");
    assert.deepEqual(view.server.sent().slice(-2), ["room:sync", "room:create"]);
});

test("S-11: a new requestId after a definite answer and for another press", async () => {
    const view = page();
    await online(view);
    view.server.answers["room:create"] = () => ({ ok: false, error_code: "already_in_room" });
    for (let index = 0; index < 2; index += 1) {
        const answer = view.connection.createRoom({ mode: "math" });
        await view.timers.advance(0);
        await answer;
    }
    delete view.server.answers["room:create"];
    for (const mode of ["math", "subject"]) {
        const answer = view.connection.createRoom({ mode });
        await view.timers.advance(8000);
        await answer;
    }
    const ids = creations(view).map((payload) => payload.requestId);
    assert.equal(new Set(ids).size, 4);
});

test("disconnect leaves no connection and no timer behind", async () => {
    const view = page();
    await online(view);
    view.connection.disconnect();
    assert.equal(view.connection.status(), "idle");
    assert.deepEqual(view.timers.waits(), []);
    assert.equal((await online(view)).ok, true);
});

for (const minutes of [2, -2, 10, -10]) {
    test(`CR-10: the renewal follows the server clock when the device is ${minutes} minutes wrong`, async () => {
        const view = page({ tokens: ["rotated"], start: 1800000000000 });
        const serverNow = () => view.timers.now() - minutes * 60000;
        view.server.answers["room:sync"] = () => ({ ok: false, error_code: "not_in_room", serverNow: serverNow() });
        view.server.answers["session:refresh"] = () => ({ ok: true, expiresAt: 0 });
        view.server.expiresAt = Math.round(serverNow() / 1000) + 300;
        await online(view);

        await view.timers.advance(239000);
        assert.equal(view.calls.length, 0);
        await view.timers.advance(1000);
        assert.equal(view.calls.length, 1);
    });
}
