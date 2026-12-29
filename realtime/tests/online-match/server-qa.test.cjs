"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { loadGameServer } = require("../support/game-server-harness.cjs");

const PUBLIC = { mode: "math", visibility: "public", teamName: "Host", timeLimitSec: 60, math: { operations: ["+"], difficulty: "1" } };

async function withLobby(options, body) {
  const harness = loadGameServer({
    env: { GAME_ONLINE_PUBLIC_ROOMS_ENABLED: "true", GAME_ONLINE_PUBLIC_LOBBY_MAX: "1", ...options.env },
    db: options.db,
  });
  try {
    await body(harness);
  } finally {
    harness.dispose();
  }
}

test("QA-06: a public room made private by a full list says so, a repeated create too", () =>
  withLobby({}, async (harness) => {
    const first = await harness.connect({ uid: 7 }).call("room:create", PUBLIC);
    assert.deepEqual([first.visibility, "visibilityChanged" in first], ["public", false]);
    const second = harness.connect({ uid: 8 });
    const reply = await second.call("room:create", { ...PUBLIC, requestId: "r" });
    assert.deepEqual([reply.ok, reply.visibility, reply.visibilityChanged], [true, "private", true]);
    const again = await second.call("room:create", { ...PUBLIC, requestId: "r" });
    assert.deepEqual([again.recovered, again.visibilityChanged], [true, true]);
    const wished = await harness.connect({ uid: 9 }).call("room:create", { ...PUBLIC, visibility: "private" });
    assert.equal("visibilityChanged" in wished, false);
  }));

test("QA-06: a list that fills while the room is being made says so too", async () => {
  const held = [];
  const db = (sql) => (sql.startsWith("SELECT 1 FROM online_game_rooms ") ? new Promise((resolve) => held.push(resolve)) : undefined);
  await withLobby({ db }, async (harness) => {
    const replies = [7, 8].map((uid) => harness.connect({ uid }).call("room:create", PUBLIC));
    await harness.settle();
    assert.equal(held.length, 2);
    held.forEach((resolve) => resolve([[]]));
    const [first, second] = await Promise.all(replies);
    assert.deepEqual([first.visibility, "visibilityChanged" in first], ["public", false]);
    assert.deepEqual([second.visibility, second.visibilityChanged], ["private", true]);
  });
});
