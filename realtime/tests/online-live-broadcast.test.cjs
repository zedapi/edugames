"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { answer, pause, startGame, until, win } = require("./support/online-live-run.cjs");

const PIN = "731904";

async function twoPeople(t, options, second = { gid: "first" }) {
  const game = await startGame(t, options);
  await game.usePin(PIN);
  const host = await game.player({ uid: 7 });
  const code = await game.room(host);
  assert.equal(code, PIN);
  const guest = await game.player(second);
  await game.join(guest, code, "Bobur");
  return { game, host, guest, code };
}

function opened(client) {
  return client.settled.then((outcome) => outcome === "connected");
}

async function closedWith(client, reason) {
  await until(() => client.ended, "the subscription to end");
  assert.deepEqual(client.events.at(-1), ["live:closed", { reason }]);
  assert.equal(client.of("live:closed").length, 1);
}

function names(client) {
  return new Set(client.of("room:state").map((state) => state.players.host.name + "/" + state.players.guest.name));
}

async function beats(client) {
  const before = client.of("live:beat").length;
  await pause(1100);
  const more = client.of("live:beat").length - before;
  assert.ok(more >= 3 && more <= 5, more + " beats in 1.1 s");
}

test("a ticket opens one subscription, once", async (t) => {
  const { game, code } = await twoPeople(t);
  const found = await game.found(code);
  const reply = await game.ticket(found);
  assert.equal(reply.status, 200);
  assert.deepEqual(Object.keys(reply.body), ["ticket", "ttl_ms"]);
  assert.match(reply.body.ticket, /^[A-Za-z0-9_-]{43}$/);
  assert.equal(reply.body.ttl_ms, 30000);

  const { ticket } = reply.body;
  for (const auth of [undefined, {}, { ticket: "" }, { ticket: null }, { ticket: [ticket] }, { ticket: "a".repeat(43) }, { ticket: ticket + " " }]) {
    assert.equal(await game.open("/live-broadcast", auth).settled, "unauthorized", JSON.stringify(auth));
  }
  const both = [game.open("/live-broadcast", { ticket }), game.open("/live-broadcast", { ticket })];
  assert.deepEqual((await Promise.all(both.map(opened))).sort(), [false, true]);
  const live = both.find((client) => client.connected);
  assert.equal(await opened(game.open("/live-broadcast", { ticket })), false);
  await until(() => live.events.length > 0, "the first state");
  assert.equal(live.events[0][0], "room:state");
  assert.equal(game.log.includes(ticket), false);
});

test("a ticket is dead after thirty seconds", async (t) => {
  const { game, code } = await twoPeople(t);
  const late = (await game.ticket(await game.found(code))).body.ticket;
  await game.advance(30000);
  assert.equal(await game.open("/live-broadcast", { ticket: late }).settled, "unauthorized");

  const early = (await game.ticket(await game.found(code))).body.ticket;
  await game.advance(29000);
  assert.equal(await opened(game.open("/live-broadcast", { ticket: early })), true);
});

test("a new ticket ends the old subscription and the old ticket", async (t) => {
  const { game, code } = await twoPeople(t);
  const other = await game.player({ uid: 8, session: 2 });
  const second = await game.room(other, { teamName: "Aziz", opponentType: "bot", bot: { name: "Robot" } });
  const first = await game.onAir(code, { choice: 1 });

  const unused = (await game.ticket(await game.found(second), { choice: 2 })).body.ticket;
  await closedWith(first, "replaced");
  const next = await game.onAir(second, { choice: 2 });
  assert.equal(await game.open("/live-broadcast", { ticket: unused }).settled, "unauthorized");
  assert.deepEqual(names(first), new Set(["Laylo/Bobur"]));
  assert.deepEqual(names(next), new Set(["Aziz/Robot"]));
});

test("an older choice of the same broadcast is stale, also after the newer one was refused or ended", async (t) => {
  const { game, code } = await twoPeople(t);
  const found = await game.found(code);
  const stale = async (order) => {
    const reply = await game.ticket(found, order);
    assert.deepEqual([reply.status, reply.signed, reply.body], [409, true, { error: "stale" }]);
  };
  const live = await game.onAir(code, { choice: 5 });
  await stale({ choice: 4 });
  assert.equal(live.connected, true);

  assert.equal((await game.ticket({ ...found, people: "0".repeat(32) }, { choice: 6 })).body.error, "people_changed");
  await stale({ choice: 5 });
  assert.equal((await game.ticket(found, { choice: 6 })).status, 200);
  await game.call("revoke", { session_id: 1 });
  await stale({ choice: 5 });
  assert.equal((await game.ticket(found, { session_id: 2, choice: 1 })).status, 200);
});

