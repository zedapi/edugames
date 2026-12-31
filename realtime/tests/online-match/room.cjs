"use strict";

const assert = require("node:assert/strict");
const { loadGameServer } = require("../support/game-server-harness.cjs");

const IDS = { host: { uid: 7, sid: "host-session" }, guest: { uid: 9, sid: "guest-session" } };

function setOf(size) {
  return Array.from({ length: size }, (_, index) => ({
    id: index + 1,
    question_text: "Question " + (index + 1),
    options: ["right-" + (index + 1), "wrong-a", "wrong-b", "wrong-c"],
    correct: "right-" + (index + 1),
  }));
}

function rightIndex(question) {
  const sum = question.question.match(/^(\d+) \+ (\d+) = \?$/);
  return sum
    ? question.options.indexOf(String(Number(sum[1]) + Number(sum[2])))
    : question.options.findIndex((option) => option.startsWith("right"));
}

async function openMatch(harness, options = {}) {
  const clients = { host: harness.connect(IDS.host) };
  const created = await clients.host.call("room:create", {
    mode: options.set ? "subject" : "math",
    subjectId: 3,
    visibility: "private",
    teamName: "Host",
    timeLimitSec: options.timeLimitSec ?? 60,
    math: { operations: ["+"], difficulty: "1" },
    opponentType: options.bot ? "bot" : "human",
    bot: options.bot,
  });
  assert.equal(created.ok, true, created.error);
  const match = { code: created.code, created, clients };

  match.join = async () => {
    clients.guest = harness.connect(IDS.guest);
    assert.equal((await clients.guest.call("room:join", { code: match.code, teamName: "Guest" })).ok, true);
  };
  match.sent = (side, event) =>
    harness.emitted.filter((entry) => entry.to === clients[side].id && entry.event === event).map((entry) => entry.payload);
  match.toRoom = (event) =>
    harness.emitted.filter((entry) => entry.to === match.code && entry.event === event).map((entry) => entry.payload);
  match.state = () => match.toRoom("room:state").at(-1);
  match.question = (side) => match.sent(side, "game:question").at(-1);
  match.result = (side) => match.sent(side, "game:answer:self").at(-1);
  match.press = (side, payload = {}) => {
    const question = match.question(side);
    return clients[side].call("game:answer", {
      matchId: match.state().matchId,
      seq: question ? question.seq : 0,
      optionIndex: 0,
      ...payload,
    });
  };
  match.answer = async (side, right) => {
    const question = match.question(side);
    const correct = rightIndex(question);
    const reply = await match.press(side, { optionIndex: right ? correct : (correct + 1) % question.options.length });
    assert.equal(reply.ok, true, reply.error_code);
    return reply;
  };
  match.next = (side) => {
    const { nextAt } = match.state().players[side];
    if (nextAt && nextAt > harness.clock.now) harness.elapse(nextAt - harness.clock.now);
  };
  match.turn = async (side, right) => {
    match.next(side);
    await match.answer(side, right);
  };
  match.drop = (side) => clients[side].drop();
  match.back = (side) => {
    clients[side] = harness.connect({ ...IDS[side], roomCodeHint: match.code });
  };
  match.rematch = async () => {
    assert.equal((await clients.host.call("room:rematch:offer", {})).ok, true);
    const reply = await clients.guest.call("room:rematch:accept", {});
    assert.equal(reply.ok, true, reply.error_code);
  };
  match.start = async () => {
    assert.equal((await clients.host.call("room:start", {})).ok, true);
    harness.elapse(3000);
  };
  return match;
}

function withServer(body, options = {}) {
  return async () => {
    const original = globalThis.fetch;
    globalThis.fetch = async () => ({
      ok: true,
      async json() {
        return { subject: { id: 3, name: "Subject", language: "uz" }, questions: setOf(options.size || 8) };
      },
    });
    const harness = loadGameServer(options);
    try {
      await body(harness);
    } finally {
      harness.dispose();
      globalThis.fetch = original;
    }
  };
}

async function started(harness, options) {
  const match = await openMatch(harness, options);
  await match.join();
  await match.start();
  return match;
}

const savedResults = (harness) => harness.writes.filter((entry) => entry.sql.startsWith("INSERT INTO online_game_results "));

module.exports = { openMatch, started, withServer, rightIndex, savedResults };
