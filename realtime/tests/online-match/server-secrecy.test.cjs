"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { started, withServer } = require("./room.cjs");

test("29: no right answer reaches a viewer or the opponent before the end, mistakes only their owner (E-04)", withServer(async (harness) => {
  const match = await started(harness, { set: true, timeLimitSec: 600 });
  const link = await match.clients.host.call("room:watch:create", {});
  const viewer = harness.connect({ uid: 11 });
  assert.equal((await viewer.call("room:watch:join", { token: link.token })).ok, true);
  await match.turn("host", false);
  await match.turn("guest", true);
  await match.turn("guest", false);

  const during = harness.emitted.filter((entry) => entry.event !== "game:question" && entry.event !== "game:answer:self");
  for (const entry of during) {
    const wire = JSON.stringify(entry.payload);
    assert.equal(/"correctIndex":\d|"selectedIndex":\d|"mistakes"/.test(wire), false, entry.event + " " + wire);
  }

  assert.equal((await match.clients.guest.call("room:leave", {})).ok, true);
  const endings = harness.emitted.filter((entry) => entry.event === "game:ended");
  assert.equal(endings.length, 2);
  const [forRoom, forHost] = endings;
  assert.equal(forRoom.to, match.code);
  assert.deepEqual(forRoom.except, [match.clients.host.id]);
  assert.equal("mistakes" in forRoom.payload, false);
  assert.equal(forHost.to, match.clients.host.id);
  assert.deepEqual([forHost.payload.reason, forHost.payload.forfeitSide, forHost.payload.matchId], ["forfeit", "guest", match.state().matchId]);
  assert.equal(forHost.payload.mistakes.length, 1);
  const [mistake] = forHost.payload.mistakes;
  assert.deepEqual(Object.keys(mistake), ["question", "imageUrl", "chosen", "right"]);
  assert.match(mistake.right, /^right-/);
  assert.match(mistake.chosen, /^wrong-/);
}));

test("29: each player gets game:ended once, with its own last ten mistakes", withServer(async (harness) => {
  const match = await started(harness, { timeLimitSec: 600 });
  for (let turn = 0; turn < 12; turn += 1) await match.turn("guest", false);
  await match.turn("host", false);
  assert.equal((await match.clients.host.call("room:leave", {})).ok, true);
  assert.equal(match.sent("guest", "game:ended").length, 1);
  assert.equal(match.sent("guest", "game:ended")[0].mistakes.length, 10);
}));
