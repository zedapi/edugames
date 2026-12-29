"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { openMatch, started, withServer, rightIndex, savedResults } = require("./room.cjs");

test("7: no question exists before startsAt, after start, rematch and resume (G-08)", withServer(async (harness) => {
  const match = await openMatch(harness, { timeLimitSec: 60 });
  await match.join();

  async function countdown(why, begin) {
    const questions = harness.emitted.filter((entry) => entry.event === "game:question").length;
    await begin();
    await harness.settle();
    const startsAt = harness.clock.now + 3000;
    assert.deepEqual(match.toRoom("match:countdown").at(-1), { matchId: match.state().matchId, startsAt, why });
    assert.deepEqual(
      [match.state().status, match.state().phase, match.state().startsAt, match.state().endsAt],
      ["active", "countdown", startsAt, null],
    );
    assert.equal(match.state().spectatorQuestion, null);
    harness.elapse(2999);
    await match.clients.host.call("room:sync", {});
    assert.equal(harness.emitted.filter((entry) => entry.event === "game:question").length, questions);
    assert.equal((await match.press("host")).error_code, "match_not_active");
    harness.elapse(1);
    assert.equal(harness.emitted.filter((entry) => entry.event === "game:question").length, questions + 2);
    assert.equal(match.state().phase, "play");
  }

  await countdown("start", () => match.clients.host.call("room:start", {}));
  const { startsAt } = match.state();
  assert.equal(match.state().endsAt, startsAt + 60000);
  match.drop("guest");
  await countdown("resume", async () => match.back("guest"));
  harness.elapse(70000);
  assert.equal(match.state().status, "finished");
  await countdown("rematch", () => match.rematch());
}));

test("CR-04: the seconds sent are the whole time before the first question and what is left in every stop after it", withServer(async (harness) => {
  const match = await openMatch(harness, { timeLimitSec: 60 });
  const seconds = () => match.state().remainingSec;
  assert.equal(match.created.state.remainingSec, 60);
  await match.join();
  assert.deepEqual([match.state().status, seconds()], ["ready", 60]);
  await match.clients.host.call("room:start", {});
  assert.deepEqual([match.state().phase, match.state().endsAt, seconds()], ["countdown", null, 60]);
  harness.elapse(13000);
  await match.turn("host", true);
  await match.turn("guest", true);

  const { token } = await match.clients.host.call("room:watch:create", {});
  match.drop("guest");
  const viewer = harness.connect({ uid: 11, sid: "viewer-session" });
  const seen = (await viewer.call("room:watch:join", { token })).state;
  assert.deepEqual([seen.status, seen.endsAt, seen.remainingSec], ["paused", null, 50]);
  match.back("guest");
  await harness.settle();
  assert.deepEqual([match.state().phase, seconds()], ["countdown", 50]);
  harness.elapse(3000);
  harness.elapse(match.state().endsAt - harness.clock.now + 250);
  assert.equal(match.state().phase, "tiebreak");
  match.drop("guest");
  assert.deepEqual([match.state().status, match.state().endsAt, seconds()], ["paused", null, 0]);
}));

test("8: a blocked process loses no time (G-09)", withServer(async (harness) => {
  const match = await started(harness);
  harness.advance(5000);
  harness.tick(1000);
  assert.deepEqual(match.toRoom("game:tick").at(-1), { remainingSec: 55, matchId: match.state().matchId });
  assert.equal(match.state().endsAt - harness.clock.now, 55000);
  assert.equal((await match.clients.host.call("room:sync", {})).state.remainingSec, 55);
}));

test("8: an answer 200 ms after the end counts, one 300 ms after does not (G-09)", withServer(async (harness) => {
  const match = await started(harness);
  await match.turn("host", true);
  harness.elapse(match.state().endsAt - harness.clock.now + 200);
  assert.equal(match.state().status, "active");
  await match.answer("guest", false);
  harness.advance(100);
  assert.equal((await match.press("host")).error_code, "time_over");
  harness.runDueTimeouts();
  assert.equal((await match.press("host")).error_code, "time_over");
}));

test("9: a match without a limit ends 120 s after the last answer, a pause not counted (G-10)", withServer(async (harness) => {
  const match = await started(harness, { timeLimitSec: 0 });
  harness.elapse(100000);
  await match.answer("host", true);
  harness.elapse(100000);
  match.drop("guest");
  harness.elapse(30000);
  match.back("guest");
  harness.elapse(3000);
  harness.elapse(19999);
  assert.equal(match.state().status, "active");
  harness.elapse(1);
  assert.deepEqual([match.state().finishReason, match.state().winner], ["idle", "host"]);
  assert.equal(match.toRoom("match:countdown").length, 2);
}));

