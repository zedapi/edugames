"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { loadGameServer, waitingRoom } = require("./support/game-server-harness.cjs");

const GRACE_MS = 45 * 1000;

async function pausedRoom(harness) {
  const { host, code } = await waitingRoom(harness);
  const guest = harness.connect({ uid: 9, sid: "guest-session" });
  assert.equal((await guest.call("room:join", { code, teamName: "Guest" })).ok, true);
  assert.equal((await host.call("room:start", {})).ok, true);
  await harness.settle();
  guest.drop();
  return { host };
}

function returningGuest(harness) {
  return harness.connect({ uid: 9, sid: "guest-session" });
}

async function stateOf(client) {
  return (await client.call("room:sync", {})).state;
}

async function withServer(run) {
  const harness = loadGameServer();
  try {
    await run(harness);
  } finally {
    harness.dispose();
  }
}

test("a pause goes on by itself once both sides are back, after the countdown", () =>
  withServer(async (harness) => {
    const { host } = await pausedRoom(harness);
    const paused = await stateOf(host);
    assert.equal(paused.status, "paused");
    assert.equal(paused.pausedUntil, harness.clock.now + GRACE_MS);

    returningGuest(harness);
    const counting = await stateOf(host);
    assert.deepEqual([counting.status, counting.phase], ["active", "countdown"]);
    assert.equal(counting.startsAt, harness.clock.now + 3000);
    assert.equal(counting.pausedUntil, null);

    harness.elapse(3000);
    const resumed = await stateOf(host);
    assert.deepEqual([resumed.status, resumed.phase], ["active", "play"]);
    assert.equal(resumed.winner, "");
    assert.equal(resumed.players.host.score, paused.players.host.score);
    assert.equal(resumed.players.guest.score, paused.players.guest.score);
  }));

test("attaching again does not push the countdown back", () =>
  withServer(async (harness) => {
    const { host } = await pausedRoom(harness);
    returningGuest(harness);
    const { startsAt } = await stateOf(host);
    harness.advance(2000);
    returningGuest(harness);
    assert.equal((await stateOf(host)).startsAt, startsAt);
    harness.elapse(1000);
    assert.equal((await stateOf(host)).phase, "play");
  }));

test("a side that leaves again during the countdown pauses again", () =>
  withServer(async (harness) => {
    const { host } = await pausedRoom(harness);
    returningGuest(harness).drop();
    harness.advance(10000);
    harness.runDueTimeouts();
    const state = await stateOf(host);
    assert.deepEqual([state.status, state.phase, state.startsAt], ["paused", null, null]);
  }));

async function finishedMatch(harness) {
  const { host, code } = await waitingRoom(harness);
  const guest = harness.connect({ uid: 9 });
  assert.equal((await guest.call("room:join", { code, teamName: "Guest" })).ok, true);
  assert.equal((await host.call("room:start", {})).ok, true);
  harness.elapse(70000);
  await harness.settle();
  assert.equal((await stateOf(host)).status, "finished");
  return { host, guest, code };
}

test("a second rematch request is refused while the first one waits", () =>
  withServer(async (harness) => {
    const { host, guest } = await finishedMatch(harness);
    guest.mute();
    assert.equal((await host.call("room:rematch:offer", {})).ok, true);
    const first = guest.call("room:rematch:accept", {});
    const second = await host.call("room:rematch:offer", {});
    assert.deepEqual([second.ok, second.error_code], [false, "match_in_progress"]);
    harness.elapse(2000);
    assert.equal((await first).error_code, "opponent_offline");
  }));

test("a rematch does not start when the guest leaves during the wait", () =>
  withServer(async (harness) => {
    const { host, guest, code } = await finishedMatch(harness);
    host.mute();
    assert.equal((await host.call("room:rematch:offer", {})).ok, true);
    const pending = guest.call("room:rematch:accept", {});
    guest.drop();
    harness.elapse(2000);
    assert.equal((await pending).ok, false);
    const last = harness.emitted.filter((entry) => entry.to === code && entry.event === "room:state").at(-1);
    assert.deepEqual([last.payload.status, last.payload.rematch], ["finished", null]);
  }));

async function withSubjectFetch(run) {
  const original = globalThis.fetch;
  globalThis.fetch = async () => ({
    ok: true,
    async json() {
      return {
        subject: { id: 3, name: "Subject", language: "uz" },
        questions: [1, 2].map((id) => ({
          id,
          question_text: "Question " + id,
          options: ["yes", "no"],
          correct: "yes",
        })),
      };
    },
  });
  try {
    await withServer(run);
  } finally {
    globalThis.fetch = original;
  }
}

const SUBJECT_ROOM = {
  mode: "subject",
  subjectId: 3,
  visibility: "private",
  teamName: "Host",
  timeLimitSec: 60,
};

function createdRooms(harness) {
  return new Set(harness.roomUpserts().map((row) => row.room_code)).size;
}

function openRooms(harness) {
  const rooms = new Map(harness.roomUpserts().map((row) => [row.room_code, row.status]));
  return Array.from(rooms.values()).filter((status) => status !== "closed").length;
}

test("two create requests that overlap leave one room open", () =>
  withSubjectFetch(async (harness) => {
    const host = harness.connect({ uid: 7 });
    const replies = await Promise.all([
      host.call("room:create", SUBJECT_ROOM),
      host.call("room:create", SUBJECT_ROOM),
    ]);
    await harness.settle();
    assert.deepEqual(replies.map((reply) => reply.ok), [true, true]);
    assert.equal(openRooms(harness), 1);
  }));

test("two sockets of one session that create at once leave one room open", () =>
  withSubjectFetch(async (harness) => {
    const first = harness.connect({ uid: 7, sid: "one" });
    const second = harness.connect({ uid: 7, sid: "one" });
    const replies = await Promise.all([
      first.call("room:create", SUBJECT_ROOM),
      second.call("room:create", SUBJECT_ROOM),
    ]);
    await harness.settle();
    assert.deepEqual(replies.map((reply) => reply.ok), [true, true]);
    assert.equal(openRooms(harness), 1);
  }));

test("a socket that closes while the set loads gets no room", () =>
  withSubjectFetch(async (harness) => {
    const host = harness.connect({ uid: 7 });
    const pending = host.call("room:create", SUBJECT_ROOM);
    host.drop();
    assert.equal((await pending).ok, false);
    await harness.settle();
    assert.equal(createdRooms(harness), 0);
  }));


test("the host account cannot take the guest seat by code", () =>
  withServer(async (harness) => {
    const { code } = await waitingRoom(harness);
    const second = harness.connect({ uid: 7 });
    const reply = await second.call("room:join", { code, teamName: "Guest" });
    assert.equal(reply.ok, false);
    assert.equal(reply.error_code, "same_account");
  }));

test("the host account cannot take the guest seat by invite", () =>
  withServer(async (harness) => {
    const { host } = await waitingRoom(harness);
    const invite = await host.call("room:invite:create", {});
    assert.equal(invite.ok, true);
    const second = harness.connect({ uid: 7 });
    const reply = await second.call("room:joinByInvite", { token: invite.token, teamName: "Guest" });
    assert.equal(reply.ok, false);
    assert.equal(reply.error_code, "same_account");
  }));

test("a guest at the same address as the host still takes the seat", () =>
  withServer(async (harness) => {
    const { code } = await waitingRoom(harness);
    const guest = harness.connect({ ip: "203.0.113.10" });
    assert.equal((await guest.call("room:join", { code, teamName: "Guest" })).ok, true);
  }));