test("revoking ends the subscription and an unused ticket of that broadcast only", async (t) => {
  const { game, code } = await twoPeople(t);
  const live = await game.onAir(code);
  assert.deepEqual((await game.call("revoke", { session_id: 2 })).body, { ok: true });
  const heard = live.of("live:beat").length;
  await until(() => live.ended || live.of("live:beat").length > heard, "a beat after the call");
  assert.equal(live.connected, true);
  assert.deepEqual((await game.call("revoke", { session_id: 1 })).body, { ok: true });
  await closedWith(live, "revoked");

  const { ticket } = (await game.ticket(await game.found(code), { choice: 2 })).body;
  await game.call("revoke", { session_id: 1 });
  assert.equal(await game.open("/live-broadcast", { ticket }).settled, "unauthorized");
});

test("a room without a second person gets no ticket", async (t) => {
  const game = await startGame(t);
  const code = await game.room(await game.player({ uid: 7 }));
  const found = await game.found(code);
  assert.equal((await game.ticket(found)).status, 400);
  const guessed = await game.ticket({ ...found, people: "0".repeat(32) });
  assert.deepEqual([guessed.status, guessed.body], [409, { error: "people_changed" }]);
});

test("another person in the seat is never shown, also under the same name", async (t) => {
  const { game, guest, code } = await twoPeople(t);
  const found = await game.found(code);
  const live = await game.onAir(code);
  await guest.ask("room:leave");
  await closedWith(live, "people_changed");

  const stranger = await game.player({ gid: "second" });
  await game.join(stranger, code, "Bobur");
  const refused = await game.ticket(found);
  assert.deepEqual([refused.status, refused.body], [409, { error: "people_changed" }]);
  await stranger.ask("room:leave");
  await game.join(await game.player({ gid: "third" }), code, "Yomon ism");
  assert.equal((await game.ticket(found)).body.error, "people_changed");
  assert.deepEqual(names(live), new Set(["Laylo/Bobur"]));
  assert.equal(live.frames.join("").includes("Yomon ism"), false);
});

test("a changed name ends the subscription before the name is sent", async (t) => {
  const { game, guest, code } = await twoPeople(t, {}, { uid: 9, session: 1 });
  const live = await game.onAir(code);
  guest.disconnect();
  await until(() => live.last("room:state").players.guest.connected === false, "the guest to be away");
  assert.equal(live.connected, true);

  await game.join(await game.player({ uid: 9, session: 1 }), code, "Yangi ism");
  await closedWith(live, "people_changed");
  assert.equal(live.frames.join("").includes("Yangi ism"), false);
  const renamed = await game.onAir(code, { choice: 2 });
  assert.deepEqual(names(renamed), new Set(["Laylo/Yangi ism"]));
});

test("the same person coming back under the same name keeps the confirmation", async (t) => {
  const { game, guest, code } = await twoPeople(t);
  const found = await game.found(code);
  const live = await game.onAir(code);
  guest.disconnect();
  await until(() => live.last("room:state").players.guest.connected === false, "the guest to be away");
  const again = await game.player({ gid: "first" }, code);
  await until(() => live.last("room:state").players.guest.connected === true, "the guest to be back");
  assert.equal(live.connected, true);

  await again.ask("room:leave");
  await closedWith(live, "people_changed");
  await game.join(again, code, "Bobur");
  assert.equal((await game.ticket(found)).status, 200);
});

test("a new room with the same code is another room", async (t) => {
  const { game, host, guest, code } = await twoPeople(t);
  const found = await game.found(code);
  const live = await game.onAir(code);
  await host.ask("room:leave");
  await closedWith(live, "room_gone");

  await game.usePin(PIN);
  assert.equal(await game.room(host), code);
  await game.join(await game.player({ gid: "first" }), code, "Bobur");
  const refused = await game.ticket(found);
  assert.deepEqual([refused.status, refused.body], [404, { error: "room_gone" }]);
  const now = await game.found(code);
  assert.notEqual(now.room, found.room);
  assert.notEqual(now.people, found.people);
  assert.equal(guest.connected, true);
});