test("9: with nobody answering an idle match is a draw without a deciding question (G-10)", withServer(async (harness) => {
  const match = await started(harness, { timeLimitSec: 0 });
  harness.elapse(120000);
  assert.deepEqual([match.state().finishReason, match.state().winner], ["idle", "draw"]);
}));

test("the state carries the moments of its phase (E-04)", withServer(async (harness) => {
  const match = await openMatch(harness);
  const moments = () => {
    const { status, phase, startsAt, endsAt, pausedUntil, matchId } = match.state();
    return [status, phase, startsAt, endsAt, pausedUntil, matchId === null];
  };
  await match.join();
  assert.deepEqual(moments(), ["ready", null, null, null, null, true]);
  assert.equal(match.state().serverNow, harness.clock.now);
  assert.equal(match.state().stepsToWin, 6);
  await match.start();
  assert.equal(match.state().phase, "play");
  assert.equal(match.question("host").matchId, match.state().matchId);
  assert.equal(match.question("host").total, match.state().players.host.total);
  await match.answer("host", false);
  const { host, guest } = match.state().players;
  assert.deepEqual([host.answered, host.wrong, host.away, guest.answered], [1, 1, false, 0]);
  match.drop("guest");
  assert.deepEqual(moments(), ["paused", null, null, null, harness.clock.now + 45000, false]);
  assert.equal(match.state().players.guest.away, true);
  assert.equal(match.state().remainingSec, 60);
  assert.equal((await match.press("host")).error_code, "match_paused");
  assert.equal((await match.press("host", { matchId: "old" })).error_code, "match_mismatch");
  assert.equal((await match.press("host", { matchId: undefined })).error_code, "match_mismatch");
}));

test("the bot's countdown begins with the room, and its answers wait, read and obey nextAt (G-08, G-12)", withServer(async (harness) => {
  const bot = { minDelayMs: 2000, maxDelayMs: 2000, jitterMs: 0, hesitationChance: 0, accuracy: 0.2, streakRecovery: 0 };
  const match = await openMatch(harness, { bot });
  assert.deepEqual([match.created.state.status, match.created.state.phase], ["active", "countdown"]);
  await harness.settle();
  assert.equal(harness.roomUpserts().length, 1);
  assert.notEqual(harness.lastRoomUpsert().started_at, null);
  harness.elapse(3000);
  const opened = harness.clock.now;
  harness.elapse(1999);
  assert.equal(match.state().players.guest.answered, 0);
  harness.elapse(1);
  const first = match.state().players.guest;
  assert.equal(first.answered, 1);
  assert.equal(harness.clock.now, opened + 2000);
  harness.elapse(first.nextAt - harness.clock.now + 1999);
  assert.equal(match.state().players.guest.answered, 1);
  harness.elapse(1);
  assert.equal(match.state().players.guest.answered, 2);
}));

test("sync answers with the time of the server, to the asking side alone, also without a seat (E-05)", withServer(async (harness) => {
  const stranger = harness.connect({ uid: 11 });
  const refused = await stranger.call("room:sync", {});
  assert.deepEqual([refused.error_code, refused.serverNow], ["not_in_room", harness.clock.now]);
  const match = await started(harness);
  const from = harness.emitted.length;
  const reply = await match.clients.guest.call("room:sync", {});
  assert.deepEqual([reply.ok, reply.side, reply.serverNow], [true, "guest", harness.clock.now]);
  assert.deepEqual(new Set(harness.emitted.slice(from).map((entry) => entry.to)), new Set([match.clients.guest.id]));
}));

test("the list of sets says which generated maths is widened (G-11 b)", withServer(async (harness) => {
  const reply = await harness.connect({ uid: 7 }).call("host:subjects:list", {});
  assert.deepEqual(reply.mathWidened, [{ operation: "/", difficulty: "1" }]);
}));

