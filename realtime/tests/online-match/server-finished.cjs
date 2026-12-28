"use strict";

const assert = require("node:assert/strict");
const { loadGameServer } = require("../support/game-server-harness.cjs");
const { openMatch } = require("./room.cjs");

const RESULT_INSERT = "INSERT INTO online_game_results ";

async function withHarness(options, body) {
  let handler;
  const harness = loadGameServer({
    ...options,
    stubs: options.health
      ? {
          http: {
            createServer: (serve) => {
              handler = serve;
              return { listen() {}, close() {}, on() {} };
            },
          },
        }
      : undefined,
  });
  harness.healthRooms = () => {
    let body = "";
    handler({ url: "/healthz", headers: {} }, { setHeader() {}, end: (text) => (body = text) });
    return JSON.parse(body).rooms;
  };
  try {
    await body(harness);
  } finally {
    harness.dispose();
  }
}

async function playToTheEnd(harness, match, winner = "host") {
  await harness.settle();
  harness.elapse(3000);
  await match.turn(winner, true);
  await harness.settle();
  harness.elapse(61000);
  await harness.settle();
  assert.equal(match.state().status, "finished");
}

async function finished(harness, options) {
  const match = await openMatch(harness, options);
  if (!options || !options.bot) await match.join();
  assert.equal((await match.clients.host.call("room:start", {})).ok, !options || !options.bot);
  await playToTheEnd(harness, match);
  return match;
}

async function forfeitRematch(harness, match) {
  await match.rematch();
  harness.elapse(3000);
  assert.equal((await match.clients.guest.call("room:leave", {})).ok, true);
  await harness.settle();
}

async function pass(harness, ms) {
  harness.elapse(ms);
  await harness.settle();
}

function thirdAttemptHeld() {
  const state = { attempts: 0 };
  const waiting = new Promise((resolve) => (state.release = resolve));
  state.db = async (sql) => {
    if (!sql.startsWith(RESULT_INSERT)) return undefined;
    state.attempts += 1;
    if (state.attempts < 3) throw new Error("write refused");
    await waiting;
    return undefined;
  };
  return state;
}

const results = (harness) => harness.writes.filter((entry) => entry.sql.startsWith(RESULT_INSERT));

module.exports = { RESULT_INSERT, withHarness, finished, playToTheEnd, forfeitRematch, pass, thirdAttemptHeld, results };
