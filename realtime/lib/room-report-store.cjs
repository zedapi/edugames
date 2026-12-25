"use strict";

const { textOf } = require("./client-text.cjs");

const REASON_CODES = Object.freeze([
  "inappropriate_name",
  "inappropriate_behaviour",
  "harassment",
  "griefing",
  "other",
]);

const COLUMNS = [
  "reporter_user_id",
  "reported_user_id",
  "room_code",
  "reason_code",
  "created_at",
];

function normalizeReasonCode(value) {
  var code = textOf(value)
    .trim()
    .toLowerCase();
  return REASON_CODES.indexOf(code) >= 0 ? code : "";
}

function insertSql() {
  return (
    "INSERT INTO online_game_room_reports (" +
    COLUMNS.join(", ") +
    ") VALUES (?, ?, ?, ?, ?)"
  );
}

/**
 * @param {object} row
 * @returns {[number, number, string, string, Date]}
 */
function valuesOf(row) {
  var reporter = Number(row && row.reporter_user_id);
  var reported = Number(row && row.reported_user_id);
  var roomCode = String((row && row.room_code) || "")
    .trim()
    .toUpperCase();
  var reason = normalizeReasonCode(row && row.reason_code);
  var createdAt =
    row && row.created_at instanceof Date ? row.created_at : new Date();

  if (!Number.isFinite(reporter) || reporter <= 0) {
    throw new Error("room report needs a reporter_user_id");
  }
  if (!Number.isFinite(reported) || reported <= 0) {
    throw new Error("room report needs a reported_user_id");
  }
  if (reporter === reported) {
    throw new Error("room report cannot target the reporter");
  }
  if (!/^[A-Z0-9]{6}$/.test(roomCode)) {
    throw new Error("room report needs a six-character room_code");
  }
  if (!reason) {
    throw new Error("room report needs an allowed reason_code");
  }

  return [reporter, reported, roomCode, reason, createdAt];
}

async function storeRoomReport(connection, row) {
  await connection.execute(insertSql(), valuesOf(row));
}

module.exports = {
  REASON_CODES,
  COLUMNS,
  normalizeReasonCode,
  insertSql,
  valuesOf,
  storeRoomReport,
};
