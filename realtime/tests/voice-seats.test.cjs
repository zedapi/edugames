"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { loadGameServer, waitingRoom } = require("./support/game-server-harness.cjs");

const SIGN_IN = "Ovozli aloqa uchun ikkala o'yinchi ham hisobiga kirgan bo'lishi kerak.";
const OFFER = { data: { description: { type: "offer", sdp: "v=0" } } };

async function withServer(run, options) {
  const harness = loadGameServer(options);
  try {
    await run(harness);
  } finally {
    harness.dispose();
  }
}

async function join(harness, code, identity) {
  const client = harness.connect(identity);
  assert.equal((await client.call("room:join", { code, teamName: "Guest" })).ok, true);
  return client;
}

async function stateOf(client) {
  return (await client.call("room:sync", {})).state;
}

test("two signed-in players of a private room turn voice on and reach each other", () =>
  withServer(async (harness) => {
    const { host, code } = await waitingRoom(harness);
    const guest = await join(harness, code, { uid: 9 });
    assert.equal((await stateOf(host)).voiceAllowed, true);
    assert.deepEqual(await host.call("voice:toggle", { enabled: true }), { ok: true, enabled: true });
    assert.deepEqual(await guest.call("voice:toggle", { enabled: true }), { ok: true, enabled: true });
    assert.deepEqual(await host.call("voice:signal", OFFER), { ok: true });
  }));

test("a seat without an account keeps voice off for both players", () =>
  withServer(async (harness) => {
    const { host, code } = await waitingRoom(harness);
    const guest = await join(harness, code, {});
    const state = await stateOf(host);
    assert.equal(state.voiceAllowed, false);
    for (const client of [host, guest]) {
      for (const enabled of [true, false]) {
        assert.deepEqual(await client.call("voice:toggle", { enabled }), { ok: false, error: SIGN_IN });
      }
      assert.deepEqual(await client.call("voice:signal", OFFER), { ok: false, error: SIGN_IN });
    }
    assert.equal((await stateOf(host)).players.host.voiceEnabled, false);
  }));

test("the state says whether voice may be used and nothing about the accounts", () =>
  withServer(async (harness) => {
    const { host, code } = await waitingRoom(harness);
    await join(harness, code, { uid: 912345 });
    const state = await stateOf(host);
    assert.equal(JSON.stringify(state).includes("912345"), false);
    assert.equal("userId" in state.players.guest, false);
  }));

test("voice waits for the second seat", () =>
  withServer(async (harness) => {
    const { host } = await waitingRoom(harness);
    assert.equal((await stateOf(host)).voiceAllowed, false);
    assert.deepEqual(await host.call("voice:toggle", { enabled: true }), { ok: false, error: SIGN_IN });
  }));

test("voice follows the guest seat while players come and go", () =>
  withServer(async (harness) => {
    const { host, code } = await waitingRoom(harness);
    const first = await join(harness, code, { uid: 9 });
    assert.equal((await host.call("voice:toggle", { enabled: true })).ok, true);

    assert.equal((await first.call("room:leave", {})).ok, true);
    let state = await stateOf(host);
    assert.equal(state.voiceAllowed, false);
    assert.equal(state.players.host.voiceEnabled, false);

    const visitor = await join(harness, code, {});
    assert.equal((await stateOf(host)).voiceAllowed, false);
    assert.equal((await visitor.call("room:leave", {})).ok, true);

    await join(harness, code, { uid: 10 });
    state = await stateOf(host);
    assert.equal(state.voiceAllowed, true);
    assert.equal(state.players.host.voiceEnabled, false);
  }));

test("a visitor who takes the seat of a player who dropped turns voice off", () =>
  withServer(async (harness) => {
    const { host, code } = await waitingRoom(harness);
    const first = await join(harness, code, { uid: 9 });
    assert.equal((await host.call("voice:toggle", { enabled: true })).ok, true);
    first.drop();
    await join(harness, code, {});
    const state = await stateOf(host);
    assert.equal(state.voiceAllowed, false);
    assert.equal(state.players.host.voiceEnabled, false);
  }));

test("a public room stays without voice for signed-in players", () =>
  withServer(async (harness) => {
    const host = harness.connect({ uid: 7 });
    const created = await host.call("room:create", {
      mode: "math",
      visibility: "public",
      teamName: "Host",
      timeLimitSec: 60,
      math: { operations: ["+"], difficulty: "1" },
      opponentType: "human",
    });
    assert.equal(created.visibility, "public");
    await join(harness, created.code, { uid: 9 });
    assert.equal((await stateOf(host)).voiceAllowed, false);
    const refusal = { ok: false, error: "Ochiq roomda ovozli aloqa o'chirilgan." };
    assert.deepEqual(await host.call("voice:toggle", { enabled: true }), refusal);
    assert.deepEqual(await host.call("voice:signal", OFFER), refusal);
  }, { env: { GAME_ONLINE_PUBLIC_ROOMS_ENABLED: "1" } }));

test("a room against the computer has no voice", () =>
  withServer(async (harness) => {
    const { host } = await waitingRoom(harness, { opponentType: "bot" });
    assert.equal((await stateOf(host)).voiceAllowed, false);
    assert.equal((await host.call("voice:toggle", { enabled: true })).ok, false);
  }));
