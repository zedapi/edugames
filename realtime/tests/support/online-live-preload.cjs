"use strict";

const crypto = require("node:crypto");
const Module = require("node:module");
const net = require("node:net");

const allowed = Number(process.env.TEST_APP_PORT);
const sessions = Array.from({ length: 9 }, (_, index) => ({ id: "session-" + (index + 1) }));
const outbound = [];
const refused = [];
let pin = [];
let seed = 7;
let shift = 0;

class QuietRedis {
  on() {}

  off() {}

  listenerCount() {
    return 2;
  }

  duplicate() {
    return new QuietRedis();
  }

  async connect() {}

  async quit() {}

  psubscribe() {}

  subscribe() {}

  publish() {}
}

const connection = {
  query: async () => [[{ acquired: 1 }]],
  execute: async () => [[]],
  beginTransaction: async () => {},
  commit: async () => {},
  rollback: async () => {},
  release() {},
};

const pool = {
  query: async () => [[]],
  execute: async (sql) => [sql.includes("FROM sessions") ? sessions : []],
  getConnection: async () => connection,
  end: async () => {},
};

const standIns = {
  ioredis: QuietRedis,
  "mysql2/promise": { createPool: () => pool },
};
if (process.env.TEST_LIVE_FIT !== "missing") {
  standIns["./lib/live-fit.cjs"] = {
    fitsBroadcast: ({ text, options, hasImage }) => {
      if (text.includes("BROKEN")) throw new Error("no measure");
      return text.length + options.join("").length + (hasImage ? 100 : 0) <= 400;
    },
  };
}

const load = Module._load;
Module._load = function (id, ...rest) {
  if (id === "./lib/live-fit.cjs" && process.env.TEST_LIVE_FIT === "missing") throw new Error("Cannot find module '" + id + "'");
  return Object.hasOwn(standIns, id) ? standIns[id] : load.call(this, id, ...rest);
};

const connect = net.Socket.prototype.connect;
net.Socket.prototype.connect = function (...args) {
  const target = Array.isArray(args[0]) ? args[0][0] : args[0];
  const port = Number(typeof target === "object" ? target.port : target);
  outbound.push(port);
  if (port !== allowed) {
    refused.push(port);
    throw new Error("the test server may reach only its own stand-in");
  }
  return connect.apply(this, args);
};

crypto.randomInt = function (low, high) {
  const from = high === undefined ? 0 : low;
  const to = high === undefined ? low : high;
  if (from === 0 && to === 10 && pin.length > 0) return pin.shift();
  seed = (seed * 48271) % 2147483647;
  return from + (seed % (to - from));
};

const realNow = Date.now;
Date.now = () => realNow() + shift;

process.on("message", (message) => {
  if (message.pin) pin = Array.from(message.pin, Number);
  if (message.shift) shift += message.shift;
  process.send({
    answer: message.id,
    outbound,
    refused,
    drivers: Object.keys(require.cache).filter((file) => /node_modules\/(mysql2|ioredis)\//.test(file)).length,
  });
});
process.on("disconnect", () => process.exit(0));
