"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { loadGameServer } = require("./support/game-server-harness.cjs");

const GRACE_SEC = 45;
const otherSide = { host: "guest", guest: "host" };

const identities = {
  host: { uid: 7, sid: "host-session" },
  guest: { uid: 9, sid: "guest-session" },
};

async function startedMatch(harness, opponentType = "human") {
  const clients = { host: harness.connect(identities.host) };
  const created = await clients.host.call("room:create", {
    mode: "math",
    visibility: "private",
    teamName: "Host",
    timeLimitSec: 0,
    math: { operations: ["+"], difficulty: "1" },
    opponentType,
    bot: opponentType === "bot" ? { difficulty: "2" } : undefined,
  });
  assert.equal(created.ok, true);
  if (opponentType === "human") {
    clients.guest = harness.connect(identities.guest);
    assert.equal((await clients.guest.call("room:join", { code: created.code, teamName: "Guest" })).ok, true);
  }
  assert.equal((await clients.host.call("room:start", {})).ok, true);
  await harness.settle();

  const sentToRoom = (event) =>
    harness.emitted.filter((entry) => entry.to === created.code && entry.event === event).map((entry) => entry.payload);

  return {
    code: created.code,
    drop: (side) => clients[side].drop(),
    back: (side) => { clients[side] = harness.connect({ ...identities[side], roomCodeHint: created.code }); },
    call: (side, event) => clients[side].call(event, {}),
    idOf: (side) => clients[side].id,
    state: () => sentToRoom("room:state").at(-1),
    endings: () => sentToRoom("game:ended"),
    pass(seconds) {
      for (let second = 0; second < seconds; second += 1) {
        harness.advance(1000);
        harness.runDueTimeouts();
        harness.tick(1000);
      }
    },
  };
}

async function withMatch(run, opponentType) {
  const harness = loadGameServer();
  try {
    await run(await startedMatch(harness, opponentType), harness);
  } finally {
    harness.dispose();
  }
}

const savedResults = (harness) => harness.writes.filter((entry) => entry.sql.startsWith("INSERT INTO online_game_results "));

function assertUndecided(match) {
  assert.equal(match.state().status, "paused");
  assert.equal(match.endings().length, 0);
}

function assertWonBy(match, side, reason = "disconnect") {
  const state = match.state();
  assert.equal(state.status, "finished");
  assert.equal(state.finishReason, reason);
  assert.equal(state.winner, side);
  assert.deepEqual(match.endings().map((ending) => [ending.reason, ending.winner]), [[reason, side]]);
}

function assertUnfinished(match) {
  const state = match.state();
  assert.equal(state.status, "finished");
  assert.equal(state.finishReason, "unfinished");
  assert.equal(state.winner, "");
  assert.deepEqual(match.endings().map((ending) => [ending.reason, ending.winner]), [["unfinished", ""]]);
}

async function spendPause(match, side, seconds) {
  let left = seconds;
  while (left > 0) {
    const part = Math.min(left, GRACE_SEC - 5);
    match.drop(side);
    match.pass(part);
    match.back(side);
    assert.equal((await match.call("host", "room:resume")).ok, true);
    left -= part;
  }
}

