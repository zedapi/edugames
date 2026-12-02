"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { loadGameServer, waitingRoom } = require("./support/game-server-harness.cjs");
const { roomOpponentType } = require("../lib/room-funnel.cjs");

function roomFixture(options = {}) {
  return {
    guestJoinedAt: options.guestJoinedAt || 0,
    bot: options.bot || null,
    players: {
      host: { side: "host" },
      guest: { side: "guest" },
    },
  };
}

async function startedByCode(harness) {
  const { host, code } = await waitingRoom(harness);
  const guest = harness.connect({ uid: 9 });
  const joined = await guest.call("room:join", { code: code, teamName: "Guest" });
  assert.equal(joined.ok, true, joined.error);
  await harness.settle();
  const started = await host.call("room:start", {});
  assert.equal(started.ok, true, started.error);
  await harness.settle();

  return harness.lastRoomUpsert();
}

async function startedByInvite(harness) {
  const { host } = await waitingRoom(harness);
  const invite = await host.call("room:invite:create", {});
  assert.equal(invite.ok, true, invite.error);
  const guest = harness.connect({ uid: 11 });
  const joined = await guest.call("room:joinByInvite", {
    token: invite.token,
    teamName: "Guest",
  });
  assert.equal(joined.ok, true, joined.error);
  await harness.settle();
  const started = await host.call("room:start", {});
  assert.equal(started.ok, true, started.error);
  await harness.settle();

  return harness.lastRoomUpsert();
}

async function startedAgainstBot(harness) {
  const { host } = await waitingRoom(harness, { opponentType: "bot" });
  await harness.settle();
  const started = await host.call("room:start", {});
  assert.equal(started.ok, true, started.error);
  await harness.settle();

  return harness.lastRoomUpsert();
}

function withServer(body) {
  return async () => {
    const harness = loadGameServer();
    try {
      await body(harness);
    } finally {
      harness.dispose();
    }
  };
}

test(
  "a guest who joins by room code and starts is stored with its join moment",
  withServer(async (harness) => {
    const room = await startedByCode(harness);

    assert.equal(room.status, "active");
    assert.equal(room.opponent_type, "human");
    assert.notEqual(room.joined_at, null);
    assert.notEqual(room.started_at, null);
  }),
);

test(
  "a guest who joins by the invite link and starts is stored with its join moment",
  withServer(async (harness) => {
    const room = await startedByInvite(harness);

    assert.equal(room.status, "active");
    assert.equal(room.opponent_type, "human");
    assert.notEqual(room.joined_at, null);
    assert.notEqual(room.started_at, null);
  }),
);

// 108 of 195 started production rooms carry no joined_at. The bot seat is filled at
// creation and nobody ever joins, so the absence is the truth and the row has to say
// which kind of room it was, or the join stage reads as a lost write.
test(
  "a practice room against the bot starts with no join moment and is marked as one",
  withServer(async (harness) => {
    const room = await startedAgainstBot(harness);

    assert.equal(room.status, "active");
    assert.equal(room.opponent_type, "bot");
    assert.equal(room.joined_at, null);
  }),
);

test(
  "every path that reaches started names its opponent, and only a human one carries a join moment",
  withServer(async (harness) => {
    const paths = [
      ["room code", startedByCode, "human"],
      ["invite link", startedByInvite, "human"],
      ["bot", startedAgainstBot, "bot"],
    ];

    for (const [name, start, expected] of paths) {
      const room = await start(harness);

      assert.equal(room.status, "active", name);
      assert.equal(room.opponent_type, expected, name);
      assert.equal(room.joined_at === null, expected === "bot", name);
    }
  }),
);

// The 449 production rooms that closed with nobody joining are the population this
// has to keep readable: an empty seat must leave the column empty.
test(
  "a room closed with nobody joining carries no join moment",
  withServer(async (harness) => {
    const { host } = await waitingRoom(harness);
    const closed = await host.call("room:leave", {});
    assert.equal(closed.ok, true, closed.error);
    await harness.settle();

    const room = harness.lastRoomUpsert();

    assert.equal(room.joined_at, null);
    assert.equal(room.opponent_type, "human");
  }),
);

test("a room whose guest seat holds a bot is a practice room, however it is inspected", () => {
  assert.equal(roomOpponentType(roomFixture()), "human");
  assert.equal(roomOpponentType(roomFixture({ bot: { difficulty: "2" } })), "bot");
});

test(
  "the startup probe names the opponent type column, so a room row cannot be lost to a missing migration",
  withServer(async (harness) => {
    await harness.settle();

    assert.ok(
      harness.probeColumns("online_game_rooms").includes("opponent_type"),
      "the online_game_rooms probe does not name opponent_type",
    );
  }),
);
