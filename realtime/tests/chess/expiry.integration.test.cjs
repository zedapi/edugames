"use strict";

const assert = require("node:assert/strict");
const { test } = require("./support/gate.cjs");
const { inProcess, mintToken, user, until } = require("./support/harness.cjs");

function clockAt() {
  const clock = { offsetMs: 0 };
  clock.now = () => Date.now() + clock.offsetMs;
  return clock;
}

test("a socket whose token ran out is told and disconnected, a refreshed one stays", async (t) => {
  const clock = clockAt();
  const ctx = await inProcess(t, { now: clock.now });
  const expiring = await ctx.connect(1);
  const refreshed = await ctx.connect(2);

  const nowSec = Math.floor(Date.now() / 1000);
  const next = mintToken(user(2), { now: nowSec + 50, ttl: 300 });
  assert.deepEqual(await refreshed.call("session:refresh", { token: next }), { ok: true, data: {} });
  assert.deepEqual(await refreshed.call("session:refresh", { token: mintToken(user(1), { now: nowSec + 50 }) }), { ok: false, code: "unauthorized" });
  assert.deepEqual(await refreshed.call("session:refresh", { token: mintToken(user(2), { now: nowSec + 50, sid: "other-session" }) }), { ok: false, code: "unauthorized" });
  assert.deepEqual(await refreshed.call("session:refresh", { token: "garbage" }), { ok: false, code: "unauthorized" });

  clock.offsetMs = 320000;
  await until(() => expiring.events.some((entry) => entry.event === "session:expired"), 4000, "session:expired");
  await until(() => !expiring.socket.connected, 3000, "disconnect");
  assert.equal(refreshed.socket.connected, true);
  assert.equal((await refreshed.call("lobby:enter", { visible: true })).ok, true);
});

test("after the token ran out an event is refused, by the ack or by the disconnect", async (t) => {
  const clock = clockAt();
  const ctx = await inProcess(t, { now: clock.now });
  const client = await ctx.connect(1);
  assert.equal((await client.call("lobby:enter", { visible: true })).ok, true);

  clock.offsetMs = 301000;
  const outcome = await Promise.race([
    client.call("lobby:enter", { visible: true }).then((answer) => answer),
    until(() => !client.socket.connected, 4000, "disconnect").then(() => "disconnected"),
  ]);
  assert.equal(outcome === "disconnected" || (outcome.ok === false && outcome.code === "unauthorized"), true);
  await until(() => client.events.some((entry) => entry.event === "session:expired"), 4000, "session:expired");
  assert.equal(client.socket.connected, false);
});
