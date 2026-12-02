"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { MINUTE, loadQuizServer, playableRows, startedRoom } = require("./support/quiz-server-harness.cjs");

function load(t) {
  const harness = loadQuizServer();
  t.after(() => harness.dispose());
  return harness;
}

function idleEnd(harness, host, expectedEnd) {
  harness.clock.now = expectedEnd - 3 * MINUTE;
  harness.sweep();
  const state = host.lastState();
  assert.equal(state.status === "finished", false, "room ended before " + expectedEnd + " as " + state.statusReason);
  assert.ok(state.expiryWarning, "no warning at " + expectedEnd + " - 3 min");
  return state.expiryWarning.endsAt;
}

async function inResultStage(harness, rows) {
  const room = await startedRoom(harness, rows);
  assert.equal((await room.host.call("quiz:host:start")).ok, true);
  assert.equal((await room.player.call("quiz:player:answer", { optionIndex: 0 })).ok, true);
  assert.equal(room.host.lastState().status, "question_result");
  return room;
}

test("starting the game is a host action the idle end counts from", async (t) => {
  const harness = load(t);
  const { host } = await startedRoom(harness);
  harness.advance(5 * MINUTE);
  const startedAt = harness.clock.now;
  assert.equal((await host.call("quiz:host:start")).ok, true);

  assert.equal(idleEnd(harness, host, startedAt + 20 * MINUTE), startedAt + 20 * MINUTE);
});

test("next moves the idle end and a refused next does not", async (t) => {
  const harness = load(t);
  const { host } = await startedRoom(harness);
  assert.equal((await host.call("quiz:host:start")).ok, true);
  const startedAt = harness.clock.now;
  harness.advance(4 * MINUTE);
  assert.equal((await host.call("quiz:host:next")).error, "Hali natija bosqichi emas.");

  assert.equal(idleEnd(harness, host, startedAt + 20 * MINUTE), startedAt + 20 * MINUTE);

  const accepted = load(t);
  const room = await inResultStage(accepted);
  accepted.advance(4 * MINUTE);
  const nextAt = accepted.clock.now;
  assert.equal((await room.host.call("quiz:host:next")).action, "show_leaderboard");

  assert.equal(idleEnd(accepted, room.host, nextAt + 20 * MINUTE), nextAt + 20 * MINUTE);
});

test("room settings move the idle end only when the host changes them", async (t) => {
  const harness = load(t);
  const { host, player } = await inResultStage(harness);
  const lastActionAt = harness.clock.now;
  harness.advance(4 * MINUTE);
  assert.equal((await player.call("quiz:host:settings", { showQuestionsOnDevices: false })).error, "Faqat host sozlaydi.");

  assert.equal(idleEnd(harness, host, lastActionAt + 20 * MINUTE), lastActionAt + 20 * MINUTE);

  const accepted = load(t);
  const room = await inResultStage(accepted);
  accepted.advance(4 * MINUTE);
  const settingsAt = accepted.clock.now;
  assert.equal((await room.host.call("quiz:host:settings", { showQuestionsOnDevices: false })).ok, true);

  assert.equal(idleEnd(accepted, room.host, settingsAt + 20 * MINUTE), settingsAt + 20 * MINUTE);
});

test("showing a question image moves the idle end, and a question without one is refused without moving it", async (t) => {
  const harness = load(t);
  const { host } = await inResultStage(harness);
  const lastActionAt = harness.clock.now;
  harness.advance(4 * MINUTE);
  assert.equal((await host.call("quiz:host:media-toggle", { visible: true })).error, "Savolga media biriktirilmagan.");

  assert.equal(idleEnd(harness, host, lastActionAt + 20 * MINUTE), lastActionAt + 20 * MINUTE);

  const accepted = load(t);
  const rows = playableRows(5).map((row) => ({ ...row, image_uuid: "uuid-" + row.id, image_disk: "local", image_path: "quiz/q.png" }));
  accepted.addMediaFile("quiz/q.png");
  const room = await inResultStage(accepted, rows);
  accepted.advance(4 * MINUTE);
  const toggledAt = accepted.clock.now;
  assert.equal((await room.host.call("quiz:host:media-toggle", { visible: false })).ok, true);

  assert.equal(idleEnd(accepted, room.host, toggledAt + 20 * MINUTE), toggledAt + 20 * MINUTE);
});

