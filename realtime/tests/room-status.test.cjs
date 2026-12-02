"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const test = require("node:test");
const {
  ROOM_STATUS_MAX_LENGTH,
  ROOM_STATUS_FALLBACK,
  persistedRoomStatus,
} = require("../lib/room-status.cjs");

function finishReasonsInServer() {
  const source = ["../online-quiz-server.cjs", "../lib/quiz-room-lifetime.cjs"]
    .map((file) => fs.readFileSync(path.resolve(__dirname, file), "utf8"))
    .join("\n");
  const reasons = new Set();
  const pattern = /(?:finishRoom|deps\.finish)\([^,]+,\s*"([^"]+)"\s*\)/g;
  let match = pattern.exec(source);

  while (match) {
    reasons.add(match[1]);
    match = pattern.exec(source);
  }

  return Array.from(reasons);
}

// `host_disconnect_timeout` is 23 characters. It used to be written into a
// varchar(20), so the insert threw, all retries failed, and the finished
// session never reached the reports page.
test("every finish reason the server can raise survives persistence intact", () => {
  const reasons = finishReasonsInServer();

  assert.ok(reasons.length >= 6, "expected the finish vocabulary to be found");
  assert.ok(reasons.includes("host_disconnect_timeout"));

  for (const reason of reasons) {
    assert.ok(
      reason.length <= ROOM_STATUS_MAX_LENGTH,
      reason + " is wider than the status column",
    );
    assert.equal(persistedRoomStatus(reason), reason);
  }
});

test("an over-long or empty reason degrades to the neutral status, never to a lost row", () => {
  assert.equal(persistedRoomStatus("x".repeat(ROOM_STATUS_MAX_LENGTH + 1)), ROOM_STATUS_FALLBACK);
  assert.equal(persistedRoomStatus(""), ROOM_STATUS_FALLBACK);
  assert.equal(persistedRoomStatus("   "), ROOM_STATUS_FALLBACK);
  assert.equal(persistedRoomStatus(null), ROOM_STATUS_FALLBACK);
  assert.equal(persistedRoomStatus(undefined), ROOM_STATUS_FALLBACK);
  assert.equal(persistedRoomStatus("x".repeat(ROOM_STATUS_MAX_LENGTH)).length, ROOM_STATUS_MAX_LENGTH);
});
