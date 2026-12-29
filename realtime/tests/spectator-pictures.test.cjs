"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { PICTURE, startGame, watchedMatch } = require("./support/online-live-run.cjs");

const ENTRY = [
  "answered",
  "correctIndex",
  "imageUnavailable",
  "imageUrl",
  "isCorrect",
  "options",
  "playerName",
  "question",
  "selectedIndex",
  "seq",
  "side",
];

function pictureOf(question) {
  const number = Number(question.split(" ")[1]);
  return number === 1 ? { imageUrl: "", imageUnavailable: true } : { imageUrl: PICTURE + number + ".png", imageUnavailable: false };
}

function entriesOf(transcript) {
  return transcript
    .filter(([name]) => name === "room:state")
    .flatMap(([, state]) => [state.spectatorQuestion, state.spectatorQuestions?.host, state.spectatorQuestions?.guest])
    .filter(Boolean);
}

test("each question a viewer gets carries its picture, before and after the answer", async (t) => {
  const { viewer, host } = await watchedMatch(await startGame(t), false);
  const entries = entriesOf(viewer);
  assert.ok(entries.some((entry) => entry.answered) && entries.some((entry) => !entry.answered));
  assert.ok(entries.some((entry) => entry.imageUnavailable) && entries.some((entry) => entry.imageUrl));

  for (const entry of entries) {
    assert.deepEqual(Object.keys(entry).sort(), ENTRY);
    const { imageUrl, imageUnavailable } = entry;
    assert.deepEqual({ imageUrl, imageUnavailable }, pictureOf(entry.question));
  }
  for (const [name, entry] of viewer.filter(([event]) => /spectator$/.test(event))) {
    const { imageUrl, imageUnavailable } = entry;
    assert.deepEqual({ imageUrl, imageUnavailable }, pictureOf(entry.question), name);
  }
  const played = host.filter(([name]) => name === "room:state").map(([, state]) => state);
  assert.ok(played.length > 0);
  for (const state of played) assert.deepEqual([state.spectatorQuestion, state.spectatorQuestions], [null, null]);
});

test("players and viewers receive the same messages with and without a broadcast", async (t) => {
  const plain = await watchedMatch(await startGame(t, { env: { LIVE_BROADCAST_ENABLED: "false" } }), false);
  const shown = await watchedMatch(await startGame(t), true);
  assert.equal(shown.live.of("game:ended").length, 2);
  assert.ok(plain.viewer.length > 20);
  assert.deepEqual(shown.host, plain.host);
  assert.deepEqual(shown.guest, plain.guest);
  assert.deepEqual(shown.viewer, plain.viewer);

  const answers = shown.viewer.filter(([name]) => name === "game:answer:spectator").map(([, payload]) => payload);
  assert.ok(answers.length > 5);
  assert.deepEqual(shown.live.of("game:answer:spectator"), answers);
});
