"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { loadQuizServer, startedRoom } = require("./support/quiz-server-harness.cjs");

function profile(client) {
  const me = client.lastState().players.find((player) => player.isMe);
  return { nickname: me.nickname, avatar: me.avatar };
}

async function withRoom(run) {
  const harness = loadQuizServer();
  try {
    await run(await startedRoom(harness));
  } finally {
    harness.dispose();
  }
}

test("a player who joins again while the room waits takes the new name and avatar", () =>
  withRoom(async ({ player, pin }) => {
    assert.equal((await player.call("quiz:player:join", { pin, nickname: "Second", avatar: "owl" })).ok, true);
    assert.deepEqual(profile(player), { nickname: "Second", avatar: "owl" });
  }));

test("a player who joins again after the start keeps the first name and avatar", () =>
  withRoom(async ({ host, player, pin }) => {
    assert.equal((await player.call("quiz:player:join", { pin, nickname: "First", avatar: "cat" })).ok, true);
    assert.equal((await host.call("quiz:host:start", {})).ok, true);

    const again = await player.call("quiz:player:join", { pin, nickname: "Second", avatar: "owl" });
    assert.equal(again.ok, true);
    assert.deepEqual(profile(player), { nickname: "First", avatar: "cat" });

    assert.equal((await player.call("quiz:player:answer", { questionIndex: 1, optionIndex: 0 })).ok, true);
    assert.equal((await player.call("quiz:player:join", { pin, nickname: "Third", avatar: "fox" })).ok, true);
    assert.deepEqual(profile(player), { nickname: "First", avatar: "cat" });
  }));

test("the avatar picker is refused after the start", () =>
  withRoom(async ({ host, player, pin }) => {
    assert.equal((await player.call("quiz:player:join", { pin, nickname: "First", avatar: "cat" })).ok, true);
    assert.equal((await host.call("quiz:host:start", {})).ok, true);
    assert.equal((await player.call("quiz:player:update-profile", { avatar: "owl", nickname: "Second" })).ok, false);
    assert.deepEqual(profile(player), { nickname: "First", avatar: "cat" });
  }));