test("a ticket of a closed room does not open the next room of the same code", async (t) => {
  const { game, host, code } = await twoPeople(t);
  const { ticket } = (await game.ticket(await game.found(code))).body;
  await host.ask("room:leave");
  await game.usePin(PIN);
  await game.room(host);
  await game.join(await game.player({ gid: "first" }), code, "Bobur");
  assert.equal(await game.open("/live-broadcast", { ticket }).settled, "unauthorized");
});

test("people who changed between ticket and opening are not shown", async (t) => {
  const { game, guest, code } = await twoPeople(t);
  const { ticket } = (await game.ticket(await game.found(code))).body;
  await guest.ask("room:leave");
  await game.join(await game.player({ gid: "second" }), code, "Yomon ism");
  const live = game.open("/live-broadcast", { ticket });
  assert.equal(await opened(live), true);
  await closedWith(live, "people_changed");
  assert.equal(live.events.length, 1);
});

test("a whole match with loss of a player, end and rematch reaches the broadcast without the code of the room", async (t) => {
  const { game, host, guest, code } = await twoPeople(t);
  await guest.ask("room:join", { code, teamName: "Bobur", ready: false });
  const live = await game.onAir(code);
  assert.equal(live.last("room:state").status, "waiting");
  await beats(live);
  await guest.ask("room:join", { code, teamName: "Bobur", ready: true });
  await until(() => live.last("room:state").status === "ready", "the ready state");
  await beats(live);

  await host.ask("room:start");
  await answer(host, true);
  await answer(guest, false);
  await beats(live);
  assert.equal(live.last("room:state").status, "active");
  assert.ok(live.of("game:tick").length >= 1);
  assert.deepEqual(live.of("game:question:spectator").slice(0, 2).map((question) => question.side), ["host", "guest"]);
  const [right, wrong] = live.of("game:answer:spectator");
  assert.deepEqual([right.side, right.isCorrect, right.correctIndex, right.selectedIndex], ["host", true, -1, -1]);
  assert.deepEqual([wrong.side, wrong.isCorrect, wrong.correctIndex, wrong.selectedIndex], ["guest", false, -1, -1]);

  host.disconnect();
  await until(() => live.last("room:state").status === "paused", "the pause");
  await beats(live);
  const back = await game.player({ uid: 7 }, code);
  await until(() => back.last("room:state"), "the host to be back");

  await win(back);
  await until(() => live.of("game:ended").length === 1, "the end");
  assert.equal(live.last("game:ended").winner, "host");
  assert.equal(live.last("room:state").status, "finished");
  await beats(live);

  assert.equal((await back.ask("room:rematch:offer")).ok, true);
  assert.equal((await guest.ask("room:rematch:accept")).ok, true);
  await until(() => live.last("room:state").status === "active", "the rematch");
  await win(back);
  await until(() => live.of("game:ended").length === 2, "the second end");
  assert.equal(live.connected, true);

  const received = live.frames.join("\n").replace(/\d{13}/g, "");
  assert.ok(live.frames.length > 60);
  assert.equal(received.includes(code), false);
  assert.equal(/matchId|mistakes/.test(live.frames.join("")), false);
  const played = live.of("room:state").find((state) => state.phase === "play");
  assert.deepEqual([played.stepsToWin, played.lead, typeof played.serverNow], [6, 0, "number"]);
  assert.deepEqual(new Set(live.events.map((event) => event[0])), new Set([
    "room:state",
    "live:beat",
    "game:question:spectator",
    "game:answer:spectator",
    "game:tick",
    "game:ended",
  ]));
  for (const state of live.of("room:state")) {
    for (const field of ["code", "visibility", "voiceAllowed", "waitTimeoutSec", "waitDeadlineAt", "waitRemainingSec", "spectatorCount"]) {
      assert.equal(field in state, false, field);
    }
    assert.deepEqual(Object.keys(state.subject), ["name"]);
  }
  assert.ok(host.frames.join("").includes(code));
});

