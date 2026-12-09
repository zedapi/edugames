"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { loadGameServer, waitingRoom } = require("./support/game-server-harness.cjs");

test("a delayed guest disconnect cannot clear the finished room's guest identity", async () => {
  const harness = loadGameServer();
  try {
    const { host, code } = await waitingRoom(harness);
    const guest = harness.connect({ uid: 9 });
    assert.equal((await guest.call("room:join", { code, teamName: "Guest" })).ok, true);
    assert.equal((await host.call("room:start", {})).ok, true);
    await harness.settle();

    const guestIdentity = harness.lastRoomUpsert().guest_identity;
    assert.ok(guestIdentity);
    guest.drop();
    assert.equal((await host.call("room:leave", {})).ok, true);
    await harness.settle();
    harness.flushTimeouts();
    await harness.settle();

    const savedRoom = harness.lastRoomUpsert();
    assert.equal(savedRoom.status, "finished");
    assert.equal(savedRoom.guest_identity, guestIdentity);
  } finally {
    harness.dispose();
  }
});

test("a delayed host disconnect cannot close a finished room as pre-start", async () => {
  const harness = loadGameServer();
  try {
    const { host, code } = await waitingRoom(harness);
    const guest = harness.connect({ uid: 9 });
    assert.equal((await guest.call("room:join", { code, teamName: "Guest" })).ok, true);
    assert.equal((await host.call("room:start", {})).ok, true);
    await harness.settle();

    const startedRoom = harness.lastRoomUpsert();
    host.drop();
    assert.equal((await guest.call("room:leave", {})).ok, true);
    await harness.settle();
    harness.flushTimeouts();
    await harness.settle();

    const savedRoom = harness.lastRoomUpsert();
    assert.equal(savedRoom.status, "finished");
    assert.equal(savedRoom.host_identity, startedRoom.host_identity);
    assert.equal(savedRoom.guest_identity, startedRoom.guest_identity);
  } finally {
    harness.dispose();
  }
});
