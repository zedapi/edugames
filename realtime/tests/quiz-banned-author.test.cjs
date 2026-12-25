"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { loadQuizServer, playableRows } = require("./support/quiz-server-harness.cjs");

function publicQuiz(t) {
  const harness = loadQuizServer();
  t.after(() => harness.dispose());
  harness.addSubject(107, 9, playableRows(5), "public");
  return harness;
}

test("a public quiz opens a room only while its author is not banned", async (t) => {
  const harness = publicQuiz(t);

  harness.banOwner(9);
  const refused = await harness.connect({ uid: 7 }).call("quiz:host:create", { subjectId: 107, hostName: "Teacher" });
  assert.equal(refused.ok, false, "a banned author's quiz opened a room");

  harness.banOwner(9, false);
  const created = await harness.connect({ uid: 8 }).call("quiz:host:create", { subjectId: 107, hostName: "Teacher" });
  assert.equal(created.ok, true, "create refused: " + created.error);
});

test("a room already open goes on after the quiz author is banned", async (t) => {
  const harness = publicQuiz(t);
  const host = harness.connect({ uid: 7 });
  const created = await host.call("quiz:host:create", { subjectId: 107, hostName: "Teacher" });
  assert.equal(created.ok, true, "create refused: " + created.error);

  harness.banOwner(9);

  const player = harness.connect({});
  const joined = await player.call("quiz:player:join", { pin: created.pin, nickname: "Pupil" });
  assert.equal(joined.ok, true, "join refused: " + joined.error);
  assert.equal((await host.call("quiz:host:start")).ok, true, "start refused");
  assert.ok(player.lastState().question.text, "the question did not reach the player");
});