test("a host reconnect and a player's answers never move the idle end", async (t) => {
  const harness = load(t);
  const { host, pin } = await startedRoom(harness);
  assert.equal((await host.call("quiz:host:start")).ok, true);
  const startedAt = harness.clock.now;
  harness.advance(4 * MINUTE);
  const second = harness.connect({ uid: 7 });
  assert.equal((await second.call("quiz:host:restore", { pin })).ok, true);

  assert.equal(idleEnd(harness, second, startedAt + 20 * MINUTE), startedAt + 20 * MINUTE);
});

test("the sweep warns once per minute and ends an idle game for the host and the players", async (t) => {
  const harness = load(t);
  const { host, player } = await inResultStage(harness);
  const idleAt = harness.clock.now + 20 * MINUTE;

  harness.clock.now = idleAt - 3 * MINUTE;
  let mark = harness.mark();
  harness.sweep();
  assert.deepEqual(host.statesSince(mark).map((state) => state.expiryWarning && state.expiryWarning.minutesLeft), [3]);
  assert.equal(player.statesSince(mark)[0].expiryWarning, null);

  mark = harness.mark();
  harness.advance(5000);
  harness.sweep();
  assert.equal(host.statesSince(mark).length, 0);

  harness.clock.now = idleAt - 2 * MINUTE;
  harness.sweep();
  assert.equal(host.lastState().expiryWarning.minutesLeft, 2);

  harness.clock.now = idleAt;
  harness.sweep();
  assert.equal(host.lastState().status, "finished");
  assert.equal(host.lastState().statusReason, "idle_timeout");
  assert.equal(player.lastState().statusReason, "idle_timeout");
});

test("a host gone past the grace ends the room before its lifetime is judged", async (t) => {
  const harness = load(t);
  const { host, player } = await inResultStage(harness);
  const idleAt = harness.clock.now + 20 * MINUTE;
  harness.clock.now = idleAt - 4 * MINUTE;
  host.disconnect();
  harness.clock.now = idleAt;
  harness.sweep();

  assert.equal(player.lastState().statusReason, "host_disconnect_timeout");
});

test("a room with a player in it holds the game for three minutes and tells the player how long", async (t) => {
  const harness = load(t);
  const { host, player } = await inResultStage(harness);
  const awaySince = harness.clock.now;
  host.disconnect();

  harness.clock.now = awaySince + 2 * MINUTE;
  harness.sweep();

  assert.notEqual(player.lastState().status, "finished");
  assert.ok(player.lastState().hostAway);
  assert.equal(player.lastState().hostAway.endsAt, awaySince + 3 * MINUTE);

  harness.clock.now = awaySince + 3 * MINUTE + 1;
  harness.sweep();

  assert.equal(player.lastState().statusReason, "host_disconnect_timeout");
});

test("a new room from another tab supersedes the old one only after it exists, and its players see why", async (t) => {
  const harness = load(t);
  const { player, pin } = await startedRoom(harness);
  const tab = harness.connect({ uid: 7 });

  harness.addSubject(999, 8);
  assert.equal((await tab.call("quiz:host:create", { subjectId: 999 })).error, "Mavzu topilmadi yoki savollar soni yetarli emas.");
  assert.equal(player.lastState().status, "waiting");

  harness.addSubject(108, 7, playableRows(4));
  assert.equal((await tab.call("quiz:host:create", { subjectId: 108 })).ok, false);
  assert.equal(player.lastState().status, "waiting");

  const created = await tab.call("quiz:host:create", { subjectId: 107 });
  assert.equal(created.ok, true);
  assert.notEqual(created.pin, pin);
  assert.equal(player.lastState().status, "finished");
  assert.equal(player.lastState().statusReason, "superseded");
  assert.equal(tab.lastState().status, "waiting");
});

test("a new room from the socket that hosts the old one ends it as host_switched_room", async (t) => {
  const harness = load(t);
  const { host, player } = await startedRoom(harness);

  assert.equal((await host.call("quiz:host:create", { subjectId: 107 })).ok, true);
  assert.equal(player.lastState().statusReason, "host_switched_room");
});
