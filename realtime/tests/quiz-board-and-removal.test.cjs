"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { loadQuizServer, startedRoom } = require("./support/quiz-server-harness.cjs");

const REMOVED = "Boshlovchi sizni sessiyadan chiqardi.";

async function withServer(run) {
  const harness = loadQuizServer();
  try {
    await run(harness);
  } finally {
    harness.dispose();
  }
}

function board(state) {
  return state.players.map((player) => [
    player.nickname,
    player.score,
    player.correctCount,
    player.answerCount,
    player.avgResponseMs,
    player.rank,
  ]);
}

test("player states keep the previous standings until the result", () =>
  withServer(async (harness) => {
    const { host, player: first, pin } = await startedRoom(harness);
    const second = harness.connect({});
    assert.equal((await second.call("quiz:player:join", { pin, nickname: "Second" })).ok, true);
    assert.equal((await host.call("quiz:host:start", {})).ok, true);
    const opening = board(first.lastState());
    const options = host.lastState().question.options;
    const correct = options.findIndex((text) => text.startsWith("A"));

    harness.advance(1000);
    assert.equal((await second.call("quiz:player:answer", { optionIndex: correct })).ok, true);

    assert.equal(first.lastState().status, "question");
    assert.deepEqual(board(first.lastState()), opening);
    assert.deepEqual(board(second.lastState()), opening);
    assert.equal(host.lastState().players[0].nickname, "Second");
    assert.ok(host.lastState().players[0].score > 0);

    assert.equal((await first.call("quiz:player:answer", { optionIndex: 1 - correct })).ok, true);
    const result = first.lastState();
    assert.equal(result.status, "question_result");
    assert.equal(result.players[0].nickname, "Second");
    assert.equal(result.players[0].correctCount, 1);
    assert.equal(result.players[1].answerCount, 1);
  }));

async function lobbyWithRemoved(harness, identity) {
  harness.addSubject(107, 7);
  const host = harness.connect({ uid: 7 });
  const created = await host.call("quiz:host:create", { subjectId: 107, hostName: "Teacher" });
  const removed = harness.connect(identity);
  const joined = await removed.call("quiz:player:join", { pin: created.pin, nickname: "Pupil" });
  assert.equal(
    (await host.call("quiz:host:kick", { participantId: joined.participantId })).ok,
    true,
  );
  return { removed, pin: created.pin };
}

test("a removed guest session is refused at the pin check and at join", () =>
  withServer(async (harness) => {
    const { removed, pin } = await lobbyWithRemoved(harness, {});
    const checked = await removed.call("quiz:pin:check", { pin });
    const joined = await removed.call("quiz:player:join", { pin, nickname: "Again" });
    assert.equal(checked.error, REMOVED);
    assert.equal(joined.ok, false);
    assert.equal(joined.error, REMOVED);
  }));

test("a removed account is refused from another session", () =>
  withServer(async (harness) => {
    const { pin } = await lobbyWithRemoved(harness, { uid: 9, sid: "first" });
    const again = harness.connect({ uid: 9, sid: "second" });
    const joined = await again.call("quiz:player:join", { pin, nickname: "Again" });
    assert.equal(joined.ok, false);
    assert.equal(joined.error, REMOVED);
  }));

test("another player at the same address still joins after a removal", () =>
  withServer(async (harness) => {
    const { pin } = await lobbyWithRemoved(harness, {});
    const other = harness.connect({});
    assert.equal((await other.call("quiz:player:join", { pin, nickname: "Other" })).ok, true);
  }));
