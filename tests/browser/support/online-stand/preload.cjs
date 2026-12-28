"use strict";

const fs = require("node:fs");
const path = require("node:path");
const Module = require("node:module");

const stateDir = process.env.ONLINE_STAND_DIR;
if (!stateDir) throw new Error("ONLINE_STAND_DIR is required");

const rootRequire = Module.createRequire(path.resolve(__dirname, "../../../../package.json"));
const { Adapter } = rootRequire("socket.io-adapter");

const CONTROL = path.join(stateDir, "control.json");
const SESSIONS = path.join(stateDir, "sessions.json");
const WRITES = path.join(stateDir, "writes.jsonl");

let insertId = 0;

function readJson(file, fallback) {
  try {
    return JSON.parse(fs.readFileSync(file, "utf8"));
  } catch (error) {
    if (error.code === "ENOENT") return fallback;
    throw error;
  }
}

async function gate() {
  const control = readJson(CONTROL, {});
  if (control.delayMs > 0) await new Promise((resolve) => setTimeout(resolve, control.delayMs));
  if (control.fail) throw new Error("stand database is failing");
}

function namedRow(sql, params) {
  const match = /^\s*INSERT INTO (\w+) \(([^)]*)\)/i.exec(sql);
  if (!match) return null;
  return Object.fromEntries(match[2].split(",").map((column, index) => [column.trim(), params[index]]));
}

function record(entries) {
  entries.forEach((entry) => fs.appendFileSync(WRITES, JSON.stringify(entry) + "\n"));
}

async function run(sql, params = [], buffer = null) {
  await gate();
  const text = String(sql).trim();

  if (/^SELECT GET_LOCK/i.test(text)) return [[{ acquired: 1 }]];
  if (/FROM sessions WHERE user_id/i.test(text)) {
    const ids = readJson(SESSIONS, {})[String(params[0])] || [];
    return [ids.map((id) => ({ id }))];
  }
  if (/^SELECT/i.test(text)) return [[]];

  const table = /^(?:INSERT INTO|UPDATE|DELETE FROM)\s+(\w+)/i.exec(text);
  const entry = { at: Date.now(), table: table ? table[1] : "", sql: text, params, row: namedRow(text, params) };
  if (buffer) buffer.push(entry);
  else record([entry]);
  insertId += 1;

  return [{ insertId, affectedRows: 1 }];
}

function connection() {
  let buffer = null;

  return {
    query: (sql, params) => run(sql, params, buffer),
    execute: (sql, params) => run(sql, params, buffer),
    async beginTransaction() {
      await gate();
      buffer = [];
    },
    async commit() {
      await gate();
      record(buffer || []);
      buffer = null;
    },
    async rollback() {
      buffer = null;
    },
    release() {},
  };
}

const mysql = {
  createPool: () => ({
    query: (sql, params) => run(sql, params),
    execute: (sql, params) => run(sql, params),
    async getConnection() {
      await gate();
      return connection();
    },
    async end() {},
    on() {},
  }),
};

class Redis {
  on() {
    return this;
  }

  duplicate() {
    return new Redis();
  }

  async connect() {}

  async quit() {}

  disconnect() {}
}

const standIns = {
  "mysql2/promise": mysql,
  ioredis: Redis,
  "@socket.io/redis-adapter": { createAdapter: () => Adapter },
};

const load = Module._load;
Module._load = function (request, ...rest) {
  if (Object.prototype.hasOwnProperty.call(standIns, request)) return standIns[request];
  return load.call(this, request, ...rest);
};

if (process.send) {
  process.on("disconnect", () => {
    fs.rmSync(stateDir, { recursive: true, force: true });
    process.exit(0);
  });
}
