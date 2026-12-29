"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { loadGameServer, waitingRoom } = require("./support/game-server-harness.cjs");
const { assertEveryEventAnswers, assertEveryFailureStaysInside } = require("./support/event-table.cjs");

const TICKET = "0f8fad5b-d9cb-469f-a165-70867728950e";

function rowsFor(sql) {
  if (sql.includes("FROM support_tickets")) return [{ id: 4, public_id: TICKET, user_id: 9, status: "open" }];
  return [];
}

globalThis.fetch = async () => ({ ok: true, json: async () => ({ subjects: [] }) });

const load = () => loadGameServer({ rowsFor, env: { GAME_ONLINE_PUBLIC_ROOMS_ENABLED: "1" } });

function samplesFor(room) {
  return {
    "session:refresh": { token: "token" },
    "notifications:subscribe": { last_id: 3 },
    "notifications:ack": { last_id: 4 },
    "support:subscribe": { ticket_id: TICKET, last_message_id: 1, last_status_id: 1, last_edit_at: "2026-01-01 00:00:00" },
    "room:resolve": { code: room.code },
    "invite:resolve": { token: room.invite },
    "watch:resolve": { token: room.watch },
    "room:watch:join": { token: room.watch },
    "lobby:subscribe": { filters: { mode: "math", timeLimitSec: 60, language: "uz" }, cursor: "1:123456" },
    "lobby:page": { filters: { mode: "math", timeLimitSec: 60, language: "uz" }, cursor: "1:123456" },
    "room:create": {
      mode: "math",
      visibility: "private",
      language: "uz",
      subjectId: 3,
      timeLimitSec: 60,
      teamName: "Host",
      opponentType: "bot",
      math: { operations: ["+"], difficulty: "1" },
      bot: { name: "Bot", difficulty: "easy", minDelayMs: 900, maxDelayMs: 1800, accuracy: 0.5, jitterMs: 100, hesitationChance: 0.1, streakRecovery: 0.1 },
    },
    "room:join": { code: room.code, teamName: "Guest", ready: true },
    "room:joinByInvite": { token: room.invite, teamName: "Guest", ready: true },
    "room:ready": { ready: true },
    "voice:toggle": { enabled: true },
    "voice:signal": {
      data: {
        description: { type: "offer", sdp: "v=0" },
        candidate: { candidate: "candidate:1", sdpMid: "0", sdpMLineIndex: 0 },
      },
    },
    "game:answer": { seq: 1, optionIndex: 0, actionId: "action-1" },
    "room:report": { reason: "other" },
  };
}

async function watchedMatch(harness) {
  const host = harness.connect({ uid: 21 });
  const created = await host.call("room:create", {
    mode: "math",
    teamName: "Other",
    timeLimitSec: 60,
    math: { operations: ["+"], difficulty: "1" },
  });
  const guest = harness.connect({ uid: 22 });
  assert.equal((await guest.call("room:join", { code: created.code, teamName: "Rival" })).ok, true);
  assert.equal((await host.call("room:start", {})).ok, true);
  return (await host.call("room:watch:create", {})).token;
}

async function openRoom(harness) {
  const { host, code } = await waitingRoom(harness);
  const invite = (await host.call("room:invite:create", {})).token;
  const watch = await watchedMatch(harness);
  return { host, code, invite, watch, samples: samplesFor({ code, invite, watch }) };
}

function outsider(name, identity) {
  return {
    name,
    build: async (harness) => {
      const room = await openRoom(harness);
      const client = harness.connect(identity);
      if (identity.uid) assert.equal((await client.call("notifications:subscribe", {})).ok, true);
      return { client, samples: room.samples };
    },
  };
}

