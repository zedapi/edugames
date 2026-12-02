"use strict";

const { RESULT_COLUMNS } = require("../../lib/game-result-store.cjs");

function fakeGameDatabase() {
  const db = { results: [], rooms: new Map(), locks: new Set(), failCommitAfterWrite: false, sql: [], erasedUsers: new Set() };
  db.connection = () => {
    let pending = null;
    return {
      async query(sql, params) {
        if (sql.startsWith("SELECT id FROM users ")) {
          return [params.filter((id) => !db.erasedUsers.has(id)).map((id) => ({ id }))];
        }
        if (sql.startsWith("SELECT GET_LOCK")) {
          if (db.locks.has(params[0])) return [[{ acquired: 0 }]];
          db.locks.add(params[0]);
          return [[{ acquired: 1 }]];
        }
        if (sql.startsWith("SELECT RELEASE_LOCK")) {
          db.locks.delete(params[0]);
          return [[{ released: 1 }]];
        }
        throw new Error("unexpected query " + sql);
      },
      async beginTransaction() {
        pending = { results: [], rooms: [] };
      },
      async execute(sql, params) {
        db.sql.push(sql);
        if (sql.startsWith("SELECT id FROM online_game_results")) {
          const filters = [];
          let index = 0;
          for (const clause of sql.split(" WHERE ")[1].replace(/ LIMIT 1$/, "").split(" AND ")) {
            const value = clause.includes("?") ? params[index++] : undefined;
            const column = clause.match(/^([a-z_]+) (=|<=>) \?$/);
            if (column) filters.push([RESULT_COLUMNS.indexOf(column[1]), value]);
          }
          const match = db.results.find((row) => filters.every(([at, value]) => row[at] === value));
          return [match ? [{ id: match.id }] : []];
        }
        if (sql.startsWith("INSERT INTO online_game_results ")) {
          const row = params.slice();
          row.id = db.results.length + pending.results.length + 1;
          pending.results.push(row);
          return [{ insertId: row.id }];
        }
        if (sql.startsWith("INSERT INTO online_game_rooms ")) {
          pending.rooms.push({ sql, params });
          return [{ affectedRows: 1 }];
        }
        throw new Error("unexpected execute " + sql);
      },
      async commit() {
        db.results.push(...pending.results);
        for (const room of pending.rooms) db.rooms.set(room.params[0], room);
        pending = null;
        if (db.failCommitAfterWrite) {
          db.failCommitAfterWrite = false;
          throw new Error("connection lost before the OK packet");
        }
      },
      async rollback() {
        pending = null;
      },
    };
  };
  return db;
}

function gamePayload(code) {
  return {
    result: {
      room_code: code,
      subject_id: 3,
      subject_name: "Matematika",
      host_user_id: 7,
      guest_user_id: null,
      host_identity: "u:7",
      guest_identity: "g:abc",
      host_name: "Qizillar",
      guest_name: "Ko'klar",
      host_score: 9,
      guest_score: 7,
      winner: "host",
      finish_reason: "rope",
      rope_position: -10,
      rope_limit: 10,
      time_limit_sec: 120,
      remaining_sec: 31,
      started_at: "2026-10-10 10:00:00",
      ended_at: "2026-10-10 10:01:29",
      duration_ms: 89000,
    },
    room: {
      room_code: code,
      mode: "private",
      visibility: "private",
      subject_id: 3,
      subject_name: "Matematika",
      host_user_id: 7,
      guest_user_id: null,
      host_identity: "u:7",
      guest_identity: "g:abc",
      host_name: "Qizillar",
      guest_name: "Ko'klar",
      status: "finished",
      winner: "host",
      finish_reason: "rope",
      time_limit_sec: 120,
      created_at: "2026-10-10 09:58:00",
      joined_at: "2026-10-10 09:59:00",
      started_at: "2026-10-10 10:00:00",
      ended_at: "2026-10-10 10:01:29",
      last_activity_at: "2026-10-10 10:01:29",
      matches_played: 1,
      opponent_type: "human",
    },
    matchesPlayed: 1,
  };
}

module.exports = { fakeGameDatabase, gamePayload };
