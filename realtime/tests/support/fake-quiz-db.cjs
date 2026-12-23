"use strict";

function fakeDatabase() {
  const db = { rooms: [], children: [], locks: new Set(), commits: 0, failCommitAfterWrite: false, sql: [], erasedUsers: new Set(), deletedSubjects: new Set() };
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
        pending = { rooms: [], children: [] };
      },
      async execute(sql, params) {
        db.sql.push(sql);
        if (sql.startsWith("SELECT id FROM online_quiz_rooms")) {
          const match = db.rooms.find(
            (row) => row[0] === params[0] && row[8] === params[1] && row[9] === params[2],
          );
          return [match ? [{ id: match.id }] : []];
        }
        if (sql === "SELECT id FROM online_quiz_subjects WHERE id = ? LOCK IN SHARE MODE") {
          return [db.deletedSubjects.has(params[0]) ? [] : [{ id: params[0] }]];
        }
        if (sql.startsWith("INSERT INTO online_quiz_rooms ")) {
          const row = params.slice();
          row.id = db.rooms.length + pending.rooms.length + 1;
          pending.rooms.push(row);
          return [{ insertId: row.id }];
        }
        if (sql.startsWith("INSERT INTO ")) {
          pending.children.push({ table: sql.split(" ")[2], params });
          return [{ insertId: 0 }];
        }
        throw new Error("unexpected execute " + sql);
      },
      async commit() {
        db.rooms.push(...pending.rooms);
        db.children.push(...pending.children);
        pending = null;
        db.commits += 1;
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

function payload(pin) {
  return {
    room: {
      room_pin: pin,
      subject_id: 3,
      subject_name: "Matematika",
      host_user_id: 7,
      host_name: "Ustoz",
      status: "completed",
      total_questions: 1,
      settings_snapshot: "{}",
      started_at: "2026-10-10 10:00:00",
      ended_at: "2026-10-10 10:05:00",
    },
    players: [player("h", "Ustoz", 1, 0, 0), player("p1", "Ali", 0, 900, 1)],
    answers: [
      {
        participant_id: "p1",
        question_id: 11,
        question_index: 0,
        selected_option: 2,
        is_correct: 1,
        response_ms: 2100,
        score_awarded: 900,
        answer_source: "player",
        answered_at: "2026-10-10 10:01:00",
      },
    ],
    stats: [
      {
        question_id: 11,
        question_index: 0,
        question_text_snapshot: "2+2",
        question_options_snapshot: "[]",
        correct_option: 2,
        total_players: 1,
        answered_count: 1,
        correct_count: 1,
        incorrect_count: 0,
        timeout_count: 0,
        average_response_ms: 2100,
        fastest_response_ms: 2100,
        slowest_response_ms: 2100,
        correct_rate: 100,
        media_used: 0,
        option_counts: "[0,0,1,0]",
      },
    ],
  };
}

function player(id, nickname, isHost, score, rank) {
  return {
    participant_id: id,
    user_id: null,
    nickname,
    avatar_code: "a1",
    is_host: isHost,
    score,
    correct_count: isHost ? 0 : 1,
    answer_count: isHost ? 0 : 1,
    total_response_ms: isHost ? 0 : 2100,
    avg_response_ms: isHost ? 0 : 2100,
    rank_position: rank,
    joined_at: "2026-10-10 09:59:00",
    left_at: null,
  };
}

module.exports = { fakeDatabase, payload };
