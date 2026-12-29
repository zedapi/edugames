"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { openMatch, started, withServer } = require("./room.cjs");
const { loadGameServer } = require("../support/game-server-harness.cjs");

const GUEST = { uid: 9, sid: "guest-session" };
const HOST = { uid: 7, sid: "host-session" };
const MATH = { mode: "math", visibility: "private", teamName: "Host", timeLimitSec: 60, math: { operations: ["+"], difficulty: "1" } };
const codeOf = async (client, event, payload) => (await client.call(event, payload)).error_code;
const closedFor = (harness, to) => harness.emitted.filter((entry) => entry.to === to && entry.event === "room:closed").map((entry) => entry.payload);

test("12: a friend sits down while the host is away, and the host comes back to him (S-01)", withServer(async (harness) => {
  const match = await openMatch(harness);
  match.drop("host");
  harness.elapse(60000);
  await match.join();
  assert.deepEqual([match.state().status, match.state().players.host.connected], ["ready", false]);
  match.back("host");
  assert.equal(match.state().status, "ready");
  assert.equal((await match.clients.host.call("room:start", {})).ok, true);
}));

test("12: /healthz leaves out a room before the start whose host is away (S-01)", async () => {
  let handler;
  const harness = loadGameServer({
    stubs: {
      http: {
        createServer: (serve) => {
          handler = serve;
          return { listen() {}, close() {}, on() {} };
        },
      },
    },
  });
  const rooms = () => {
    let body = "";
    handler({ url: "/healthz", headers: {} }, { setHeader() {}, end: (text) => (body = text) });
    return JSON.parse(body).rooms;
  };
  try {
    const match = await openMatch(harness);
    assert.equal(rooms(), 1);
    await match.join();
    match.drop("host");
    assert.equal(rooms(), 0);
    match.back("host");
    assert.equal(rooms(), 1);
    await match.start();
    match.drop("host");
    assert.equal(rooms(), 1);
  } finally {
    harness.dispose();
  }
});

for (const offset of [-1, 0, 1]) {
  const open = offset < 0;
  test("12: " + offset + " ms around the wait limit code, invitation, list and start answer alike (S-01)", async () => {
    const original = globalThis.fetch;
    const answers = {};
    for (const action of ["resolve", "join", "invite", "joinByInvite", "return", "start", "list"]) {
      const harness = loadGameServer({ env: { GAME_ONLINE_PUBLIC_ROOMS_ENABLED: "1" } });
      try {
        const host = harness.connect(HOST);
        const visibility = action === "list" ? "public" : "private";
        const created = await host.call("room:create", { ...MATH, visibility });
        const { token } = visibility === "private" ? await host.call("room:invite:create", {}) : {};
        const stranger = harness.connect({ uid: 11 });
        if (action === "start") await harness.connect(GUEST).call("room:join", { code: created.code, teamName: "Guest" });
        const deadline = (await host.call("room:sync", {})).state.waitDeadlineAt;
        harness.advance(deadline - harness.clock.now + offset);
        const reply = action === "resolve" ? await stranger.call("room:resolve", { code: created.code })
          : action === "join" ? await stranger.call("room:join", { code: created.code, teamName: "Friend" })
          : action === "invite" ? await stranger.call("invite:resolve", { token })
          : action === "joinByInvite" ? await stranger.call("room:joinByInvite", { token, teamName: "Friend" })
          : action === "return" ? await harness.connect({ uid: 7, sid: "phone" }).call("room:return", { code: created.code })
          : action === "start" ? await host.call("room:start", {})
          : await stranger.call("lobby:subscribe", {});
        answers[action] = action === "list" ? reply.rooms.length === 1 : reply.ok;
      } finally {
        harness.dispose();
        globalThis.fetch = original;
      }
    }
    assert.deepEqual(answers, { resolve: open, join: open, invite: open, joinByInvite: open, return: open, start: open, list: open });
  });
}

test("13: a silent guest refuses the start after 2 s and is treated as dropped (S-02)", withServer(async (harness) => {
  const match = await openMatch(harness);
  await match.join();
  match.clients.guest.mute();
  const pending = match.clients.host.call("room:start", {});
  assert.equal(await codeOf(match.clients.host, "room:start", {}), "match_in_progress");
  harness.elapse(1999);
  assert.equal(match.state().status, "ready");
  harness.elapse(1);
  assert.equal((await pending).error_code, "opponent_offline");
  assert.deepEqual([match.state().status, match.state().players.guest.connected, match.clients.guest.connected()], ["waiting", false, false]);
  assert.equal(harness.emitted.some((entry) => entry.event === "match:countdown"), false);
}));