for (const first of ["host", "guest"]) {
  const second = otherSide[first];

  test("a match both players left, " + first + " first, closes unfinished when the later grace time ends", () =>
    withMatch(async (match, harness) => {
      match.drop(first);
      match.pass(15);
      match.drop(second);
      match.pass(29);
      assertUndecided(match);
      match.pass(1);
      assertUndecided(match);
      match.pass(14);
      assertUndecided(match);
      match.pass(1);
      assertUnfinished(match);

      await harness.settle();
      assert.equal(savedResults(harness).length, 0);
      const room = harness.lastRoomUpsert();
      assert.equal(room.status, "finished");
      assert.equal(room.finish_reason, "unfinished");
      assert.equal(room.winner, null);
      assert.equal(room.matches_played, 0);
    }));

  test(second + " wins on returning inside its own grace time after " + first + " ran out of it", () =>
    withMatch(async (match, harness) => {
      match.drop(first);
      match.pass(15);
      match.drop(second);
      match.pass(44);
      assertUndecided(match);
      match.back(second);
      assertWonBy(match, second);

      await harness.settle();
      assert.equal(savedResults(harness).length, 1);
      assert.equal(harness.lastRoomUpsert().winner, second);
    }));

  test(second + " loses when its own grace time ends after " + first + " returned in time", () =>
    withMatch(async (match) => {
      match.drop(first);
      match.pass(15);
      match.drop(second);
      match.pass(29);
      match.back(first);
      match.pass(15);
      assertUndecided(match);
      match.pass(1);
      assertWonBy(match, first);
    }));

  test(first + " loses when its own grace time ends after " + second + ", who left later, returned in time", () =>
    withMatch(async (match) => {
      match.drop(first);
      match.pass(15);
      match.drop(second);
      match.pass(10);
      match.back(second);
      match.pass(19);
      assertUndecided(match);
      match.pass(1);
      assertWonBy(match, second);
    }));

  test(first + " returning after its own grace time wins when " + second + " does not return", () =>
    withMatch(async (match, harness) => {
      match.drop(first);
      match.pass(15);
      match.drop(second);
      match.pass(35);
      match.back(first);
      assertUndecided(match);
      match.pass(9);
      assertUndecided(match);
      match.pass(1);
      assertWonBy(match, first);

      await harness.settle();
      assert.equal(savedResults(harness).length, 1);
      assert.equal(harness.lastRoomUpsert().winner, first);
    }));

  test(first + " returning late and dropping again leaves the match unfinished when " + second + " does not return", () =>
    withMatch(async (match) => {
      match.drop(first);
      match.pass(15);
      match.drop(second);
      match.pass(35);
      match.back(first);
      match.pass(5);
      match.drop(first);
      match.pass(4);
      assertUndecided(match);
      match.pass(1);
      assertUnfinished(match);
    }));

  test(second + " returning in time still wins when " + first + " came back too late", () =>
    withMatch(async (match) => {
      match.drop(first);
      match.pass(15);
      match.drop(second);
      match.pass(35);
      match.back(first);
      match.pass(5);
      assertUndecided(match);
      match.back(second);
      assertWonBy(match, second);
    }));

  test(first + " leaving by the button loses while " + second + " is disconnected", () =>
    withMatch(async (match, harness) => {
      match.drop(second);
      match.pass(10);
      assert.equal((await match.call(first, "room:leave")).ok, true);
      assertWonBy(match, second, "forfeit");
      match.pass(60);
      assertWonBy(match, second, "forfeit");
      await harness.settle();
      assert.equal(savedResults(harness).length, 1);
    }));

  test(first + " leaving by the button after a late return loses while " + second + " is disconnected", () =>
    withMatch(async (match) => {
      match.drop(first);
      match.pass(15);
      match.drop(second);
      match.pass(35);
      match.back(first);
      assert.equal((await match.call(first, "room:leave")).ok, true);
      assertWonBy(match, second, "forfeit");
    }));

  test(first + " returning to a match closed as unfinished is shown that it has no winner", () =>
    withMatch(async (match) => {
      match.drop(first);
      match.drop(second);
      match.pass(46);
      assertUnfinished(match);
      match.back(first);
      const reply = await match.call(first, "room:sync");
      assert.equal(reply.ok, true);
      assert.equal(reply.state.status, "finished");
      assert.equal(reply.state.finishReason, "unfinished");
      assert.equal(reply.state.winner, "");
    }));
}

test("two players who drop at the same moment close the match as unfinished", () =>
  withMatch(async (match) => {
    match.drop("host");
    match.drop("guest");
    match.pass(44);
    assertUndecided(match);
    match.pass(1);
    assertUnfinished(match);
  }));

test("a spent pause budget waits for an absent opponent who is still inside the grace time", () =>
  withMatch(async (match) => {
    await spendPause(match, "guest", 100);
    match.drop("guest");
    match.pass(10);
    match.drop("host");
    match.pass(25);
    assertUndecided(match);
    match.pass(10);
    match.back("host");
    assertWonBy(match, "host");
  }));

test("a spent pause budget closes the match as unfinished when the opponent does not return either", () =>
  withMatch(async (match) => {
    await spendPause(match, "guest", 100);
    match.drop("guest");
    match.pass(10);
    match.drop("host");
    match.pass(44);
    assertUndecided(match);
    match.pass(1);
    assertUnfinished(match);
  }));

test("a pause budget that ends last closes the match as unfinished without waiting for the grace time", () =>
  withMatch(async (match) => {
    await spendPause(match, "guest", 100);
    match.drop("host");
    match.pass(20);
    match.drop("guest");
    match.pass(34);
    assertUndecided(match);
    match.pass(1);
    assertUnfinished(match);
  }));