test("after the end the picture stays as it was until the room is gone or a new match starts", async (t) => {
  const { game, host, guest, code } = await twoPeople(t);
  const live = await game.onAir(code);
  await host.ask("room:start");
  await win(host);
  await until(() => live.of("game:ended").length === 1, "the end");
  const states = live.of("room:state").length;
  await guest.ask("room:leave");
  await until(() => host.last("room:state").players.guest.connected === false, "the guest to leave");
  await beats(live);
  assert.equal(live.of("room:state").length, states);
  assert.equal(live.last("room:state").players.guest.connected, true);
  assert.equal(live.connected, true);
});

test("a finished room still opens, and shows the result first", async (t) => {
  const { game, host, code } = await twoPeople(t);
  await host.ask("room:start");
  await win(host);
  const live = await game.onAir(code);
  assert.deepEqual([live.last("room:state").status, live.last("room:state").winner], ["finished", "host"]);
  assert.equal(live.last("room:state").spectatorQuestions.host.correctIndex >= 0, true);
  await until(() => live.of("live:beat").length > 0, "a beat");
});

test("what another room does never reaches the broadcast", async (t) => {
  const { game, code } = await twoPeople(t);
  const live = await game.onAir(code);
  const count = () => live.events.filter((event) => event[0] !== "live:beat").length;
  const before = count();
  const other = await game.player({ uid: 8, session: 2 });
  await game.room(other, { teamName: "Aziz", opponentType: "bot", bot: { name: "Robot" } });
  await other.ask("room:start");
  await win(other);
  await other.ask("room:leave");
  assert.equal(count(), before);
  assert.equal(live.frames.join("").includes("Aziz"), false);
});

test("the broadcast can send what it likes and is not counted, and its loss frees the place", async (t) => {
  const { game, host, code } = await twoPeople(t);
  const live = await game.onAir(code);
  let answered = false;
  for (const name of ["error", "room:leave", "room:close", "room:start", "room:join", "session:refresh", "live:closed", "message"]) {
    live.emit(name, { code, token: "x" }, () => (answered = true));
  }
  live.emit("error");
  live.volatile.emit("game:answer", { seq: 1, optionIndex: 0 });
  await until(() => live.of("live:beat").length > 1, "beats after the events");
  assert.equal(answered, false);
  assert.equal(live.connected, true);
  await host.ask("room:sync");
  assert.equal(host.last("room:state").spectatorCount, 0);
  assert.equal(host.last("room:state").status, "ready");

  live.disconnect();
  await until(() => game.log.includes("reason=lost"), "the loss to be noticed");
  const again = await game.onAir(code);
  assert.equal(again.connected, true);
  assert.equal(game.exited, null);
});

test("SEC-15: both players are told of every viewer who comes and goes, and the broadcast is none of them", async (t) => {
  const { game, host, guest, code } = await twoPeople(t);
  const told = (client) => client.last("room:state").spectatorCount;
  const both = (count, label) => until(() => told(host) === count && told(guest) === count, label);
  await host.ask("room:start");
  const live = await game.onAir(code);
  const seen = host.of("room:state").length;
  await answer(host, true);
  await until(() => host.of("room:state").length > seen, "a state after the broadcast came");
  assert.deepEqual([told(host), told(guest)], [0, 0]);

  const { token } = await host.ask("room:watch:create");
  const viewers = [await game.player({ gid: "viewer-1" }), await game.player({ gid: "viewer-2" })];
  for (const [index, viewer] of viewers.entries()) {
    assert.equal((await viewer.ask("room:watch:join", { token })).ok, true);
    await both(index + 1, "viewer " + (index + 1));
  }
  await viewers[0].ask("room:leave");
  await both(1, "one viewer left");
  viewers[1].disconnect();
  await both(0, "the last viewer gone");
  assert.equal(live.connected, true);
  assert.equal(live.of("room:state").some((state) => "spectatorCount" in state), false);
});

test("the test server reaches its own stand-in and nothing else", async (t) => {
  const { game } = await twoPeople(t);
  const seen = await game.seen();
  assert.ok(seen.outbound.length >= 1);
  assert.equal(new Set(seen.outbound).size, 1);
  assert.deepEqual(seen.refused, []);
  assert.equal(seen.drivers, 0);
});