test("13: against a bot the start asks the host alone (S-02)", withServer(async (harness) => {
  const match = await openMatch(harness, { bot: { difficulty: "easy" } });
  assert.equal(harness.emitted.filter((entry) => entry.event === "room:alive").length, 0);
  match.drop("host");
  match.back("host");
  assert.deepEqual(harness.emitted.filter((entry) => entry.event === "room:alive").map((entry) => entry.to), [match.clients.host.id]);
}));

test("13: a guest who is silent before a resume is treated as dropped (S-02)", withServer(async (harness) => {
  const match = await started(harness);
  match.clients.guest.mute();
  match.drop("host");
  match.back("host");
  assert.equal(match.state().status, "paused");
  harness.elapse(2000);
  assert.deepEqual([match.state().status, match.state().players.guest.connected], ["paused", false]);
  match.back("guest");
  assert.equal(match.toRoom("match:countdown").at(-1).why, "resume");
}));

test("16: the wait begins once more at the first guest, not at the second, and the invitation ends with it (S-06)", withServer(async (harness) => {
  const match = await openMatch(harness);
  const first = match.state().waitDeadlineAt;
  const { token } = await match.clients.host.call("room:invite:create", {});
  harness.elapse(100000);
  const passer = harness.connect({ uid: 11 });
  assert.equal((await passer.call("room:join", { code: match.code, teamName: "Passer" })).ok, true);
  const renewed = harness.clock.now + 900000;
  assert.deepEqual([first < renewed, match.state().waitDeadlineAt], [true, renewed]);
  assert.equal((await passer.call("room:leave", {})).ok, true);
  harness.elapse(100000);
  assert.equal((await harness.connect({ uid: 12 }).call("invite:resolve", { token })).expiresAt, renewed);
  await match.join();
  assert.equal(match.state().waitDeadlineAt, renewed);
}));

test("16: a flickering guest keeps the seat for the grace time, others read room_full (S-07)", withServer(async (harness) => {
  const match = await openMatch(harness);
  await match.join();
  match.drop("guest");
  const stranger = harness.connect({ uid: 11 });
  assert.equal(await codeOf(stranger, "room:resolve", { code: match.code }), "room_full");
  assert.equal(await codeOf(stranger, "room:join", { code: match.code, teamName: "Stranger" }), "room_full");
  harness.elapse(44999);
  assert.equal(await codeOf(stranger, "room:join", { code: match.code, teamName: "Stranger" }), "room_full");
  harness.elapse(1);
  assert.equal((await stranger.call("room:join", { code: match.code, teamName: "Stranger" })).ok, true);
  harness.elapse(60000);
  assert.equal(match.state().players.guest.name, "Stranger");
}));

test("16: a public room is off the list while its host is away or the seat is held, and back after (S-07)", async () => {
  const harness = loadGameServer({ env: { GAME_ONLINE_PUBLIC_ROOMS_ENABLED: "1" } });
  try {
  const host = harness.connect(HOST);
  const created = await host.call("room:create", { ...MATH, visibility: "public" });
  const listed = async () => (await harness.connect({ uid: 11 }).call("lobby:subscribe", {})).rooms;
  const [entry] = await listed();
  assert.deepEqual([entry.subjectName, entry.mode, entry.math], ["", "math", { operations: ["+"], difficulty: "1" }]);
  host.drop();
  assert.equal((await listed()).length, 0);
  const again = harness.connect({ ...HOST, roomCodeHint: created.code });
  assert.equal((await listed()).length, 1);
  const guest = harness.connect(GUEST);
  await guest.call("room:join", { code: created.code, teamName: "Guest" });
  guest.drop();
  assert.equal((await listed()).length, 0);
  harness.elapse(45000);
  assert.equal((await listed()).length, 1);
  assert.equal((await again.call("room:sync", {})).state.players.guest.name, "");
  } finally {
    harness.dispose();
  }
});

test("21: an empty own room gives way to a new one as host_left without asking (S-16)", withServer(async (harness) => {
  const first = await openMatch(harness);
  const tab = harness.connect({ ...HOST, roomCodeHint: "" });
  const created = await tab.call("room:create", MATH);
  assert.equal(created.ok, true, created.error_code);
  assert.deepEqual(closedFor(harness, first.code).map((payload) => payload.code), ["host_left"]);
}));