test("two spent pause budgets close the match as unfinished without waiting for the grace time", () =>
  withMatch(async (match) => {
    await spendPause(match, "host", 100);
    await spendPause(match, "guest", 100);
    match.drop("host");
    match.pass(9);
    match.drop("guest");
    match.pass(34);
    assertUndecided(match);
    match.pass(1);
    assertUnfinished(match);
  }));

test("a player whose pause budget is gone is shown as absent and loses to an opponent who returns in time", () =>
  withMatch(async (match, harness) => {
    await spendPause(match, "guest", 130);
    match.drop("guest");
    match.pass(4);
    harness.advance(1000);
    match.back("guest");
    assert.equal((await match.call("host", "room:resume")).ok, true);
    assert.equal(match.state().status, "active");
    match.drop("host");
    match.pass(10);
    match.drop("guest");
    assertUndecided(match);
    assert.equal(match.state().players.guest.connected, false);
    match.pass(34);
    match.back("host");
    assertWonBy(match, "host");
  }));

test("a drop during the return countdown does not restart the match first", () =>
  withMatch(async (match, harness) => {
    await spendPause(match, "host", 100);
    match.drop("host");
    match.pass(10);
    match.back("host");
    match.pass(24);
    harness.advance(1000);
    const from = harness.emitted.length;
    match.drop("guest");
    assertUndecided(match);
    assert.equal(harness.emitted.slice(from).some((entry) => entry.payload && entry.payload.status === "active"), false);
  }));

test("a guest with no countdown left who returns in time wins over a late host without resuming the match", () =>
  withMatch(async (match, harness) => {
    for (let countdown = 0; countdown < 3; countdown += 1) {
      match.drop("guest");
      match.pass(1);
      match.back("guest");
      match.pass(45);
    }
    match.drop("host");
    match.pass(15);
    match.drop("guest");
    match.pass(35);
    match.back("host");
    match.pass(1);
    assertUndecided(match);
    const from = harness.emitted.length;
    match.back("guest");
    assertWonBy(match, "guest");
    assert.equal(harness.emitted.slice(from).some((entry) => entry.payload && entry.payload.status === "active"), false);
  }));

test("a player who drops right after the opponent's pause budget ended still wins", () =>
  withMatch(async (match, harness) => {
    await spendPause(match, "guest", 100);
    match.drop("guest");
    match.pass(34);
    harness.advance(1000);
    match.drop("host");
    assertWonBy(match, "host");
  }));

test("spectators neither keep the match open nor see a winner in an unfinished one", () =>
  withMatch(async (match, harness) => {
    const link = await match.call("host", "room:watch:create");
    assert.equal(link.ok, true);
    const watcher = harness.connect({ uid: 11 });
    assert.equal((await watcher.call("room:watch:join", { token: link.token })).ok, true);

    match.drop("guest");
    match.pass(15);
    match.drop("host");
    match.pass(44);
    assertUndecided(match);
    match.pass(1);
    assertUnfinished(match);

    const seen = harness.emitted.filter((entry) => entry.to === watcher.id && entry.event === "room:state").at(-1).payload;
    assert.equal(seen.status, "finished");
    assert.equal(seen.finishReason, "unfinished");
    assert.equal(seen.winner, "");
  }));

test("an unfinished match leaves nothing to store when the server stops", () =>
  withMatch(async (match, harness) => {
    harness.makeLogDirectory();
    match.drop("host");
    match.drop("guest");
    match.pass(45);
    assertUnfinished(match);
    harness.raise("uncaughtException", new Error("stop"));
    assert.deepEqual(harness.unsavedResults(), []);
    assert.equal(savedResults(harness).length, 0);
  }));

test("a rematch after an unfinished match is decided and stored as usual", () =>
  withMatch(async (match, harness) => {
    match.drop("host");
    match.drop("guest");
    match.pass(45);
    match.back("host");
    match.back("guest");
    assert.equal((await match.call("host", "room:rematch")).ok, true);
    await harness.settle();
    assert.equal(match.state().status, "active");

    match.drop("guest");
    match.pass(45);
    const state = match.state();
    assert.equal(state.finishReason, "disconnect");
    assert.equal(state.winner, "host");
    await harness.settle();
    assert.equal(savedResults(harness).length, 1);
    assert.equal(harness.lastRoomUpsert().matches_played, 1);
  }));

test("an absent player still loses to a bot", () =>
  withMatch(async (match) => {
    match.drop("host");
    match.pass(45);
    assertWonBy(match, "guest");
  }, "bot"));
