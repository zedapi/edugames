"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { loadGameServer, waitingRoom } = require("./support/game-server-harness.cjs");

const BUDGET_SEC = 135;
const CYCLE_SEC = 3;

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
    back: (side) => { clients[side] = harness.connect({ ...identities[side], roomCodeHint: created.code }); },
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
    match.pass(CYCLE_SEC - 1);
    elapsed += CYCLE_SEC;
    if ((await match.state(other)).status === "finished") return elapsed;
  }
  return -1;
}

async function spendHostBudget(match) {
  match.drop("host");
  match.pass(40);
  match.back("host");
  match.pass(45);
  match.drop("host");
  match.pass(40);
  match.back("host");
  match.pass(9);
  assert.equal((await match.state("host")).status, "paused");
  match.pass(1);
}

async function guestAbsence(match, seconds) {
  match.drop("guest");
  match.pass(seconds);
  match.back("guest");
  assert.equal((await match.call("host", "room:resume")).ok, true);
}

async function guestCountdown(match) {
  match.drop("guest");
  match.pass(1);
  match.back("guest");
  let seconds = 0;
  while ((await match.state("host")).status === "paused") {
    match.pass(1);
    seconds += 1;
  }
  assert.equal((await match.state("host")).status, "active");
  return seconds;
}

test("a match that the host keeps leaving is decided by the first drop after the pause budget is spent", () =>
  withMatch(async (match) => {
    const elapsed = await cycleUntilFinished(match, "host", 600);
    const state = await match.state("guest");
    assert.equal(elapsed, 138);
    assert.equal(state.finishReason, "disconnect");
    assert.equal(state.winner, "guest");
  }));

test("a match that the guest keeps leaving is decided when the absences alone reach the pause budget", () =>
  withMatch(async (match) => {
    const elapsed = await cycleUntilFinished(match, "guest", 600);
    const state = await match.state("host");
    assert.equal(elapsed, 135 * CYCLE_SEC);
    assert.equal(state.finishReason, "disconnect");
    assert.equal(state.winner, "host");
  }));

test("three short drops of the guest use up the countdowns and the next return resumes the match at once", () =>
  withMatch(async (match) => {
    assert.equal(await guestCountdown(match), 45);
    assert.equal(await guestCountdown(match), 45);
    assert.equal(await guestCountdown(match), 45);
    assert.equal(await guestCountdown(match), 0);
    assert.equal(await guestCountdown(match), 0);
    match.pass(300);
    const state = await match.state("guest");
    assert.equal(state.status, "active");
    assert.equal(state.winner, "");
  }));

test("a countdown of the guest is cut to what is left of the total", () =>
  withMatch(async (match) => {
    assert.equal(await guestCountdown(match), 45);
    assert.equal(await guestCountdown(match), 45);
    match.drop("guest");
    match.pass(1);
    match.back("guest");
    match.pass(30);
    assert.equal((await match.call("host", "room:resume")).ok, true);
    match.pass(60);
    assert.equal(await guestCountdown(match), 15);
    assert.equal(await guestCountdown(match), 0);
  }));

test("a countdown that another drop of the guest ends counts only as long as it ran", () =>
  withMatch(async (match) => {
    assert.equal(await guestCountdown(match), 45);
    assert.equal(await guestCountdown(match), 45);
    match.drop("guest");
    match.pass(1);
    match.back("guest");
    match.pass(20);
    match.drop("guest");
    match.pass(30);
    match.back("guest");
    match.pass(24);
    assert.equal((await match.state("host")).status, "paused");
    match.pass(1);
    assert.equal((await match.state("host")).status, "active");
    assert.equal(await guestCountdown(match), 0);
  }));

test("a countdown that a drop of the host ends counts only as long as it ran, and the next one is the host's", () =>
  withMatch(async (match) => {
    assert.equal(await guestCountdown(match), 45);
    assert.equal(await guestCountdown(match), 45);
    match.drop("guest");
    match.pass(1);
    match.back("guest");
    match.pass(20);
    match.drop("host");
    match.pass(10);
    match.back("host");
    match.pass(44);
    assert.equal((await match.state("guest")).status, "paused");
    match.pass(1);
    assert.equal((await match.state("guest")).status, "active");
    assert.equal(await guestCountdown(match), 25);
    assert.equal(await guestCountdown(match), 0);
  }));

