"use strict";

const assert = require("node:assert/strict");
const { EventEmitter } = require("node:events");
const net = require("node:net");
const test = require("node:test");
const { createLiveCalls } = require("../lib/live-calls.cjs");
const { liveKey } = require("../lib/live-signing.cjs");
const { PICTURE, bank, startGame } = require("./support/online-live-run.cjs");

const NOBODY = "0".repeat(32);

function wire(port, text) {
  return new Promise((resolve) => {
    const chunks = [];
    const socket = net.connect(port, "127.0.0.1", () => socket.write(Buffer.from(text, "latin1")));
    socket.on("data", (chunk) => chunks.push(chunk));
    socket.on("error", () => {});
    socket.setTimeout(3000, () => socket.destroy());
    socket.on("close", () => resolve(Buffer.concat(chunks).toString("latin1")));
  });
}

test("the site finds the open rooms of one account, and a room by its code or its mark", async (t) => {
  const game = await startGame(t);
  const laylo = await game.player({ uid: 7 });
  const aziz = await game.player({ uid: 8, session: 2 });
  const code = await game.room(laylo);
  await game.room(aziz, { mode: "math", math: { operations: ["+"], difficulty: "1" }, opponentType: "bot", bot: { name: "Robot" } });

  const listed = await game.call("rooms", { user_id: 7 });
  assert.equal(listed.status, 200);
  assert.equal(listed.signed, true);
  assert.equal(listed.body.rooms.length, 1);
  const [empty] = listed.body.rooms;
  assert.match(empty.room, /^[0-9a-f]{32}$/);
  assert.equal(Number.isSafeInteger(empty.created_at), true);
  assert.deepEqual(empty, {
    room: empty.room,
    people: null,
    status: "waiting",
    mode: "subject",
    created_at: empty.created_at,
    host: { name: "Laylo", connected: true, bot: false },
    guest: null,
    subject: { id: 3, name: "To'plam 3" },
    question_count: 8,
    too_long: [],
  });

  await game.join(await game.player({ gid: "first" }), code, "Bobur");
  const found = await game.found(code);
  assert.match(found.people, /^[0-9a-f]{32}$/);
  assert.equal(found.status, "ready");
  assert.deepEqual(found.guest, { name: "Bobur", connected: true, bot: false });
  assert.equal(found.questions.length, 8);
  assert.deepEqual(found.questions.slice(0, 2), [
    { number: 1, text: "Savol 1", options: ["right-1", "wrong-a", "wrong-b", "wrong-c"], correct: "right-1", image_url: "", image_unavailable: true },
    { number: 2, text: "Savol 2", options: ["right-2", "wrong-a", "wrong-b", "wrong-c"], correct: "right-2", image_url: PICTURE + "2.png", image_unavailable: false },
  ]);
  assert.deepEqual((await game.call("room", { room: found.room })).body.room, found);
  assert.equal((await game.call("room", { room: found.room })).text.includes(code), false);

  const [maths] = (await game.call("rooms", { user_id: 8 })).body.rooms;
  assert.deepEqual([maths.mode, maths.question_count, maths.guest.name, maths.guest.bot], ["math", 120, "Robot", true]);
  assert.deepEqual((await game.call("room", { room: maths.room })).body.room.questions, []);
  assert.deepEqual((await game.call("rooms", { user_id: 9 })).body, { rooms: [] });
});

test("refused lengths are named by their number, also when the check fails", async (t) => {
  const questions = bank(6);
  questions[2].text = "x".repeat(500);
  questions[4].text = "BROKEN";
  const game = await startGame(t, { sets: { 3: questions } });
  const code = await game.room(await game.player({ uid: 7 }));
  await game.join(await game.player({ gid: "first" }), code, "Bobur");
  const found = await game.found(code);
  assert.deepEqual(found.too_long, [3, 5]);
  const refused = await game.ticket(found);
  assert.deepEqual([refused.status, refused.signed, refused.body], [409, true, { error: "too_long" }]);
});

test("a missing room is a signed answer, and a malformed order says so", async (t) => {
  const game = await startGame(t);
  const gone = await game.call("room", { room: NOBODY });
  assert.deepEqual([gone.status, gone.signed, gone.body], [404, true, { error: "room_gone" }]);
  assert.equal((await game.call("room", { code: "123456" })).status, 404);
  assert.equal((await game.ticket({ room: NOBODY, people: NOBODY })).status, 404);

  const malformed = [
    ["rooms", {}],
    ["rooms", { user_id: "7" }],
    ["rooms", { user_id: 0 }],
    ["rooms", []],
    ["rooms", null],
    ["room", {}],
    ["room", { code: 123456 }],
    ["room", { code: "123456", room: NOBODY }],
    ["room", { room: { length: 32 } }],
    ["ticket", { session_id: 1, choice: 1, room: NOBODY, people: null }],
    ["ticket", { session_id: 1, choice: -1, room: NOBODY, people: NOBODY }],
    ["ticket", { session_id: "1", choice: 1, room: NOBODY, people: NOBODY }],
    ["revoke", {}],
  ];
  for (const [route, body] of malformed) {
    const reply = await game.call(route, body);
    assert.deepEqual([reply.status, reply.signed, reply.body], [400, true, { error: "bad_request" }], JSON.stringify(body));
  }
  const broken = await game.call("room", null, { text: '{"code":"123456"' });
  assert.deepEqual([broken.status, broken.body], [400, { error: "bad_request" }]);
  assert.equal(game.log.includes("123456"), false);
});

