"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const { openMatch, started, withServer } = require("./room.cjs");
const { CODES } = require("../../lib/online-match/codes.cjs");

const HOST = { uid: 7, sid: "host-session" };
const GUEST = { uid: 9, sid: "guest-session" };
const ELSEWHERE = { host: { uid: 7, sid: "phone" }, guest: { uid: 9, sid: "phone" } };
const IDENTITY = { host: HOST, guest: GUEST };
const otherSide = { host: "guest", guest: "host" };

const STATUSES = {
  async waiting(match) {
    return match;
  },
  async ready(match) {
    await match.join();
  },
  async active(match) {
    await match.join();
    await match.start();
  },
  async paused(match, side) {
    await match.join();
    await match.start();
    match.drop(otherSide[side]);
  },
  async finished(match, side) {
    await match.join();
    await match.start();
    assert.equal((await match.clients[otherSide[side]].call("room:leave", {})).ok, true);
  },
};

for (const side of ["host", "guest"]) {
  for (const [status, reach] of Object.entries(STATUSES)) {
    if (side === "guest" && status === "waiting") continue;
    test("15: the " + side + "'s account in another browser is offered its seat while " + status + " and takes it only on request (S-05)", withServer(async (harness) => {
      const match = await openMatch(harness);
      await reach(match, side);
      assert.equal(match.state().status, status);
      const playing = match.clients[side];
      const from = harness.emitted.length;
      const phone = harness.connect({ ...ELSEWHERE[side], roomCodeHint: match.code });
      assert.equal((await phone.call("room:sync", {})).error_code, "not_in_room");
      const offer = await phone.call("room:resolve", { code: match.code });
      assert.deepEqual([offer.ok, offer.ownSeat, offer.status], [true, side, status]);
      assert.equal(harness.emitted.slice(from).some((entry) => entry.event === "seat:replaced"), false);
      assert.equal((await playing.call("room:sync", {})).side, side);

      const reply = await phone.call("room:return", { code: match.code });
      assert.deepEqual([reply.ok, reply.youSide, reply.code], [true, side, match.code]);
      assert.equal(reply.state.players[side].connected, true);
      assert.deepEqual(
        harness.emitted.filter((entry) => entry.event === "seat:replaced").map((entry) => [entry.to, entry.payload]),
        [[playing.id, { code: match.code }]],
      );
      assert.equal((await playing.call("room:sync", {})).error_code, "not_in_room");
      assert.equal((await phone.call("room:sync", {})).side, side);
      playing.drop();
      assert.equal(match.state().players[side].connected, true);
    }));
  }
}

test("14: two tabs of one player give one seat:replaced and nothing more (S-04)", withServer(async (harness) => {
  const match = await started(harness);
  const older = match.clients.host;
  const newer = harness.connect(HOST);
  assert.equal((await newer.call("room:sync", {})).side, "host");
  const from = harness.emitted.length;
  harness.elapse(15000);
  assert.equal(harness.emitted.slice(from).some((entry) => entry.to === older.id), false);
  assert.equal(harness.emitted.filter((entry) => entry.event === "seat:replaced").length, 1);
  assert.equal((await older.call("room:start", {})).error_code, "host_only");
  assert.equal((await older.call("game:answer", {})).error_code, "not_in_room");
  assert.equal((await older.call("room:join", { code: match.code, teamName: "Again" })).error_code, "match_in_progress");
  older.drop();
  assert.deepEqual([match.state().status, match.state().players.host.connected], ["active", true]);
}));

test("14: the replaced tab takes the seat back with room:return (S-04)", withServer(async (harness) => {
  const match = await started(harness);
  const older = match.clients.host;
  const newer = harness.connect(HOST);
  assert.equal((await older.call("room:return", { code: match.code })).youSide, "host");
  assert.equal((await newer.call("room:sync", {})).error_code, "not_in_room");
}));

test("the browser that gave its seat away is free for another room", withServer(async (harness) => {
  const match = await openMatch(harness);
  const phone = harness.connect(ELSEWHERE.host);
  assert.equal((await phone.call("room:return", { code: match.code })).ok, true);
  const tab = harness.connect({ ...HOST, roomCodeHint: "" });
  const created = await tab.call("room:create", {
    mode: "math", visibility: "private", teamName: "Host", timeLimitSec: 60, math: { operations: ["+"], difficulty: "1" },
  });
  assert.equal(created.ok, true, created.error_code);
}));

test("room:return refuses with a code and gives nothing to a stranger", withServer(async (harness) => {
  const match = await openMatch(harness);
  const stranger = harness.connect({ uid: 11 });
  const code = async (value) => (await stranger.call("room:return", { code: value })).error_code;
  assert.equal(await code("12"), "room_code_invalid");
  assert.equal(await code(match.code === "000000" ? "000001" : "000000"), "room_not_found");
  assert.equal(await code(match.code), "not_in_room");
  await match.join();
  assert.equal(await code(match.code), "room_full");
  await match.start();
  assert.equal(await code(match.code), "match_in_progress");
  assert.equal((await match.clients.host.call("room:leave", {})).ok, true);
  assert.equal(await code(match.code), "room_finished");
}));

