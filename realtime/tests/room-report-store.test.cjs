"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const {
  REASON_CODES,
  normalizeReasonCode,
  valuesOf,
  insertSql,
} = require("../lib/room-report-store.cjs");

test("reason codes are a fixed closed list with no free text", () => {
  assert.deepEqual([...REASON_CODES], [
    "inappropriate_name",
    "inappropriate_behaviour",
    "harassment",
    "griefing",
    "other",
  ]);
  assert.equal(normalizeReasonCode("HARASSMENT"), "harassment");
  assert.equal(normalizeReasonCode("please ban them"), "");
  assert.equal(normalizeReasonCode("cheating"), "");
});

test("valuesOf accepts a six-character room and refuses self reports", () => {
  const row = valuesOf({
    reporter_user_id: 10,
    reported_user_id: 11,
    room_code: "ab12cd",
    reason_code: "griefing",
    created_at: new Date("2026-11-14T10:00:00.000Z"),
  });

  assert.equal(row[0], 10);
  assert.equal(row[1], 11);
  assert.equal(row[2], "AB12CD");
  assert.equal(row[3], "griefing");
  assert.ok(row[4] instanceof Date);

  assert.throws(
    () =>
      valuesOf({
        reporter_user_id: 10,
        reported_user_id: 10,
        room_code: "AB12CD",
        reason_code: "other",
      }),
    /cannot target the reporter/,
  );

  assert.throws(
    () =>
      valuesOf({
        reporter_user_id: 10,
        reported_user_id: 11,
        room_code: "SHORT",
        reason_code: "other",
      }),
    /six-character room_code/,
  );
});

test("insertSql writes only the five report columns", () => {
  const sql = insertSql();
  assert.match(sql, /INSERT INTO online_game_room_reports/);
  assert.match(sql, /reporter_user_id, reported_user_id, room_code, reason_code, created_at/);
  assert.doesNotMatch(sql, /note|message|body|free/i);
});
