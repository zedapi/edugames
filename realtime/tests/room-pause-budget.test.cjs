"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { loadGameServer, waitingRoom } = require("./support/game-server-harness.cjs");

const BUDGET_SEC = 135;

const identities = {
  host: { uid: 7, sid: "host-session" },
  guest: { uid: 9, sid: "guest-session" },
};

async function startedMatch(harness) {
  const clients = { host: harness.connect(identities.host) };
  const created = await clients.host.call("room:create", {
    mode: "math",
    visibility: "private",
    teamName: "Host",
    timeLimitSec: 0,
    math: { operations: ["+"], difficulty: "1" },
    opponentType: "human",
  });
  clients.guest = harness.connect(identities.guest);
  assert.equal((await clients.guest.call("room:join", { code: created.code, teamName: "Guest" })).ok, true);
  assert.equal((await clients.host.call("room:start", {})).ok, true);
  await harness.settle();

  const match = {
    drop: (side) => clients[side].drop(),
    back: (side) => { clients[side] = harness.connect(identities[side]); },
    call: (side, event) => clients[side].call(event, {}),
    state: async (side) => (await clients[side].call("room:sync", {})).state,
    pass(seconds) {
      for (let second = 0; second < seconds; second += 1) {
        harness.advance(1000);
        harness.tick(1000);
      }
    },
  };
  return match;
}

async function withMatch(run) {
  const harness = loadGameServer();
  try {
    await run(await startedMatch(harness), harness);
  } finally {
    harness.dispose();
  }
}

async function cycleUntilFinished(match, side, limitSec) {
  const other = side === "host" ? "guest" : "host";
  let elapsed = 0;
  while (elapsed < limitSec) {
    match.drop(side);
    match.pass(1);
    match.back(side);
    match.pass(2);
    elapsed += 3;
    if ((await match.state(other)).status === "finished") return elapsed;
  }
  return -1;
}

for (const side of ["host", "guest"]) {
  test("a match that " + side + " keeps leaving is decided once the pause budget is spent", () =>
    withMatch(async (match) => {
      const other = side === "host" ? "guest" : "host";
      const elapsed = await cycleUntilFinished(match, side, 600);
      const state = await match.state(other);
      assert.equal(elapsed, BUDGET_SEC);
      assert.equal(state.finishReason, "disconnect");
      assert.equal(state.winner, other);
    }));
}

test("one absence below the grace time changes nothing", () =>
  withMatch(async (match) => {
    match.drop("guest");
    match.pass(44);
    match.back("guest");
    match.pass(44);
    assert.equal((await match.state("host")).status, "paused");
    match.pass(1);
    const state = await match.state("host");
    assert.equal(state.status, "active");
    assert.equal(state.winner, "");
  }));

test("two ordinary drops with their full countdown leave the match running", () =>
  withMatch(async (match) => {
    for (let drop = 0; drop < 2; drop += 1) {
      match.drop("guest");
      match.pass(15);
      match.back("guest");
      match.pass(45);
      assert.equal((await match.state("host")).status, "active");
    }
    match.pass(300);
    assert.equal((await match.state("host")).status, "active");
  }));

test("a countdown the host ends early is charged only as long as it ran", () =>
  withMatch(async (match) => {
    for (let drop = 0; drop < 10; drop += 1) {
      match.drop("guest");
      match.pass(5);
      match.back("guest");
      match.pass(5);
      assert.equal((await match.call("host", "room:resume")).ok, true);
      match.pass(30);
      assert.equal((await match.state("host")).status, "active");
    }
  }));

test("the time one side spends leaves the other side its whole budget", () =>
  withMatch(async (match) => {
    match.drop("guest");
    match.pass(40);
    match.back("guest");
    match.pass(45);
    match.drop("guest");
    match.pass(30);
    match.back("guest");

    match.drop("host");
    match.pass(44);
    match.back("host");
    match.pass(44);
    assert.equal((await match.state("guest")).status, "paused");
    match.pass(1);
    assert.equal((await match.state("guest")).status, "active");

    match.drop("guest");
    match.pass(19);
    assert.equal((await match.state("host")).status, "paused");
    match.pass(1);
    const state = await match.state("host");
    assert.equal(state.status, "finished");
    assert.equal(state.winner, "host");
  }));

test("a side that is back is not charged while it waits for the other one", () =>
  withMatch(async (match) => {
    match.drop("guest");
    match.pass(10);
    match.drop("host");
    match.back("guest");
    match.pass(40);
    match.back("host");
    match.pass(45);
    assert.equal((await match.state("guest")).status, "active");

    match.drop("guest");
    match.pass(44);
    match.back("guest");
    match.pass(45);
    assert.equal((await match.state("host")).status, "active");
  }));

test("a rematch starts with a whole budget", () =>
  withMatch(async (match, harness) => {
    match.drop("guest");
    match.pass(40);
    match.back("guest");
    match.pass(45);
    assert.equal((await match.state("host")).status, "active");
    match.drop("guest");
    match.pass(40);
    match.back("guest");
    match.pass(10);
    assert.equal((await match.state("host")).status, "finished");

    assert.equal((await match.call("host", "room:rematch")).ok, true);
    await harness.settle();
    match.drop("guest");
    match.pass(44);
    match.back("guest");
    match.pass(45);
    assert.equal((await match.state("host")).status, "active");
  }));