for (const [label, request] of [["a create with an opponent seated", () => ["room:create", MATH]], ["a join of another room", (code) => ["room:join", { code, teamName: "Host" }]], ["an invitation to another room", (code, token) => ["room:joinByInvite", { token, teamName: "Host" }]]]) {
  test("21: " + label + " asks once and then gives the old seat up (S-16)", withServer(async (harness) => {
    const mine = await openMatch(harness);
    await mine.join();
    const friend = harness.connect({ uid: 11 });
    const theirs = await friend.call("room:create", MATH);
    const { token } = await friend.call("room:invite:create", {});
    const [event, payload] = request(theirs.code, token);
    const tab = harness.connect({ ...HOST, roomCodeHint: "" });
    const asked = await tab.call(event, payload);
    assert.deepEqual([asked.error_code, asked.params], ["already_in_room", { code: mine.code, status: "open" }]);
    assert.equal(closedFor(harness, mine.code).length, 0);
    const done = await tab.call(event, { ...payload, leaveOpenRoom: true });
    assert.equal(done.ok, true, done.error_code);
    assert.deepEqual(closedFor(harness, mine.code).map((entry) => entry.code), ["host_left"]);
  }));
}

test("21: a guest who opens a room of his own frees the seat he sat in (S-16)", withServer(async (harness) => {
  const match = await openMatch(harness);
  await match.join();
  const tab = harness.connect({ ...GUEST, roomCodeHint: "" });
  assert.equal(await codeOf(tab, "room:create", MATH), "already_in_room");
  assert.equal((await tab.call("room:create", { ...MATH, leaveOpenRoom: true })).ok, true);
  assert.deepEqual([match.state().status, match.state().players.guest.name], ["waiting", ""]);
  assert.equal(match.sent("guest", "seat:replaced").length, 1);
}));

test("21: in a running match both are refused, and a refused request gives nothing up (S-16)", withServer(async (harness) => {
  const match = await started(harness);
  const tab = harness.connect({ ...HOST, roomCodeHint: "" });
  const reply = await tab.call("room:create", { ...MATH, leaveOpenRoom: true });
  assert.deepEqual([reply.error_code, reply.params], ["already_in_room", { code: match.code, status: "match" }]);
  assert.equal(await codeOf(tab, "room:join", { code: "000000", teamName: "Host", leaveOpenRoom: true }), "room_not_found");
  assert.equal(match.state().status, "active");
}));

test("21: a join that fails keeps the own room (S-16)", withServer(async (harness) => {
  const mine = await openMatch(harness);
  const tab = harness.connect({ ...HOST, roomCodeHint: "" });
  assert.equal(await codeOf(tab, "room:join", { code: "000000", teamName: "Host", leaveOpenRoom: true }), "room_not_found");
  assert.equal(closedFor(harness, mine.code).length, 0);
}));

test("rule 10: a repeated requestId gives the same room back, also when a guest has joined (S-11)", withServer(async (harness) => {
  const first = harness.connect({ ...HOST, roomCodeHint: "" });
  const created = await first.call("room:create", { ...MATH, requestId: "r-1" });
  await harness.connect(GUEST).call("room:join", { code: created.code, teamName: "Guest" });
  first.drop();
  const second = harness.connect({ ...HOST, roomCodeHint: "" });
  const again = await second.call("room:create", { ...MATH, requestId: "r-1" });
  assert.deepEqual([again.ok, again.code, again.recovered, again.youSide], [true, created.code, true, "host"]);
  assert.equal((await second.call("room:sync", {})).side, "host");
  assert.equal(closedFor(harness, created.code).length, 0);
  assert.equal(await codeOf(second, "room:create", { ...MATH, requestId: "r-2" }), "already_in_room");
}));

test("rule 10: two overlapping creates with one requestId make one room", withServer(async (harness) => {
  const first = harness.connect({ ...HOST, roomCodeHint: "" });
  const second = harness.connect({ ...HOST, roomCodeHint: "" });
  const request = { mode: "subject", subjectId: 3, teamName: "Host", requestId: "r-9" };
  const [one, two] = await Promise.all([first.call("room:create", request), second.call("room:create", request)]);
  assert.deepEqual([one.ok, two.ok, two.code, two.recovered], [true, true, one.code, true]);
}));