function seat(side, stage) {
  return {
    name: side + " in the " + stage + " stage",
    seated: true,
    build: async (harness) => {
      const room = await openRoom(harness);
      if (stage === "waiting") return { client: room.host, samples: room.samples };
      const guest = harness.connect({ uid: 9, sid: "guest-session" });
      assert.equal((await guest.call("room:join", { code: room.code, teamName: "Guest" })).ok, true);
      if (stage !== "ready") assert.equal((await room.host.call("room:start", {})).ok, true);
      if (stage === "voice") {
        assert.equal((await room.host.call("voice:toggle", { enabled: true })).ok, true);
        assert.equal((await guest.call("voice:toggle", { enabled: true })).ok, true);
      }
      if (stage === "paused") {
        guest.drop();
        harness.connect({ uid: 9, sid: "guest-session" });
      }
      if (stage === "finished") {
        for (let second = 0; second < 60; second += 1) harness.tick(1000);
      }
      await harness.settle();
      return { client: side === "host" ? room.host : guest, samples: room.samples };
    },
  };
}

const publicSeat = {
  name: "guest in a public room",
  seated: true,
  build: async (harness) => {
    const host = harness.connect({ uid: 7 });
    const created = await host.call("room:create", {
      mode: "math",
      visibility: "public",
      teamName: "Host",
      timeLimitSec: 60,
      math: { operations: ["+"], difficulty: "1" },
      opponentType: "human",
    });
    assert.equal(created.visibility, "public");
    const guest = harness.connect({ uid: 9 });
    assert.equal((await guest.call("room:join", { code: created.code, teamName: "Guest" })).ok, true);
    await harness.settle();
    return { client: guest, samples: samplesFor({ code: created.code, invite: "invite", watch: "watch" }) };
  },
};

const spectator = {
  name: "a spectator",
  seated: true,
  build: async (harness) => {
    const room = await openRoom(harness);
    const client = harness.connect({});
    assert.equal((await client.call("room:watch:join", { token: room.watch })).ok, true);
    return { client, samples: room.samples };
  },
};

const scenes = [
  outsider("a visitor", {}),
  outsider("a signed-in member", { uid: 9 }),
  seat("host", "waiting"),
  seat("guest", "ready"),
  seat("guest", "playing"),
  seat("host", "voice"),
  seat("host", "paused"),
  seat("host", "finished"),
  publicSeat,
  spectator,
];

for (const scene of scenes) {
  test("every game event answers once whatever the payload holds: " + scene.name, () =>
    assertEveryEventAnswers(load, scene));

  if (scene.seated) {
    test("a failure inside a game event stays inside it: " + scene.name, () =>
      assertEveryFailureStaysInside(load, scene));
  }
}

test("a game connection without a readable token is refused", async () => {
  const harness = load();
  try {
    for (const auth of [{ token: {} }, { token: Object.create(null) }, { token: 5 }, { token: null }, {}]) {
      const refusal = await harness.handshake(auth);
      assert.equal(refusal && refusal.message, "unauthorized");
    }
  } finally {
    harness.dispose();
  }
});

async function finishedMatch(harness) {
  const { host, code } = await waitingRoom(harness);
  const guest = harness.connect({ uid: 9 });
  assert.equal((await guest.call("room:join", { code, teamName: "Guest" })).ok, true);
  assert.equal((await host.call("room:start", {})).ok, true);
  assert.equal((await guest.call("room:leave", {})).ok, true);
  await harness.settle();
  return code;
}

test("an unexpected game failure keeps every unsaved finished result before the process ends", async () => {
  const harness = loadGameServer({ connectionFails: true });
  try {
    harness.makeLogDirectory();
    const code = await finishedMatch(harness);
    await waitingRoom(harness, { hostUid: 8 });
    harness.raise("uncaughtException", new Error("unexpected"));
    const saved = harness.unsavedResults();
    assert.equal(saved.length, 1);
    assert.equal(JSON.stringify(saved[0].payload).includes(code), true);
    assert.deepEqual(harness.exits, [1]);
  } finally {
    harness.dispose();
  }
});

test("the game process still ends when the unsaved results cannot be written", async () => {
  const harness = loadGameServer({ connectionFails: true });
  try {
    await finishedMatch(harness);
    harness.broken.log = true;
    harness.raise("uncaughtException", new Error("unexpected"));
    assert.deepEqual(harness.exits, [1]);
  } finally {
    harness.dispose();
  }
});
