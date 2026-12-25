"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { storeQuizResult } = require("../lib/quiz-result-store.cjs");
const { fakeDatabase } = require("./support/fake-quiz-db.cjs");
const { loadQuizServer, playableRows } = require("./support/quiz-server-harness.cjs");

const AUTHOR = 987654321;

async function hostedLesson(harness, hostUid) {
  harness.addSubject(3, AUTHOR, playableRows(5), "public");
  const replies = [];
  const call = async (client, event, payload) => {
    const reply = await client.call(event, payload);
    replies.push(reply);
    return reply;
  };
  const host = harness.connect({ uid: hostUid });
  const created = await call(host, "quiz:host:create", { subjectId: 3, hostName: "Teacher" });
  assert.equal(created.ok, true);
  const player = harness.connect({});
  assert.equal((await call(player, "quiz:player:join", { pin: created.pin, nickname: "Pupil" })).ok, true);
  assert.equal((await call(host, "quiz:host:start", {})).ok, true);
  assert.equal((await call(player, "quiz:player:answer", { questionIndex: 1, optionIndex: 0 })).ok, true);

  return { host, player, call, replies };
}

async function finishedResult(harness, hostUid) {
  harness.makeLogDirectory();
  const lesson = await hostedLesson(harness, hostUid);
  assert.equal((await lesson.call(lesson.host, "quiz:host:end", {})).ok, true);
  harness.raise("uncaughtException", new Error("unexpected"));

  return harness.unsavedResults()[0].payload;
}

for (const [name, hostUid, stored] of [["another teacher", 8, true], ["its author", AUTHOR, false]]) {
  test("a lesson hosted by " + name + (stored ? " is kept" : " is dropped") + " when the question set is deleted", async () => {
    const harness = loadQuizServer();
    try {
      const result = await finishedResult(harness, hostUid);
      assert.equal(result.room.host_user_id, hostUid);
      assert.equal(result.room.subject_owner_id, 987654321);
      assert.equal(result.stats[0].question_text_snapshot.startsWith("Question "), true);
      assert.equal(JSON.parse(result.stats[0].question_options_snapshot).length, 2);

      const db = fakeDatabase();
      db.deletedSubjects.add(3);
      assert.equal((await storeQuizResult(db.connection(), result)).stored, stored);
      assert.equal(db.rooms.length, stored ? 1 : 0);
    } finally {
      harness.dispose();
    }
  });
}

test("no reply or event of a lesson names the author of the question set", async () => {
  const harness = loadQuizServer();
  try {
    const lesson = await hostedLesson(harness, 8);
    for (const client of [lesson.player, lesson.host]) {
      for (const event of client.events().filter((name) => name.startsWith("quiz:"))) {
        await lesson.call(client, event, {});
      }
    }
    await harness.settle();

    assert.ok(harness.emitted.some((entry) => entry.event === "quiz:state"));
    assert.ok(!JSON.stringify([lesson.replies, harness.emitted]).includes("987654321"));
    assert.doesNotMatch(JSON.stringify([lesson.replies, harness.emitted]), /owner/i);
  } finally {
    harness.dispose();
  }
});
