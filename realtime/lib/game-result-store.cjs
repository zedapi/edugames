"use strict";

const crypto = require("crypto");

const RESULT_COLUMNS = [
  "room_code",
  "subject_id",
  "subject_name",
  "host_user_id",
  "guest_user_id",
  "host_identity",
  "guest_identity",
  "host_name",
  "guest_name",
  "host_score",
  "guest_score",
  "winner",
  "finish_reason",
  "rope_position",
  "rope_limit",
  "time_limit_sec",
  "remaining_sec",
  "started_at",
  "ended_at",
  "duration_ms",
];

const ROOM_COLUMNS = [
  "room_code",
  "mode",
  "visibility",
  "subject_id",
  "subject_name",
  "host_user_id",
  "guest_user_id",
  "host_identity",
  "guest_identity",
  "host_name",
  "guest_name",
  "status",
  "winner",
  "finish_reason",
  "time_limit_sec",
  "created_at",
  "joined_at",
  "started_at",
  "ended_at",
  "last_activity_at",
  "matches_played",
  "opponent_type",
];

const NEWER = "VALUES(last_activity_at) >= COALESCE(last_activity_at, VALUES(last_activity_at))";

function valuesOf(row, columns) {
  return columns.map((column) => {
    if (!row || !Object.prototype.hasOwnProperty.call(row, column) || row[column] === undefined) {
      throw new Error("game result payload has no " + column);
    }
    return row[column];
  });
}

function placeholders(columns) {
  return columns.map(() => "?").join(", ");
}

function roomUpsertSql() {
  const updates = ROOM_COLUMNS.filter((column) => !["room_code", "created_at", "last_activity_at"].includes(column)).map(
    (column) =>
      column === "joined_at" || column === "started_at"
        ? column + " = IF(" + NEWER + ", COALESCE(VALUES(" + column + "), " + column + "), " + column + ")"
        : column + " = IF(" + NEWER + ", VALUES(" + column + "), " + column + ")",
  );
  updates.push("last_activity_at = IF(" + NEWER + ", VALUES(last_activity_at), last_activity_at)");
  return (
    "INSERT INTO online_game_rooms (" +
    ROOM_COLUMNS.join(", ") +
    ") VALUES (" +
    placeholders(ROOM_COLUMNS) +
    ") ON DUPLICATE KEY UPDATE " +
    updates.join(", ")
  );
}

function resultLockName(result) {
  const key = [result.room_code, result.started_at, result.ended_at].map((v) => String(v == null ? "" : v)).join("|");
  return "online_game_result:" + crypto.createHash("sha1").update(key).digest("hex");
}

async function storeGameResult(connection, payload) {
  const result = payload && payload.result;
  if (!result || result.room_code == null || result.room_code === "" || !result.ended_at) {
    throw new Error("game result payload has no room code or end time");
  }

  const lockName = resultLockName(result);
  const [lockRows] = await connection.query("SELECT GET_LOCK(?, 10) AS acquired", [lockName]);
  if (!lockRows || !lockRows[0] || Number(lockRows[0].acquired) !== 1) {
    throw new Error("game result lock was not acquired");
  }

  try {
    await connection.beginTransaction();
    try {
      const [existing] = await connection.execute(
        "SELECT id FROM online_game_results WHERE created_at >= ? - INTERVAL 1 DAY AND room_code = ? AND started_at <=> ? AND ended_at = ? LIMIT 1",
        [result.ended_at, result.room_code, result.started_at == null ? null : result.started_at, result.ended_at],
      );
      if (existing && existing.length > 0) {
        await connection.commit();
        return { stored: false, resultId: existing[0].id };
      }

      const [inserted] = await connection.execute(
        "INSERT INTO online_game_results (" + RESULT_COLUMNS.join(", ") + ") VALUES (" + placeholders(RESULT_COLUMNS) + ")",
        valuesOf(result, RESULT_COLUMNS),
      );
      if (payload.room) {
        await connection.execute(roomUpsertSql(), valuesOf(payload.room, ROOM_COLUMNS));
      }

      await connection.commit();
      return { stored: true, resultId: inserted && inserted.insertId ? inserted.insertId : 0 };
    } catch (err) {
      try {
        await connection.rollback();
      } catch (_) {}
      throw err;
    }
  } finally {
    try {
      await connection.query("SELECT RELEASE_LOCK(?)", [lockName]);
    } catch (_) {}
  }
}

module.exports = { RESULT_COLUMNS, ROOM_COLUMNS, storeGameResult };
