"use strict";

const fs = require("fs");
const path = require("path");

function appendDeadLetter(file, reason, payload, now = new Date()) {
  const line = JSON.stringify({ reason, at: now.toISOString(), payload }) + "\n";
  fs.appendFileSync(file, line, { mode: 0o640 });
}

function pendingFiles(file) {
  const dir = path.dirname(file);
  const prefix = path.basename(file) + ".replaying-";
  const pending = fs.existsSync(dir)
    ? fs.readdirSync(dir).filter((name) => name.startsWith(prefix)).map((name) => path.join(dir, name))
    : [];
  if (fs.existsSync(file)) {
    const claimed = file + ".replaying-" + Date.now() + "-" + process.pid;
    fs.renameSync(file, claimed);
    pending.push(claimed);
  }
  return pending.sort();
}

function referencedUserIds(payload) {
  const ids = new Set();
  const add = (value) => {
    const id = Number(value);
    if (Number.isInteger(id) && id > 0) ids.add(id);
  };
  for (const part of [payload && payload.room, payload && payload.result]) {
    if (part) {
      add(part.host_user_id);
      add(part.guest_user_id);
    }
  }
  for (const player of Array.isArray(payload && payload.players) ? payload.players : []) add(player && player.user_id);
  return [...ids];
}

async function erasedUserIds(connection, payload) {
  const ids = referencedUserIds(payload);
  if (ids.length === 0) return [];
  const [rows] = await connection.query(
    "SELECT id FROM users WHERE id IN (" + ids.map(() => "?").join(", ") + ") AND deleted_at IS NULL",
    ids,
  );
  const live = new Set(rows.map((row) => Number(row.id)));
  return ids.filter((id) => !live.has(id));
}

async function replayDeadLetters(file, connect, store) {
  const summary = { stored: 0, duplicate: 0, discarded: 0, failed: 0, invalid: 0, errors: [] };
  const pending = pendingFiles(file);
  if (pending.length === 0) return summary;

  let connection = null;
  try {
    for (const claimed of pending) {
      const kept = [];
      for (const line of fs.readFileSync(claimed, "utf8").split("\n")) {
        if (line.trim() === "") continue;
        let entry;
        try {
          entry = JSON.parse(line);
        } catch (_) {
          summary.invalid += 1;
          kept.push(line);
          continue;
        }
        try {
          if (connection === null) connection = await connect();
          if ((await erasedUserIds(connection, entry.payload)).length > 0) {
            summary.discarded += 1;
            continue;
          }
          const outcome = await store(connection, entry.payload);
          if (outcome.stored) summary.stored += 1;
          else if (outcome.roomId === 0) summary.discarded += 1;
          else summary.duplicate += 1;
        } catch (err) {
          summary.failed += 1;
          summary.errors.push(String(err && err.message ? err.message : err));
          kept.push(line);
        }
      }
      if (kept.length > 0) fs.appendFileSync(file, kept.join("\n") + "\n", { mode: 0o640 });
      fs.unlinkSync(claimed);
    }
  } finally {
    if (connection && typeof connection.end === "function") await connection.end();
  }
  return summary;
}

module.exports = { appendDeadLetter, replayDeadLetters };
