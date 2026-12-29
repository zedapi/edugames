"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { loadGameServer, waitingRoom } = require("./support/game-server-harness.cjs");

const BUDGET_SEC = 135;
const CYCLE_SEC = 3;
const COUNTDOWN_SEC = 3;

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
    timeLimitSec: 600,
    math: { operations: ["+"], difficulty: "1" },
    opponentType: "human",
  });
  clients.guest = harness.connect(identities.guest);
  assert.equal((await clients.guest.call("room:join", { code: created.code, teamName: "Guest" })).ok, true);
  assert.equal((await clients.host.call("room:start", {})).ok, true);
  harness.elapse(3000);
  await harness.settle();

  const match = {
    drop: (side) => clients[side].drop(),
    back: (side) => { clients[side] = harness.connect({ ...identities[side], roomCodeHint: created.code }); },
    call: (side, event) => clients[side].call(event, {}),
    state: async (side) => (await clients[side].call("room:sync", {})).state,
    pass(seconds) {
      harness.elapse(seconds * 1000);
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
    match.pass(CYCLE_SEC - 1);
    elapsed += CYCLE_SEC;
    if ((await match.state(other)).status === "finished") return elapsed;
  }
  return -1;
}

async function absence(match, side, seconds) {
  match.drop(side);
  match.pass(seconds);
  match.back(side);
}

async function spendHostBudget(match) {
  for (const seconds of [41, 41, 41]) await absence(match, "host", seconds);
  assert.equal((await match.state("guest")).status, "active");
}

for (const side of ["host", "guest"]) {
  const other = side === "host" ? "guest" : "host";

  test("a match that the " + side + " keeps leaving is decided when its absences reach the pause budget", () =>
    withMatch(async (match) => {
      const elapsed = await cycleUntilFinished(match, side, 600);
      const state = await match.state(other);
      assert.equal(elapsed, (Math.floor(BUDGET_SEC / (1 + COUNTDOWN_SEC)) + 2) * CYCLE_SEC);
      assert.equal(state.finishReason, "disconnect");
      assert.equal(state.winner, other);
    }));
}

test("every return starts the countdown by itself, however often", () =>
  withMatch(async (match) => {
    for (let drop = 0; drop < 10; drop += 1) {
      await absence(match, "guest", 1);
      assert.equal((await match.state("host")).phase, "countdown");
      match.pass(3);
      assert.equal((await match.state("host")).phase, "play");
    }
  }));

test("a second connection of either side during the countdown does not restart it", () =>
  withMatch(async (match) => {
    match.drop("host");
    match.drop("guest");
    match.pass(1);
    match.back("host");
    assert.equal((await match.state("host")).status, "paused");
    match.back("guest");
    const { startsAt } = await match.state("host");
    match.pass(2);
    match.back("guest");
    match.back("host");
    assert.equal((await match.state("host")).startsAt, startsAt);
    match.pass(1);
    assert.equal((await match.state("host")).phase, "play");
  }));

test("a side that is back is not charged while it waits for the other one", () =>
  withMatch(async (match) => {
    for (let round = 0; round < 3; round += 1) {
      match.drop("guest");
      match.pass(1);
      match.drop("host");
      match.back("guest");
      match.pass(40);
      match.back("host");
      match.pass(3);
    }
    await absence(match, "guest", 44);
    await absence(match, "guest", 44);
    assert.equal((await match.state("host")).status, "active");
  }));

test("the time one side spends leaves the other side its whole budget", () =>
  withMatch(async (match) => {
    await spendHostBudget(match);
    for (const seconds of [41, 41, 41]) await absence(match, "guest", seconds);
    match.drop("guest");
    match.pass(2);
    assert.equal((await match.state("host")).status, "paused");
    match.pass(1);
    const state = await match.state("host");
    assert.equal(state.status, "finished");
    assert.equal(state.winner, "host");
  }));

