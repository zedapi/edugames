"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { loadQuizServer, startedRoom } = require("./support/quiz-server-harness.cjs");
const { assertEveryEventAnswers, assertEveryFailureStaysInside } = require("./support/event-table.cjs");

function samplesFor(room) {
  return {
    "session:refresh": { token: "token" },
    "quiz:host:create": { subjectId: 107, hostName: "Teacher", createAttemptId: "attempt-edu-quiz-0001", createAttemptReplay: false },
    "quiz:pin:check": { pin: room.pin },
    "quiz:player:join": { pin: room.pin, nickname: "Pupil", avatar: "cat" },
    "quiz:player:update-profile": { pin: room.pin, avatar: "cat" },
    "quiz:reconnect": { pin: room.pin, participantId: room.participantId, reconnectToken: room.reconnectToken },
    "quiz:host:restore": { pin: room.pin },
    "quiz:host:next": { pin: room.pin, questionIndex: 1, expectedAction: "show_leaderboard" },
    "quiz:host:kick": { pin: room.pin, participantId: room.participantId },
    "quiz:host:settings": {
      pin: room.pin,
      showQuestionsOnDevices: true,
      theme: { preset: "custom", background_color: "#112233", accent_color: "#445566", surface_color: "#778899", use_cover_image: true },
    },
    "quiz:host:media-toggle": { pin: room.pin, visible: true },
    "quiz:player:answer": { pin: room.pin, questionIndex: 1, optionIndex: 0 },
  };
}

async function openRoom(harness, stage) {
  const room = await startedRoom(harness);
  const restored = await room.player.call("quiz:player:join", { pin: room.pin, nickname: "Pupil" });
  const samples = samplesFor({ ...room, participantId: restored.participantId, reconnectToken: restored.reconnectToken });
  if (stage !== "waiting") assert.equal((await room.host.call("quiz:host:start", {})).ok, true);
  if (stage === "result") assert.equal((await room.player.call("quiz:player:answer", { questionIndex: 1, optionIndex: 0 })).ok, true);
  return { ...room, samples };
}

function seat(role, stage) {
  return {
    name: role + " while the room is in the " + stage + " stage",
    seated: true,
    build: async (harness) => {
      const room = await openRoom(harness, stage);
      return { client: room[role], samples: room.samples };
    },
  };
}

function outsider(name, identity) {
  return {
    name,
    build: async (harness) => {
      const room = await openRoom(harness, "waiting");
      return { client: harness.connect(identity), samples: room.samples };
    },
  };
}

const scenes = [
  outsider("a visitor", {}),
  outsider("a signed-in member", { uid: 8 }),
  seat("player", "waiting"),
  seat("host", "waiting"),
  seat("player", "question"),
  seat("host", "question"),
  seat("host", "result"),
];

for (const scene of scenes) {
  test("every quiz event answers once whatever the payload holds: " + scene.name, () =>
    assertEveryEventAnswers(loadQuizServer, scene));

  if (scene.seated) {
    test("a failure inside a quiz event stays inside it: " + scene.name, () =>
      assertEveryFailureStaysInside(loadQuizServer, scene));
  }
}

test("a quiz connection without a readable token is refused", async () => {
  const harness = loadQuizServer();
  try {
    for (const auth of [{ token: {} }, { token: Object.create(null) }, { wsToken: [Object.create(null)] }, { token: 5 }, { token: null }, {}]) {
      const refusal = await harness.handshake(auth);
      assert.equal(refusal && refusal.message, "unauthorized");
    }
  } finally {
    harness.dispose();
  }
});

async function finishedRoom(harness) {
  const room = await startedRoom(harness);
  assert.equal((await room.host.call("quiz:host:start", {})).ok, true);
  assert.equal((await room.player.call("quiz:player:answer", { questionIndex: 1, optionIndex: 0 })).ok, true);
  assert.equal((await room.host.call("quiz:host:end", {})).ok, true);
  return room;
}

test("an unexpected quiz failure keeps every unsaved finished result before the process ends", async () => {
  const harness = loadQuizServer();
  try {
    harness.makeLogDirectory();
    const room = await finishedRoom(harness);
    await startedRoom(harness, undefined, 8);
    harness.raise("uncaughtException", new Error("unexpected"));
    const saved = harness.unsavedResults();
    assert.equal(saved.length, 1);
    assert.equal(JSON.stringify(saved[0].payload).includes(room.pin), true);
    assert.deepEqual(harness.exits, [1]);
  } finally {
    harness.dispose();
  }
});

test("the quiz process still ends when the unsaved results cannot be written", async () => {
  const harness = loadQuizServer();
  try {
    await finishedRoom(harness);
    harness.broken.log = true;
    harness.raise("uncaughtException", new Error("unexpected"));
    assert.deepEqual(harness.exits, [1]);
  } finally {
    harness.dispose();
  }
});