test("a second connection of either side during the countdown neither restarts nor recounts it", () =>
  withMatch(async (match) => {
    assert.equal(await guestCountdown(match), 45);
    match.drop("host");
    match.drop("guest");
    match.pass(1);
    match.back("host");
    match.back("guest");
    match.pass(20);
    match.back("guest");
    match.back("host");
    match.pass(24);
    assert.equal((await match.state("host")).status, "paused");
    match.pass(1);
    assert.equal((await match.state("host")).status, "active");
    assert.equal(await guestCountdown(match), 45);
    assert.equal(await guestCountdown(match), 0);
  }));

test("a countdown started by the host's return is not counted for the guest", () =>
  withMatch(async (match) => {
    match.drop("host");
    match.drop("guest");
    match.pass(1);
    match.back("guest");
    match.back("host");
    match.pass(45);
    assert.equal((await match.state("host")).status, "active");
    for (let countdown = 0; countdown < 3; countdown += 1) assert.equal(await guestCountdown(match), 45);
    assert.equal(await guestCountdown(match), 0);
  }));

test("a guest with no countdown left still loses when the absences reach the pause budget", () =>
  withMatch(async (match) => {
    for (let countdown = 0; countdown < 3; countdown += 1) assert.equal(await guestCountdown(match), 45);
    for (const seconds of [40, 40, 40]) {
      match.drop("guest");
      match.pass(seconds);
      match.back("guest");
      assert.equal((await match.state("host")).status, "active");
    }
    match.drop("guest");
    match.pass(11);
    assert.equal((await match.state("host")).status, "paused");
    match.pass(1);
    const state = await match.state("host");
    assert.equal(state.status, "finished");
    assert.equal(state.winner, "host");
  }));

