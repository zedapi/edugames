"use strict";

const crypto = require("crypto");

const ROOM_COLUMNS = [
  "room_pin",
  "subject_id",
  "subject_name",
  "host_user_id",
  "host_name",
  "status",
  "total_questions",
  "settings_snapshot",
  "started_at",
  "ended_at",
];

const CHILD_TABLES = [
  {
    key: "players",
    table: "online_quiz_room_players",
    columns: [
      "participant_id",
      "user_id",
      "nickname",
      "avatar_code",
      "is_host",
      "score",
      "correct_count",
      "answer_count",
      "total_response_ms",
      "avg_response_ms",
      "rank_position",
      "joined_at",
      "left_at",
    ],
    stamps: ["created_at", "updated_at"],
  },
  {
    key: "answers",
    table: "online_quiz_answers",
    columns: [
      "participant_id",
      "question_id",
      "question_index",
      "selected_option",
      "is_correct",
      "response_ms",
      "score_awarded",
      "answer_source",
      "answered_at",
    ],
    stamps: ["created_at"],
  },
  {
    key: "stats",
    table: "online_quiz_room_question_stats",
    columns: [
      "question_id",
      "question_index",
      "question_text_snapshot",
      "question_options_snapshot",
      "correct_option",
      "total_players",
      "answered_count",
      "correct_count",
      "incorrect_count",
      "timeout_count",
      "average_response_ms",
      "fastest_response_ms",
      "slowest_response_ms",
      "correct_rate",
      "media_used",
      "option_counts",
    ],
    stamps: ["created_at", "updated_at"],
  },
];

function insertSql(table, columns, stamps) {
  return (
    "INSERT INTO " +
    table +
    " (" +
    columns.concat(stamps).join(", ") +
    ") VALUES (" +
    columns
      .map(() => "?")
      .concat(stamps.map(() => "NOW()"))
      .join(", ") +
    ")"
  );
}

function valuesOf(row, columns) {
  return columns.map((column) => {
    if (!row || !Object.prototype.hasOwnProperty.call(row, column) || row[column] === undefined) {
      throw new Error("quiz result payload has no " + column);
    }
    return row[column];
  });
}

function resultLockName(room) {
  const key = [room.room_pin, room.started_at, room.ended_at].map((v) => String(v == null ? "" : v)).join("|");
  return "online_quiz_result:" + crypto.createHash("sha1").update(key).digest("hex");
}

function endsWithQuestionSet(room) {
  const hostId = Number(room.host_user_id) || 0;
  const ownerId = Number(room.subject_owner_id) || 0;

  return hostId <= 0 || ownerId <= 0 || hostId === ownerId;
}

async function storeQuizResult(connection, payload) {
  const room = payload && payload.room;
  if (!room || room.room_pin == null || room.room_pin === "") {
    throw new Error("quiz result payload has no room");
  }

  const lockName = resultLockName(room);
  const [lockRows] = await connection.query("SELECT GET_LOCK(?, 10) AS acquired", [lockName]);
  if (!lockRows || !lockRows[0] || Number(lockRows[0].acquired) !== 1) {
    throw new Error("quiz result lock was not acquired");
  }

  try {
    await connection.beginTransaction();
    try {
      const [existing] = await connection.execute(
        "SELECT id FROM online_quiz_rooms WHERE room_pin = ? AND started_at <=> ? AND ended_at <=> ? LIMIT 1",
        [room.room_pin, room.started_at == null ? null : room.started_at, room.ended_at == null ? null : room.ended_at],
      );
      if (existing && existing.length > 0) {
        await connection.commit();
        return { stored: false, roomId: existing[0].id };
      }

      if (room.subject_id != null) {
        const [subject] = await connection.execute("SELECT id FROM online_quiz_subjects WHERE id = ? LOCK IN SHARE MODE", [
          room.subject_id,
        ]);
        if ((!subject || subject.length === 0) && endsWithQuestionSet(room)) {
          await connection.commit();
          return { stored: false, roomId: 0 };
        }
      }

      const [result] = await connection.execute(
        insertSql("online_quiz_rooms", ROOM_COLUMNS, ["created_at", "updated_at"]),
        valuesOf(room, ROOM_COLUMNS),
      );
      const roomId = result && result.insertId ? result.insertId : 0;
      if (!roomId) {
        throw new Error("online_quiz_rooms insert returned no identifier");
      }

      for (const child of CHILD_TABLES) {
        const rows = Array.isArray(payload[child.key]) ? payload[child.key] : [];
        const sql = insertSql(child.table, ["room_id"].concat(child.columns), child.stamps);
        for (const row of rows) {
          await connection.execute(sql, [roomId].concat(valuesOf(row, child.columns)));
        }
      }

      await connection.commit();
      return { stored: true, roomId };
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

function dbConfigFromEnv(env) {
  const trimmed = (value, fallback) => {
    const text = String(value == null ? "" : value).trim();
    return text === "" ? fallback : text;
  };
  let port = parseInt(String(env.DB_PORT || env.MYSQL_PORT || ""), 10);
  if (!Number.isFinite(port)) port = 3306;
  port = Math.min(65535, Math.max(1, port));
  const secret = [env.DB_PASS, env.DB_PASSWORD, env.MYSQL_PASSWORD].find((value) => value !== undefined && value !== null);
  let password = String(secret == null ? "" : secret).trim();
  if (password.toLowerCase() === "null") password = "";
  return {
    host: trimmed(env.DB_HOST || env.MYSQL_HOST, "127.0.0.1"),
    port,
    database: trimmed(env.DB_DATABASE || env.DB_NAME || env.MYSQL_DATABASE, "edugames"),
    user: trimmed(env.DB_USERNAME || env.DB_USER || env.MYSQL_USER, "edugames"),
    password,
  };
}

module.exports = { ROOM_COLUMNS, CHILD_TABLES, storeQuizResult, dbConfigFromEnv };