test("an unsigned, repeated, old, forwarded or oversized call is refused without a signature", async (t) => {
  const game = await startGame(t);
  const body = { room: NOBODY };
  const nonce = "0123456789abcdef0123456789abcdef";
  assert.equal((await game.call("room", body, { nonce })).status, 404);

  const refused = [
    [403, { nonce }],
    [403, { time: Date.now() - 11000 }],
    [403, { time: Date.now() + 11000 }],
    [403, { key: liveKey("l".repeat(40), "live-control:v2") }],
    [403, { sent: '{"room":"' + "1".repeat(32) + '"}' }],
    [403, { headers: { "X-Live-Signature": "" } }],
    [403, { headers: { "X-Forwarded-For": "203.0.113.9" } }],
    [403, { headers: { "X-Forwarded-For": "" } }],
    [403, { headers: { "X-Real-IP": "127.0.0.1" } }],
    [403, { headers: { "CF-Connecting-IP": "203.0.113.9" } }],
    [413, { text: JSON.stringify({ room: NOBODY, more: "x".repeat(4096) }) }],
  ];
  for (const [status, change] of refused) {
    const reply = await game.call("room", body, change);
    assert.deepEqual([reply.status, reply.signed], [status, false], JSON.stringify(change).slice(0, 80));
  }
  assert.equal((await game.raw({ path: "/internal/live/v2/room", method: "GET" })).status, 403);
  assert.equal((await game.raw({ path: "/internal/live/v2/other" }, "{}")).status, 404);
  assert.equal((await game.raw({ path: "/internal/live/v2/room?x=1" }, "{}")).status, 404);
  assert.equal((await game.raw({ path: "/healthz", method: "GET" })).status, 200);
});

test("a raw byte in the signature and a call cut in the middle leave the server running", async (t) => {
  const game = await startGame(t);
  const head = (signature, length) =>
    "POST /internal/live/v2/room HTTP/1.1\r\nHost: x\r\nX-Live-Time: " + Date.now() +
    "\r\nX-Live-Nonce: " + NOBODY + "\r\nX-Live-Signature: " + signature + "\r\nContent-Length: " + length + "\r\n\r\n";
  assert.match(await wire(game.port, head("\xe9", 2) + "{}"), /^HTTP\/1\.1 403 /);
  assert.match(await wire(game.port, head("a".repeat(63) + "\xe9", 2) + "{}"), /^HTTP\/1\.1 403 /);
  assert.match(await wire(game.port, head("\xe9".repeat(64), 2) + "{}"), /^HTTP\/1\.1 403 /);

  await new Promise((resolve) => {
    const socket = net.connect(game.port, "127.0.0.1", () =>
      socket.write(head("a".repeat(64), 100) + "{", () => setTimeout(() => socket.resetAndDestroy(), 50)));
    socket.on("close", resolve);
  });
  assert.equal((await game.call("room", { room: NOBODY })).status, 404);
  assert.equal(game.exited, null);
});

test("an address that is not local gets no work done", () => {
  const worked = [];
  const answers = new Map([["/x", () => worked.push("x")]]);
  const handle = createLiveCalls({ key: "k", now: Date.now, answers, fail() {} });
  for (const remoteAddress of ["10.0.0.5", "203.0.113.127", "::ffff:10.0.0.5", "1127.0.0.1", undefined]) {
    const req = Object.assign(new EventEmitter(), { url: "/x", method: "POST", headers: {}, socket: { remoteAddress } });
    const res = Object.assign(new EventEmitter(), { writeHead: (status) => (res.status = status), end() {} });
    assert.equal(handle(req, res), true);
    assert.equal(res.status, 403, String(remoteAddress));
    assert.equal(req.listenerCount("data"), 0);
  }
  assert.deepEqual(worked, []);
});

test("an error or a body that never ends closes the call instead of leaving it open", async (t) => {
  t.mock.timers.enable({ apis: ["setTimeout"] });
  const failures = [];
  const answers = new Map([["/x", () => [200, {}]]]);
  const broken = () => {
    throw new Error("no clock");
  };
  const handle = createLiveCalls({ key: "k", now: broken, answers, fail: (error) => failures.push(error.message) });
  const call = () => {
    const req = Object.assign(new EventEmitter(), { url: "/x", method: "POST", headers: {}, socket: { remoteAddress: "127.0.0.1" } });
    const res = Object.assign(new EventEmitter(), { closed: 0, destroy: () => (res.closed += 1) });
    handle(req, res);
    return { req, res };
  };
  const failed = call();
  failed.req.emit("end");
  assert.deepEqual([failed.res.closed, failures], [1, ["no clock"]]);
  const endless = call();
  t.mock.timers.tick(5000);
  assert.deepEqual([failed.res.closed, endless.res.closed], [1, 1]);
});

const switchedOff = {
  "the switch is off": { LIVE_BROADCAST_ENABLED: "false" },
  "the switch is absent": { LIVE_BROADCAST_ENABLED: "" },
  "the secret is short": { LIVE_BROADCAST_SECRET: "l".repeat(31) },
  "the check of lengths is missing": { TEST_LIVE_FIT: "missing" },
};
for (const [name, env] of Object.entries(switchedOff)) {
  test("nothing of the broadcast exists when " + name + ", and the game runs", async (t) => {
    const game = await startGame(t, { env });
    for (const route of ["rooms", "room", "ticket", "revoke"]) {
      const reply = await game.call(route, { user_id: 7 });
      assert.deepEqual([reply.status, reply.signed, reply.text], [404, false, "Not found"]);
    }
    assert.equal(await game.open("/live-broadcast", { ticket: "a".repeat(43) }).settled, "Invalid namespace");
    const code = await game.room(await game.player({ uid: 7 }));
    await game.join(await game.player({ gid: "first" }), code, "Bobur");
  });
}