test("24: the host alone removes the guest before the start, and that one cannot come back (E-04)", withServer(async (harness) => {
  const match = await openMatch(harness);
  assert.equal(await codeOf(match.clients.host, "room:kick", {}), "guest_left");
  const { token } = await match.clients.host.call("room:invite:create", {});
  await match.join();
  assert.equal(await codeOf(match.clients.guest, "room:kick", {}), "host_only");
  assert.equal(await codeOf(harness.connect({ uid: 11 }), "room:kick", {}), "host_only");
  assert.equal((await match.clients.host.call("room:kick", {})).ok, true);
  assert.deepEqual(closedFor(harness, match.clients.guest.id), [{ code: "kicked" }]);
  assert.deepEqual([match.state().status, match.state().players.guest.name], ["waiting", ""]);
  assert.equal(await codeOf(match.clients.guest, "room:sync", {}), "not_in_room");
  for (const identity of [GUEST, { uid: 9, sid: "phone" }]) {
    const banned = harness.connect({ ...identity, roomCodeHint: "" });
    for (const [event, payload] of [["room:resolve", { code: match.code }], ["room:join", { code: match.code, teamName: "Guest" }], ["room:return", { code: match.code }], ["invite:resolve", { token }], ["room:joinByInvite", { token, teamName: "Guest" }]]) {
      assert.equal(await codeOf(banned, event, payload), "kicked", event);
    }
  }
  const other = harness.connect({ uid: 11 });
  assert.equal((await other.call("room:join", { code: match.code, teamName: "Other" })).ok, true);
  harness.elapse(60000);
  assert.equal(match.state().players.guest.name, "Other");
  await match.clients.host.call("room:start", {});
  assert.equal(await codeOf(match.clients.host, "room:kick", {}), "match_in_progress");
}));

test("25: a reconnect does not reset the limit on answers, and a freed seat leaves no link (S-15)", withServer(async (harness) => {
  const match = await started(harness);
  for (let press = 0; press < 40; press += 1) await match.press("guest", { seq: 99 });
  assert.equal((await match.press("guest", { seq: 99 })).error_code, "rate_limited");
  match.drop("guest");
  match.back("guest");
  assert.equal((await match.press("guest", { seq: 99 })).error_code, "rate_limited");
  assert.notEqual((await match.press("host", { seq: 99 })).error_code, "rate_limited");
}));

test("25: a guest whose held seat ran out may open a room at once (S-15)", withServer(async (harness) => {
  const match = await openMatch(harness);
  await match.join();
  match.drop("guest");
  harness.elapse(45000);
  assert.equal((await harness.connect({ ...GUEST, roomCodeHint: "" }).call("room:create", MATH)).ok, true);
}));

test("names: 2 to 32 characters, never invented and never taken from the account (rule 12, O-88)", withServer(async (harness) => {
  const host = harness.connect({ uid: 7, username: "Account Name" });
  for (const teamName of [undefined, "", "  ", "A", "<>a<>"]) {
    assert.equal(await codeOf(host, "room:create", { ...MATH, teamName }), "name_too_short", String(teamName));
    harness.clock.now += 20000;
  }
  const created = await host.call("room:create", { ...MATH, teamName: "  " + "x".repeat(40) });
  assert.equal(created.state.players.host.name, "x".repeat(32));
  assert.equal(created.state.subject.name, "");
  const guest = harness.connect(GUEST);
  assert.equal(await codeOf(guest, "room:join", { code: created.code }), "name_too_short");
  const { token } = await host.call("room:invite:create", {});
  assert.equal(await codeOf(guest, "room:joinByInvite", { token, teamName: "B" }), "name_too_short");
  assert.equal((await guest.call("room:join", { code: created.code, teamName: "Bo" })).ok, true);
}));

test("rule 13: a missing or wrong time is 180 s, 0 and 60 stay", withServer(async (harness) => {
  for (const [given, expected] of [[undefined, 180], [null, 180], ["", 180], [-5, 180], [61, 180], ["abc", 180], [0, 0], [60, 60], ["300", 300]]) {
    const host = harness.connect({ uid: 100 + Math.floor(harness.clock.now % 1000000) });
    const reply = await host.call("room:create", { ...MATH, timeLimitSec: given });
    assert.equal(reply.state.timeLimitSec, expected, JSON.stringify(given));
    harness.clock.now += 1;
  }
}));

test("28: after 20 refused events in a minute an old page is disconnected (E-02)", withServer(async (harness) => {
  const old = harness.connect({ uid: 11, proto: 0 });
  for (let sent = 0; sent < 20; sent += 1) await old.call("room:sync", {});
  assert.equal(old.connected(), true);
  assert.equal(await codeOf(old, "room:sync", {}), "client_outdated");
  assert.equal(old.connected(), false);
  const eager = harness.connect({ uid: 11, proto: 0 });
  for (let sent = 0; sent < 5; sent += 1) await eager.call("room:create", {});
  assert.equal(await codeOf(eager, "room:create", {}), "rate_limited");
}));

test("25: a seat that ran out leaves no link that would block the way back to another room (S-15)", withServer(async (harness) => {
  const match = await openMatch(harness);
  await match.join();
  match.drop("guest");
  harness.elapse(45000);
  const own = await harness.connect({ uid: 9, sid: "phone" }).call("room:create", MATH);
  const reply = await harness.connect({ ...GUEST, roomCodeHint: "" }).call("room:return", { code: own.code });
  assert.equal(reply.ok, true, reply.error_code);
}));
