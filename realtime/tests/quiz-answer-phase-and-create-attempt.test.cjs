"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { loadQuizServer, playableRows, startedRoom } = require("./support/quiz-server-harness.cjs");

const ATTEMPT = "attempt-edu-quiz-0001";
const OTHER = "attempt-edu-quiz-0002";

async function openQuestion(harness) {
  const room = await startedRoom(harness);
  const started = await room.host.call("quiz:host:start", {});
  assert.equal(started.ok, true);
  return room;
}

test("the deadline refuses both answer shapes, so a client cannot opt out of it", async () => {
  const harness = loadQuizServer();
  const room = await openQuestion(harness);
  harness.advance(21000);
  const expired = await room.player.call("quiz:player:answer", { optionIndex: 0, questionIndex: 1 });
  assert.equal(expired.ok, false);
  assert.match(expired.error, /vaqti tugagan/);
  const old = await room.player.call("quiz:player:answer", { optionIndex: 0 });
  assert.equal(old.ok, false);
  assert.match(old.error, /vaqti tugagan/);
  assert.equal(room.player.lastState().myAnswerIndex, -1);
  harness.dispose();
});

test("a repeated answer for the open question is a duplicate and is not scored twice", async () => {
  const harness = loadQuizServer();
  harness.addSubject(107, 7, playableRows(5));
  const host = harness.connect({ uid: 7, username: "Teacher" });
  const created = await host.call("quiz:host:create", { subjectId: 107, hostName: "Teacher" });
  const player = harness.connect({});
  const extra = harness.connect({});
  assert.equal((await player.call("quiz:player:join", { pin: created.pin, nickname: "Pupil" })).ok, true);
  assert.equal((await extra.call("quiz:player:join", { pin: created.pin, nickname: "Other" })).ok, true);
  assert.equal((await host.call("quiz:host:start", {})).ok, true);
  assert.equal((await player.call("quiz:player:answer", { optionIndex: 0, questionIndex: 1 })).ok, true);
  const duplicate = await player.call("quiz:player:answer", { optionIndex: 1, questionIndex: 1 });
  assert.equal(duplicate.ok, true);
  assert.equal(duplicate.duplicate, true);
  assert.equal(player.lastState().myAnswerIndex, 0);
  harness.dispose();
});

test("a stale answer never scores the next question", async () => {
  const harness = loadQuizServer();
  const room = await openQuestion(harness);
  assert.equal((await room.player.call("quiz:player:answer", { optionIndex: 0, questionIndex: 1 })).ok, true);
  assert.equal((await room.host.call("quiz:host:next", { questionIndex: 1, expectedAction: "show_leaderboard" })).action, "show_leaderboard");
  const again = await room.host.call("quiz:host:next", { questionIndex: 1, expectedAction: "show_leaderboard" });
  assert.equal(again.ok, false);
  assert.equal(again.attempt, "stale");
  assert.equal(again.state.hostNextAction, "next_question");
  assert.equal((await room.host.call("quiz:host:next", { questionIndex: 1, expectedAction: "next_question" })).action, "next_question");
  const stale = await room.player.call("quiz:player:answer", { optionIndex: 0, questionIndex: 1 });
  assert.equal(stale.ok, false);
  assert.match(stale.error, /qabul qilinmaydi/);
  const state = room.player.lastState();
  assert.equal(state.question.index, 2);
  assert.equal(state.myAnswerIndex, -1);
  harness.dispose();
});

test("an old host next still opens the leaderboard and a lost retry cannot skip it", async () => {
  const harness = loadQuizServer();
  const room = await openQuestion(harness);
  assert.equal((await room.player.call("quiz:player:answer", { optionIndex: 0 })).ok, true);
  assert.equal((await room.host.call("quiz:host:next", {})).action, "show_leaderboard");
  const skipped = await room.host.call("quiz:host:next", { questionIndex: 1, expectedAction: "show_leaderboard" });
  assert.equal(skipped.ok, false);
  assert.equal(skipped.state.hostNextAction, "next_question");
  assert.equal((await room.host.call("quiz:host:next", {})).action, "next_question");
  harness.dispose();
});

test("the same create attempt returns one live room, even at capacity", async () => {
  const harness = loadQuizServer({ env: { ONLINE_QUIZ_MAX_ROOMS: "1", ONLINE_QUIZ_MAX_ROOMS_PER_IDENTITY: "1" } });
  harness.addSubject(107, 7, playableRows(5));
  const host = harness.connect({ uid: 7, username: "Teacher" });
  const other = harness.connect({ uid: 8, username: "Other" });
  const [first, second] = await Promise.all([
    host.call("quiz:host:create", { subjectId: 107, hostName: "Teacher", createAttemptId: ATTEMPT }),
    host.call("quiz:host:create", { subjectId: 107, hostName: "Teacher", createAttemptId: ATTEMPT, createAttemptReplay: true }),
  ]);
  assert.equal(first.ok, true);
  assert.equal(second.ok, true);
  assert.equal(first.pin, second.pin);
  const blocked = await other.call("quiz:host:create", { subjectId: 107, hostName: "Other", createAttemptId: OTHER });
  assert.equal(blocked.ok, false);
  const retry = await host.call("quiz:host:create", { subjectId: 107, hostName: "Teacher", createAttemptId: ATTEMPT, createAttemptReplay: true });
  assert.equal(retry.ok, true);
  assert.equal(retry.pin, first.pin);
  harness.dispose();
});