test("the pause says when the budget of the absent side ends", () =>
  withMatch(async (match, harness) => {
    match.drop("guest");
    assert.equal((await match.state("host")).pausedUntil, harness.clock.now + 45000);
    match.back("guest");
    for (const seconds of [40, 40]) await absence(match, "guest", seconds);
    match.drop("guest");
    assert.equal((await match.state("host")).pausedUntil, harness.clock.now + 45000);
    match.pass(10);
    match.back("guest");
    await absence(match, "guest", 20);
    match.drop("guest");
    assert.equal((await match.state("host")).pausedUntil, harness.clock.now + 10000);
  }));

for (const [awayMs, backMs] of [[1000, 2000], [1000, 2999], [100, 100], [700, 2900], [333, 999], [2300, 1001], [7777, 2001], [44000, 1]]) {
  test("a guest away " + awayMs + " ms and back " + backMs + " ms inside the countdown cannot stretch the pause budget", () =>
    withMatch(async (match, harness) => {
      let pausedMs = 0;
      let resumes = 0;
      const lastState = () => harness.emitted.filter((entry) => entry.event === "room:state").at(-1).payload;
      const run = (ms) => {
        if (lastState().status === "paused") pausedMs += ms;
        harness.elapse(ms);
      };
      for (let cycle = 0; cycle < 1500 && lastState().status !== "finished"; cycle += 1) {
        match.drop("guest");
        run(awayMs);
        if (lastState().status === "finished") break;
        match.back("guest");
        if (lastState().phase === "countdown") resumes += 1;
        run(backMs);
        harness.emitted.splice(0, harness.emitted.findLastIndex((entry) => entry.event === "room:state"));
      }
      assert.equal(lastState().finishReason, "disconnect");
      assert.equal(lastState().winner, "host");
      const charged = pausedMs + resumes * COUNTDOWN_SEC * 1000;
      assert.ok(charged >= 135000 && charged <= 138000 + Math.max(awayMs, 1000), String(charged));
    }));
}

test("one absence below the grace time changes nothing", () =>
  withMatch(async (match) => {
    await absence(match, "guest", 44);
    match.pass(300);
    const state = await match.state("host");
    assert.equal(state.status, "active");
    assert.equal(state.winner, "");
  }));

test("an absence of the whole grace time loses the match", () =>
  withMatch(async (match) => {
    match.drop("guest");
    match.pass(45);
    const state = await match.state("host");
    assert.deepEqual([state.status, state.finishReason, state.winner], ["finished", "disconnect", "host"]);
  }));

test("a host who drops between two ticks cannot hold the match paused beyond the budget", () =>
  withMatch(async (match, harness) => {
    let paused = 0;
    while (paused <= 2 * BUDGET_SEC) {
      match.drop("host");
      harness.advance(900);
      match.back("host");
      harness.advance(100);
      harness.tick(1000);
      paused += 1;
      if ((await match.state("guest")).status === "finished") break;
    }
    const state = await match.state("guest");
    assert.equal(paused, Math.floor(BUDGET_SEC / (0.9 + COUNTDOWN_SEC)) + 2);
    assert.equal(state.status, "finished");
    assert.equal(state.winner, "guest");
  }));

test("a rematch starts with a whole budget", () =>
  withMatch(async (match, harness) => {
    await spendHostBudget(match);
    match.drop("host");
    match.pass(3);
    match.back("host");
    assert.equal((await match.state("guest")).status, "finished");

    assert.equal((await match.call("host", "room:rematch:offer")).ok, true);
    assert.equal((await match.call("guest", "room:rematch:accept")).ok, true);
    match.pass(3);
    await harness.settle();
    await spendHostBudget(match);
  }));

test("a match the guest leaves during the countdown stays finished", () =>
  withMatch(async (match, harness) => {
    await absence(match, "guest", 1);
    match.pass(1);
    assert.equal((await match.call("guest", "room:leave")).ok, true);
    harness.elapse(60000);
    const state = await match.state("host");
    assert.equal(state.status, "finished");
    assert.equal(state.finishReason, "forfeit");
    assert.equal(state.winner, "host");
  }));

test("a drop and return leaves no timer behind", () =>
  withMatch(async (match, harness) => {
    match.pass(3);
    const before = harness.pendingTimeouts();
    for (let drop = 0; drop < 20; drop += 1) {
      match.drop("guest");
      match.back("guest");
    }
    match.pass(3);
    assert.equal(harness.pendingTimeouts(), before);
  }));