for (const [offset, counted] of [[-1, true], [0, true], [1, true], [200, true], [249, true], [250, false], [251, false], [300, false]]) {
  test("8: an answer " + offset + " ms from the end " + (counted ? "counts" : "does not") + ", with one ending, one message and one write (G-09)", withServer(async (harness) => {
    const match = await started(harness);
    await match.turn("host", true);
    for (let turn = 0; turn < 3; turn += 1) await match.turn("guest", true);
    match.next("host");
    const target = match.state().endsAt + offset;
    harness.elapse(target - harness.clock.now);
    const questions = match.sent("host", "game:question").length;
    const reply = await match.press("host", { optionIndex: rightIndex(match.question("host")) });
    assert.equal(reply.ok, counted, reply.error_code);
    if (!counted) assert.equal(reply.error_code, "time_over");
    harness.elapse(30000);
    await harness.settle();
    assert.equal(match.sent("host", "game:question").length, questions);
    assert.equal(match.toRoom("game:ended").length, 1);
    assert.equal(match.sent("host", "game:ended").length, 1);
  }));
}

test("8: two answers in the same tick at the end give one ending, one message and one write", withServer(async (harness) => {
  const match = await started(harness, { set: true, timeLimitSec: 60 });
  await match.turn("host", true);
  harness.elapse(match.state().endsAt + 100 - harness.clock.now);
  const answers = await Promise.all([match.answer("guest", false), match.answer("host", false)]);
  assert.deepEqual(answers.map((reply) => reply.ok), [true, true]);
  harness.elapse(1000);
  await harness.settle();
  assert.equal(match.toRoom("game:ended").length, 1);
  assert.equal(savedResults(harness).length, 1);
}));

test("8: an answer that arrives after the process was blocked for 5 s gives one ending and one write", withServer(async (harness) => {
  const match = await started(harness);
  await match.turn("host", true);
  harness.elapse(match.state().endsAt - 1000 - harness.clock.now);
  harness.advance(5000);
  assert.equal((await match.press("guest")).error_code, "time_over");
  harness.runDueTimeouts();
  assert.equal((await match.press("guest")).error_code, "time_over");
  await harness.settle();
  assert.deepEqual([match.state().finishReason, match.state().winner], ["time", "host"]);
  assert.equal(match.toRoom("game:ended").length, 1);
  assert.equal(savedResults(harness).length, 1);
}));

test("8: no pause starts after the end, and the match ends on its timer (G-09)", withServer(async (harness) => {
  const match = await started(harness);
  await match.turn("host", true);
  harness.elapse(match.state().endsAt - harness.clock.now - 250);
  match.drop("guest");
  assert.deepEqual([match.state().status, match.state().pausedUntil], ["active", null]);
  harness.elapse(500);
  assert.deepEqual([match.state().status, match.state().finishReason, match.state().winner], ["finished", "time", "host"]);
}));

test("5: a drop during a countdown cancels it and pauses (G-08)", withServer(async (harness) => {
  const match = await openMatch(harness);
  await match.join();
  assert.equal((await match.clients.host.call("room:start", {})).ok, true);
  harness.elapse(1000);
  match.drop("guest");
  assert.deepEqual([match.state().status, match.state().startsAt], ["paused", null]);
  harness.elapse(5000);
  assert.equal(harness.emitted.some((entry) => entry.event === "game:question"), false);
  match.back("guest");
  assert.equal(match.toRoom("match:countdown").at(-1).why, "start");
}));

test("E-04: every event of a match carries its matchId, and the set carries its language (W-04)", withServer(async (harness) => {
  const match = await started(harness, { set: true });
  await match.answer("host", true);
  harness.tick(1000);
  assert.equal((await match.clients.host.call("room:leave", {})).ok, true);
  const names = ["match:countdown", "game:question", "game:answer:self", "game:answer:opponent", "game:tick", "game:ended"];
  for (const name of names) {
    const found = harness.emitted.filter((entry) => entry.event === name);
    assert.ok(found.length, name);
    assert.ok(found.every((entry) => entry.payload.matchId === match.state().matchId), name);
  }
  assert.equal(typeof match.state().subject.language, "string");
  assert.notEqual(match.state().subject.language, "");
}));

test("8: a wait that runs out after the end deals no new question (G-09)", withServer(async (harness) => {
  const match = await started(harness);
  harness.elapse(match.state().endsAt - harness.clock.now - 600);
  await match.answer("host", true);
  const questions = match.sent("host", "game:question").length;
  harness.elapse(700);
  assert.equal(match.state().status, "active");
  assert.equal(match.sent("host", "game:question").length, questions);
}));