test("different create attempts respect the room limit and an ended attempt does not close a newer room", async () => {
  const harness = loadQuizServer({ env: { ONLINE_QUIZ_MAX_ROOMS_PER_IDENTITY: "1" } });
  harness.addSubject(107, 7, playableRows(5));
  const host = harness.connect({ uid: 7, username: "Teacher" });
  const first = await host.call("quiz:host:create", { subjectId: 107, hostName: "Teacher", createAttemptId: ATTEMPT });
  const second = await host.call("quiz:host:create", { subjectId: 107, hostName: "Teacher", createAttemptId: OTHER });
  assert.equal(first.ok, true);
  assert.equal(second.ok, true);
  assert.notEqual(first.pin, second.pin);
  const retired = await host.call("quiz:pin:check", { pin: first.pin });
  assert.equal(retired.ok, false);
  const ended = await host.call("quiz:host:create", { subjectId: 107, hostName: "Teacher", createAttemptId: ATTEMPT, createAttemptReplay: true });
  assert.equal(ended.ok, false);
  assert.equal(ended.attempt, "superseded");
  const live = await host.call("quiz:pin:check", { pin: second.pin });
  assert.equal(live.ok, true);
  harness.dispose();
});

test("a failed attempt is consumed and a replay after restart does not create a room", async () => {
  const harness = loadQuizServer();
  const host = harness.connect({ uid: 7, username: "Teacher" });
  const failed = await host.call("quiz:host:create", { subjectId: 404, hostName: "Teacher", createAttemptId: ATTEMPT });
  assert.equal(failed.ok, false);
  harness.addSubject(404, 7, playableRows(5));
  const retry = await host.call("quiz:host:create", { subjectId: 404, hostName: "Teacher", createAttemptId: ATTEMPT, createAttemptReplay: true });
  assert.equal(retry.ok, false);
  assert.equal(retry.attempt, "rejected");
  harness.dispose();

  const restarted = loadQuizServer();
  restarted.addSubject(107, 7, playableRows(5));
  const again = await restarted.connect({ uid: 7, username: "Teacher" }).call("quiz:host:create", {
    subjectId: 107,
    hostName: "Teacher",
    createAttemptId: ATTEMPT,
    createAttemptReplay: true,
  });
  assert.equal(again.ok, false);
  assert.equal(again.attempt, "unknown");
  restarted.dispose();
});

test("a create attempt from another account is rejected and the room stays", async () => {
  const harness = loadQuizServer();
  harness.addSubject(107, 7, playableRows(5));
  const host = harness.connect({ uid: 7, username: "Teacher" });
  const created = await host.call("quiz:host:create", { subjectId: 107, hostName: "Teacher", createAttemptId: ATTEMPT });
  const mismatch = await harness.connect({ uid: 8, username: "Other" }).call("quiz:host:create", {
    subjectId: 107,
    hostName: "Other",
    createAttemptId: ATTEMPT,
    createAttemptReplay: true,
  });
  assert.equal(mismatch.ok, false);
  assert.equal(mismatch.attempt, "mismatch");
  assert.equal((await host.call("quiz:pin:check", { pin: created.pin })).ok, true);
  harness.dispose();
});

test("a stalled subject load holds only its own host's lane", async () => {
  const harness = loadQuizServer();
  harness.addSubject(201, 11, playableRows(5));
  harness.addSubject(202, 12, playableRows(5));
  const release = harness.stallSubject(201);

  const stalledHost = harness.connect({ uid: 11, username: "Teacher A" });
  const otherHost = harness.connect({ uid: 12, username: "Teacher B" });

  const stalled = stalledHost.call("quiz:host:create", {
    subjectId: 201,
    hostName: "Teacher A",
    createAttemptId: ATTEMPT,
  });
  const other = await otherHost.call("quiz:host:create", {
    subjectId: 202,
    hostName: "Teacher B",
    createAttemptId: OTHER,
  });

  assert.equal(other.ok, true);
  assert.equal(String(other.pin).length, 6);

  release();
  const first = await stalled;
  assert.equal(first.ok, true);
  assert.notEqual(first.pin, other.pin);
  harness.dispose();
});
