"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { startGame, until, bank } = require("../support/online-live-run.cjs");
const { finished, withHarness } = require("./server-finished.cjs");
const { openMatch, started } = require("./room.cjs");

test("18: at SIGTERM a websocket and a polling page both hear server_restart before the server ends (S-09)", async (t) => {
  const game = await startGame(t, { sets: { 3: bank(8) } });
  const host = await game.player({ uid: 7 });
  const code = await game.room(host);
  const guest = await game.player({ gid: "first" }, undefined, ["polling"]);
  await game.join(guest, code, "Bobur");
  const { pingInterval, pingTimeout } = await (
    await fetch("http://127.0.0.1:" + game.port + "/socket.io/?EIO=4&transport=polling", {
      headers: { origin: host.io.opts.extraHeaders.origin },
    })
  ).text().then((text) => JSON.parse(text.slice(1)));
  assert.deepEqual([pingInterval, pingTimeout], [10000, 8000]);
  game.stopping = true;
  game.child.kill("SIGTERM");
  await until(() => host.ended && guest.ended && game.exited !== null, "both pages to be told and the server to end");
  for (const client of [host, guest]) assert.deepEqual(client.of("room:closed"), [{ code: "server_restart", redirectToMain: true }]);
  assert.equal(game.exited, 0);
});

test("the heartbeat is taken from the environment (S-03)", async (t) => {
  const game = await startGame(t, { env: { GAME_ONLINE_PING_INTERVAL_MS: "6000", GAME_ONLINE_PING_TIMEOUT_MS: "4500" } });
  const player = await game.player({ uid: 7 });
  assert.deepEqual([player.io.engine._pingInterval, player.io.engine._pingTimeout], [6000, 4500]);
});

test("room:closed carries a code and no sentence or address (E-07, E-04)", () =>
  withHarness({}, async (harness) => {
    const closed = (code) => harness.emitted.filter((entry) => entry.to === code && entry.event === "room:closed").map((entry) => entry.payload);
    const left = await openMatch(harness);
    await left.clients.host.call("room:leave", {});
    assert.deepEqual(closed(left.code), [{ code: "host_left" }]);
    const waited = await openMatch(harness);
    harness.elapse(900000);
    assert.deepEqual(closed(waited.code), [{ code: "wait_timeout", redirectToMain: true, waitTimeoutSec: 900 }]);
  }));

for (const [status, open] of [["waiting", openMatch], ["active", started]]) {
  test("REG-09: at SIGTERM a room that is " + status + " is told, a finished one keeps its result", () =>
    withHarness({}, async (harness) => {
      const over = await finished(harness);
      const other = await open(harness);
      assert.deepEqual([over, other].map((match) => match.state().status), ["finished", status]);
      harness.raise("SIGTERM");
      assert.deepEqual(
        [over, other].map((match) => match.toRoom("room:closed")),
        [[], [{ code: "server_restart", redirectToMain: true }]],
      );
    }));
}