for (const [awayMs, backMs] of [[1000, 2000], [1000, 44000], [100, 44000], [0, 44000], [700, 44900], [333, 999], [1001, 44001], [2300, 10001], [7777, 44001]]) {
  test("a guest away " + awayMs + " ms and back " + backMs + " ms cannot keep the match paused beyond both totals", () =>
    withMatch(async (match, harness) => {
      let pausedMs = 0;
      let toTick = 1000;
      const lastState = () => harness.emitted.filter((entry) => entry.event === "room:state").at(-1).payload;
      const run = (ms) => {
        let left = ms;
        while (left > 0) {
          const slice = Math.min(left, toTick, harness.msToNextTimeout());
          if (lastState().status === "paused") pausedMs += slice;
          harness.advance(slice);
          harness.runDueTimeouts();
          left -= slice;
          toTick -= slice;
          if (toTick === 0) {
            harness.tick(1000);
            toTick = 1000;
          }
        }
      };
      for (let cycle = 0; cycle < 1500 && lastState().status !== "finished"; cycle += 1) {
        match.drop("guest");
        run(awayMs);
        if (lastState().status === "finished") break;
        match.back("guest");
        run(backMs);
        harness.emitted.splice(0, harness.emitted.findLastIndex((entry) => entry.event === "room:state"));
      }
      assert.ok(pausedMs <= 271000, String(pausedMs));
      assert.ok(pausedMs >= 135000, String(pausedMs));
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
    for (const seconds of [40, 40, 35]) await guestAbsence(match, seconds);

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

test("a player who is back when the budget ends plays on, and the next drop decides the match", () =>
  withMatch(async (match) => {
    await spendHostBudget(match);
    match.pass(300);
    let state = await match.state("host");
    assert.equal(state.status, "active");
    assert.equal(state.winner, "");

    match.drop("host");
    state = await match.state("guest");
    assert.equal(state.status, "finished");
    assert.equal(state.finishReason, "disconnect");
    assert.equal(state.winner, "guest");
  }));

test("a match that the budget resumes sends what an ordinary resume sends", async () => {
  const events = [];
  for (const byHost of [true, false]) {
    await withMatch(async (match, harness) => {
      match.drop("host");
      match.pass(byHost ? 1 : 40);
      match.back("host");
      if (!byHost) {
        match.pass(45);
        match.drop("host");
        match.pass(40);
        match.back("host");
        match.pass(9);
      }
      const from = harness.emitted.length;
      if (byHost) assert.equal((await match.call("host", "room:resume")).ok, true);
      else match.pass(1);
      assert.equal((await match.state("guest")).status, "active");
      events.push(harness.emitted.slice(from).map(({ event, payload }) => [event, payload && payload.status]));
    });
  }
  assert.ok(events[0].some(([event, status]) => event === "room:state" && status === "active"));
  assert.ok(events[0].some(([event]) => event === "game:question"));
  assert.deepEqual(events[1], events[0]);
});

test("a host who drops between two ticks cannot hold the match paused beyond the budget", () =>
  withMatch(async (match, harness) => {
    let paused = 0;
    while (paused <= BUDGET_SEC + 1) {
      match.drop("host");
      harness.advance(900);
      match.back("host");
      harness.advance(100);
      harness.tick(1000);
      paused += 1;
      if ((await match.state("guest")).status === "finished") break;
    }
    const state = await match.state("guest");
    assert.equal(paused, BUDGET_SEC + 1);
    assert.equal(state.status, "finished");
    assert.equal(state.winner, "guest");
  }));

test("a spent budget is not held against a player who stays while the other one drops", () =>
  withMatch(async (match) => {
    await spendHostBudget(match);
    match.drop("guest");
    match.pass(20);
    assert.equal((await match.state("host")).status, "paused");
    match.back("guest");
    match.pass(44);
    assert.equal((await match.state("host")).status, "paused");
    match.pass(1);
    assert.equal((await match.state("host")).status, "active");
  }));

test("a rematch starts with a whole budget", () =>
  withMatch(async (match, harness) => {
    await spendHostBudget(match);
    match.drop("host");
    match.back("host");
    assert.equal((await match.state("guest")).status, "finished");

    assert.equal((await match.call("host", "room:rematch")).ok, true);
    await harness.settle();
    match.drop("host");
    match.pass(44);
    match.back("host");
    match.pass(45);
    assert.equal((await match.state("guest")).status, "active");
  }));

test("a rematch starts with the whole countdown total of the guest", () =>
  withMatch(async (match, harness) => {
    assert.equal(await guestCountdown(match), 45);
    assert.equal(await guestCountdown(match), 45);
    match.drop("guest");
    match.pass(1);
    match.back("guest");
    match.pass(20);
    match.drop("guest");
    match.pass(45);
    harness.runDueTimeouts();
    assert.equal((await match.state("host")).status, "finished");
    match.back("guest");

    assert.equal((await match.call("host", "room:rematch")).ok, true);
    await harness.settle();
    for (let countdown = 0; countdown < 3; countdown += 1) assert.equal(await guestCountdown(match), 45);
    assert.equal(await guestCountdown(match), 0);
  }));

test("a match the guest leaves during the countdown stays finished, and a rematch counts from zero", () =>
  withMatch(async (match, harness) => {
    match.drop("guest");
    match.pass(1);
    match.back("guest");
    match.pass(20);
    assert.equal((await match.call("guest", "room:leave")).ok, true);
    harness.advance(60000);
    harness.runDueTimeouts();
    harness.tick(1000);
    const state = await match.state("host");
    assert.equal(state.status, "finished");
    assert.equal(state.finishReason, "forfeit");
    assert.equal(state.winner, "host");

    match.back("guest");
    assert.equal((await match.call("host", "room:rematch")).ok, true);
    await harness.settle();
    for (let countdown = 0; countdown < 3; countdown += 1) assert.equal(await guestCountdown(match), 45);
    assert.equal(await guestCountdown(match), 0);
  }));

test("a countdown that ends early leaves no timer behind", () =>
  withMatch(async (match, harness) => {
    const before = harness.pendingTimeouts();
    for (let drop = 0; drop < 20; drop += 1) {
      match.drop("guest");
      match.back("guest");
    }
    assert.equal(harness.pendingTimeouts(), before + 1);
    assert.equal((await match.call("host", "room:resume")).ok, true);
    assert.equal(harness.pendingTimeouts(), before);
  }));

test("a return that resumes the match at once sends the guest the running match and a question", () =>
  withMatch(async (match, harness) => {
    for (let countdown = 0; countdown < 3; countdown += 1) assert.equal(await guestCountdown(match), 45);
    match.drop("guest");
    match.pass(1);
    const from = harness.emitted.length;
    match.back("guest");
    const sent = harness.emitted.slice(from);
    const states = sent.filter((entry) => entry.event === "room:state").map((entry) => entry.payload.status);
    assert.ok(states.length > 0);
    assert.deepEqual(new Set(states), new Set(["active"]));
    assert.ok(sent.some((entry) => entry.event === "game:question" && entry.payload.side === "guest"));
    assert.ok(sent.findIndex((entry) => entry.event === "room:you") < sent.findIndex((entry) => entry.event === "room:state"));
  }));
