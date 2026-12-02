"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const roomReport = require("../lib/room-report-store.cjs");
const {
  createRoomReportHandler,
} = require("../lib/room-report-handler.cjs");

function fixture(overrides) {
  const writes = [];
  const replies = [];
  const errors = [];
  const connection = {
    execute: async (_sql, values) => writes.push(values),
    releaseCalls: 0,
    release() {
      this.releaseCalls += 1;
    },
  };
  const room = {
    code: "ABC123",
    visibility: "public",
    players: {
      host: { userId: 10 },
      guest: { userId: 11 },
    },
  };
  const dependencies = {
    socket: { id: "socket-1" },
    session: { authenticated: true, uid: 10 },
    hitRateLimit: () => false,
    toInt: (value, fallback) => {
      const parsed = Number.parseInt(value, 10);
      return Number.isFinite(parsed) ? parsed : fallback;
    },
    socketPresence: new Map([
      ["socket-1", { side: "host", roomCode: "ABC123" }],
    ]),
    rooms: new Map([["ABC123", room]]),
    isRoomPublic: (candidate) => candidate.visibility === "public",
    roomReport,
    assertTablesReady: async () => {},
    dbPool: { getConnection: async () => connection },
    logServerError: (event, error) => errors.push([event, error]),
    ...(overrides || {}),
  };

  return {
    dependencies,
    room,
    connection,
    writes,
    replies,
    errors,
    run: (payload) =>
      createRoomReportHandler(dependencies)(payload, (reply) =>
        replies.push(reply),
      ),
  };
}

test("host report binds the authenticated reporter to the guest seat", async () => {
  const state = fixture();
  await state.run({ reason: "harassment" });

  assert.deepEqual(state.replies, [{ ok: true }]);
  assert.equal(state.writes.length, 1);
  assert.deepEqual(state.writes[0].slice(0, 4), [10, 11, "ABC123", "harassment"]);
  assert.equal(state.connection.releaseCalls, 1);
});

test("guest report binds the authenticated reporter to the host seat", async () => {
  const state = fixture({
    session: { authenticated: true, uid: 11 },
    socketPresence: new Map([
      ["socket-1", { side: "guest", roomCode: "ABC123" }],
    ]),
  });
  await state.run({ reason: "griefing" });

  assert.deepEqual(state.writes[0].slice(0, 4), [11, 10, "ABC123", "griefing"]);
});

test("rate limiting stops before identity and storage work", async () => {
  const state = fixture({ hitRateLimit: () => true });
  await state.run({ reason: "other" });

  assert.equal(state.writes.length, 0);
  assert.equal(state.connection.releaseCalls, 0);
});

test("unauthenticated, spectator, private-room, invalid-reason and empty-seat reports are refused", async (t) => {
  const cases = [
    ["unauthenticated", { session: { authenticated: false, uid: 0 } }],
    [
      "spectator",
      {
        socketPresence: new Map([
          ["socket-1", { side: "spectator", roomCode: "ABC123" }],
        ]),
      },
    ],
    ["private room", { isRoomPublic: () => false }],
    ["invalid reason", {}, { reason: "free text" }],
    [
      "empty other seat",
      {
        rooms: new Map([
          [
            "ABC123",
            {
              code: "ABC123",
              visibility: "public",
              players: { host: { userId: 10 }, guest: { userId: 0 } },
            },
          ],
        ]),
      },
    ],
  ];

  for (const [name, overrides, payload] of cases) {
    await t.test(name, async () => {
      const state = fixture(overrides);
      await state.run(payload || { reason: "other" });
      assert.equal(state.replies[0].ok, false);
      assert.equal(state.writes.length, 0);
      assert.equal(state.connection.releaseCalls, 0);
    });
  }
});

test("storage failure is logged, acknowledged, and releases the connection", async () => {
  const failure = new Error("store failed");
  const state = fixture({
    roomReport: {
      normalizeReasonCode: roomReport.normalizeReasonCode,
      storeRoomReport: async () => {
        throw failure;
      },
    },
  });
  await state.run({ reason: "other" });

  assert.equal(state.replies[0].ok, false);
  assert.deepEqual(state.errors, [["room:report", failure]]);
  assert.equal(state.connection.releaseCalls, 1);
});

test("table readiness failure does not acquire or release a connection", async () => {
  let acquisitions = 0;
  const failure = new Error("schema missing");
  const state = fixture({
    assertTablesReady: async () => {
      throw failure;
    },
    dbPool: {
      getConnection: async () => {
        acquisitions += 1;
        return null;
      },
    },
  });
  await state.run({ reason: "other" });

  assert.equal(state.replies[0].ok, false);
  assert.equal(acquisitions, 0);
  assert.equal(state.connection.releaseCalls, 0);
});
