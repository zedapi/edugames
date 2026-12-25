"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { loadQuizServer, startedRoom } = require("./support/quiz-server-harness.cjs");

const ADDRESS = "198.51.100.7";
const LIMITED = { ok: false, error: "Juda ko'p urinish." };
const MISSING = { ok: false, error: "Room topilmadi." };

async function withRoom(run) {
  const harness = loadQuizServer();
  try {
    const room = await startedRoom(harness);
    const seat = await room.player.call("quiz:player:join", { pin: room.pin, nickname: "Pupil" });
    await run(harness, {
      ...room,
      seat: { pin: room.pin, participantId: seat.participantId, reconnectToken: seat.reconnectToken },
      freePin: room.pin === "000000" ? "000001" : "000000",
    });
  } finally {
    harness.dispose();
  }
}

for (const [event, identity] of [["quiz:reconnect", {}], ["quiz:host:restore", { uid: 8 }]]) {
  test(event + " answers 300 requests a minute from one address, however many sockets send them", () =>
    withRoom(async (harness, { seat, freePin }) => {
      const send = () => harness.connect({ ...identity, ip: ADDRESS }).call(event, { ...seat, pin: freePin });
      for (let index = 0; index < 300; index += 1) assert.deepEqual(await send(), MISSING, "request " + index);
      assert.deepEqual(await send(), LIMITED);

      const elsewhere = harness.connect({ ...identity, ip: "198.51.100.8" });
      assert.deepEqual(await elsewhere.call(event, { ...seat, pin: freePin }), MISSING);

      harness.advance(60000);
      assert.deepEqual(await send(), MISSING);
    }));
}

test("a whole class behind one address returns to its seats", () =>
  withRoom(async (harness, { seat }) => {
    for (let index = 0; index < 200; index += 1) {
      assert.equal((await harness.connect({ ip: ADDRESS }).call("quiz:reconnect", seat)).ok, true);
    }
  }));

test("a return is refused with one answer whether the room or the seat is missing", () =>
  withRoom(async (harness, { seat, freePin }) => {
    const visitor = harness.connect({});
    for (const payload of [
      { ...seat, pin: freePin },
      { ...seat, participantId: "pl-other" },
      { ...seat, reconnectToken: "other" },
    ]) {
      assert.deepEqual(await visitor.call("quiz:reconnect", payload), MISSING);
    }

    const other = harness.connect({ uid: 8 });
    assert.deepEqual(await other.call("quiz:host:restore", { pin: seat.pin }), MISSING);
    assert.deepEqual(await other.call("quiz:host:restore", { pin: freePin }), MISSING);
  }));
