"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { loadGameServer, waitingRoom } = require("./support/game-server-harness.cjs");

async function startedMatch(harness) {
  const { host, code } = await waitingRoom(harness);
  const guest = harness.connect({ uid: 9 });
  assert.equal((await guest.call("room:join", { code, teamName: "Guest" })).ok, true);
  assert.equal((await host.call("room:start", {})).ok, true);
  await harness.settle();
  return { host, guest, code };
}

function resolveRoom(harness, code) {
  return harness.connect({ uid: 11 }).call("room:resolve", { code });
}

test("a delayed guest disconnect cannot clear the finished room's guest identity", async () => {
  const harness = loadGameServer();
  try {
    const { host, guest } = await startedMatch(harness);
    const startedRoom = harness.lastRoomUpsert();
    assert.ok(startedRoom.guest_identity);

    guest.drop();
    assert.equal((await host.call("room:leave", {})).ok, true);
    await harness.settle();
    assert.equal(harness.lastRoomUpsert().status, "finished");

    assert.equal(harness.runOldestTimeout(), true);
    await harness.settle();
    assert.equal(harness.runOldestTimeout(), true);
    await harness.settle();

    const savedRoom = harness.lastRoomUpsert();
    assert.equal(savedRoom.status, "finished");
    assert.equal(savedRoom.guest_identity, startedRoom.guest_identity);
    assert.equal(savedRoom.guest_user_id, startedRoom.guest_user_id);
    assert.equal(savedRoom.guest_name, startedRoom.guest_name);
  } finally {
    harness.dispose();
  }
});

test("both players dropping leaves the finished room's guest identity intact", async () => {
  const harness = loadGameServer();
  try {
    const { host, guest } = await startedMatch(harness);
    const startedRoom = harness.lastRoomUpsert();
    assert.ok(startedRoom.guest_identity);

    host.drop();
    guest.drop();
    await harness.settle();

    assert.equal(harness.runOldestTimeout(), true);
    await harness.settle();
    assert.equal(harness.lastRoomUpsert().status, "active");

    assert.equal(harness.runOldestTimeout(), true);
    await harness.settle();
    const finishedRoom = harness.lastRoomUpsert();
    assert.equal(finishedRoom.status, "finished");
    assert.equal(finishedRoom.finish_reason, "unfinished");
    assert.equal(finishedRoom.winner, null);

    assert.equal(harness.runOldestTimeout(), true);
    await harness.settle();

    const savedRoom = harness.lastRoomUpsert();
    assert.equal(savedRoom.status, "finished");
    assert.equal(savedRoom.guest_identity, startedRoom.guest_identity);
    assert.equal(savedRoom.guest_user_id, startedRoom.guest_user_id);
    assert.equal(savedRoom.guest_name, startedRoom.guest_name);
  } finally {
    harness.dispose();
  }
});

test("a delayed host disconnect cannot tear the finished room down before its result TTL", async () => {
  const harness = loadGameServer();
  try {
    const { host, guest, code } = await startedMatch(harness);
    const startedRoom = harness.lastRoomUpsert();

    host.drop();
    assert.equal((await guest.call("room:leave", {})).ok, true);
    await harness.settle();
    assert.equal(harness.lastRoomUpsert().status, "finished");

    assert.equal(harness.runOldestTimeout(), true);
    await harness.settle();
    assert.deepEqual(await resolveRoom(harness, code), {
      ok: false,
      error: "Bu room yakunlangan.",
    });

    assert.equal(harness.runOldestTimeout(), true);
    await harness.settle();
    assert.deepEqual(await resolveRoom(harness, code), {
      ok: false,
      error: "Room topilmadi.",
    });

    const savedRoom = harness.lastRoomUpsert();
    assert.equal(savedRoom.status, "finished");
    assert.equal(savedRoom.host_identity, startedRoom.host_identity);
    assert.equal(savedRoom.guest_identity, startedRoom.guest_identity);
  } finally {
    harness.dispose();
  }
});