test("22: a socket that names no room or speaks no protocol gets no seat (S-17)", withServer(async (harness) => {
  const match = await started(harness);
  const from = harness.emitted.length;
  for (const extra of [{ roomCodeHint: "" }, { proto: 1 }, { proto: 0 }, { roomCodeHint: "999999" }]) {
    const tab = harness.connect({ ...HOST, ...extra });
    assert.notEqual((await tab.call("room:sync", {})).ok, true, JSON.stringify(extra));
  }
  assert.equal(harness.emitted.slice(from).some((entry) => entry.event === "seat:replaced" || entry.event === "room:you"), false);
  assert.equal((await match.clients.host.call("room:sync", {})).side, "host");
}));

test("28: an old page is sent home on a room event and left alone on the others (E-01, E-02)", withServer(async (harness) => {
  const old = harness.connect({ uid: 11, proto: 0 });
  const sent = () => harness.emitted.filter((entry) => entry.to === old.id);
  assert.equal(sent().find((entry) => entry.event === "session:ready").payload.proto, 2);
  for (const event of ["room:sync", "room:create", "room:join", "room:resolve", "room:return", "invite:resolve", "lobby:subscribe", "host:subjects:list", "game:answer"]) {
    const from = sent().length;
    assert.equal((await old.call(event, {})).error_code, "client_outdated", event);
    assert.deepEqual(sent().slice(from).map((entry) => [entry.event, entry.payload]), [["room:closed", { redirectToMain: true, reason: "client_outdated" }]], event);
  }
  const before = sent().length;
  for (const event of ["notifications:unsubscribe", "support:unsubscribe"]) assert.equal((await old.call(event, {})).ok, true, event);
  await old.call("notifications:subscribe", {});
  assert.equal(sent().slice(before).some((entry) => entry.event === "room:closed"), false);
}));

test("E-01: the handshake reads the protocol and the room of the address", withServer(async (harness) => {
  const source = fs.readFileSync(path.resolve(__dirname, "../../online-game-server.cjs"), "utf8");
  assert.match(source, /socket\.data\.proto = auth\.proto === PROTOCOL \? PROTOCOL : 0;/);
  assert.match(source, /socket\.data\.roomCodeHint = roomCodeHint;/);
}));

test("E-04: resolving a room says who waits and how the match is set, and whether the seat is one's own", withServer(async (harness) => {
  const match = await openMatch(harness);
  const stranger = harness.connect({ uid: 11 });
  const offer = {
    ok: true, code: match.code, status: "waiting", subjectName: match.created.state.subject.name, hostName: "Host", mode: "math",
    operations: ["+"], difficulty: "1", timeLimitSec: 60, visibility: "private", hostAway: false, ownSeat: "",
  };
  assert.deepEqual(await stranger.call("room:resolve", { code: match.code }), offer);
  const { token } = await match.clients.host.call("room:invite:create", {});
  const invited = await stranger.call("invite:resolve", { token });
  const { expiresAt, oneTime, ...rest } = invited;
  assert.deepEqual(rest, { ...offer, token });
  assert.deepEqual([typeof expiresAt, typeof oneTime], ["number", "boolean"]);
  match.drop("host");
  assert.equal((await stranger.call("room:resolve", { code: match.code })).hostAway, true);
}));

test("E-04: an invitation of a running match is closed for others and open for the seats", withServer(async (harness) => {
  const match = await openMatch(harness);
  const { token } = await match.clients.host.call("room:invite:create", {});
  await match.join();
  const stranger = harness.connect({ uid: 11 });
  assert.equal((await stranger.call("invite:resolve", { token })).error_code, "room_full");
  await match.start();
  assert.equal((await stranger.call("invite:resolve", { token })).error_code, "invite_closed");
  assert.equal((await harness.connect(ELSEWHERE.guest).call("invite:resolve", { token })).ownSeat, "guest");
}));

test("E-06: a set the application refuses keeps its code, anything else is set_load_failed", async () => {
  const original = globalThis.fetch;
  const { loadGameServer } = require("../support/game-server-harness.cjs");
  const harness = loadGameServer();
  try {
    for (const [body, code] of [
      [{ error: "x", error_code: "set_not_found" }, "set_not_found"],
      [{ error: "x", error_code: "set_not_public" }, "set_not_public"],
      [{ error: "x", error_code: "set_too_small" }, "set_too_small"],
      [{ error: "x", error_code: "user_not_found" }, "user_not_found"],
      [{ error: "x", error_code: "kicked" }, "set_load_failed"],
      [{ error: "x" }, "set_load_failed"],
    ]) {
      globalThis.fetch = async () => ({ ok: false, status: 422, async json() { return body; } });
      const host = harness.connect({ uid: 7 });
      const reply = await host.call("room:create", { mode: "subject", subjectId: 3, teamName: "Host" });
      assert.equal(reply.error_code, code, JSON.stringify(body));
      harness.clock.now += 20000;
    }
  } finally {
    harness.dispose();
    globalThis.fetch = original;
  }
});

test("27: every refusal of the room server has a code of the list and no sentence of its own (E-06)", () => {
  for (const file of ["../../online-game-server.cjs", "../../lib/room-report-handler.cjs"]) {
    const source = fs.readFileSync(path.resolve(__dirname, file), "utf8");
    assert.deepEqual(source.match(/ok: false,\s*error(_code)?:/g), null, file);
    const used = Array.from(source.matchAll(/refusal\("([a-z_]+)"/g), (found) => found[1]);
    assert.ok(used.length > 5, file);
    assert.deepEqual(used.filter((code) => !CODES.includes(code)), [], file);
  }
});
