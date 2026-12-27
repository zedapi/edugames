"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { createFrameAssembler, createFramePool } = require("../../live/frame-assembler.cjs");
const { FRAME_BYTES, GROUND, STRIP_TOP, WIDTH, decodeFrame } = require("../../live/frame-code.cjs");
const { MAX_AGE_MS, MAX_BURST, MAX_OWED, createFramePump } = require("../../live/frame-pump.cjs");
const { createClock, gameFrame } = require("./support/fakes.cjs");

const CARD = Buffer.alloc(FRAME_BYTES, 1);

function setup() {
  const clock = createClock();
  const view = { mode: "game", revision: 1, generation: 1 };
  const pool = createFramePool(5);
  const pump = createFramePump({ pool, card: CARD, now: clock.now, mono: clock.mono, view: () => view });
  const assembler = createFrameAssembler({ pool, onFrame: pump.accept });
  const sent = [];
  const pending = [];
  let last = null;
  let stuck = false;
  pump.attach({
    write(bytes, done) {
      sent.push(bytes === CARD ? "card" : "game");
      last = bytes;
      if (stuck) pending.push(done);
      else done();
    },
  });
  return {
    clock,
    view,
    pool,
    pump,
    last: () => last,
    assembler,
    sent,
    paint: (fields = {}) => assembler.push(gameFrame({ tick: clock.now() % 2 ** 32, ...fields })),
    next() {
      const before = sent.length;
      clock.pass(34);
      pump.step();
      assert.equal(sent.length > before, true);
      return sent[sent.length - 1];
    },
    stick(value) {
      stuck = value;
      if (!value) pending.splice(0).forEach((done) => done());
    },
  };
}

test("a fresh frame is forwarded with its strip overwritten and the rest untouched", () => {
  const rig = setup();
  rig.paint();
  assert.equal(rig.next(), "game");
  const out = rig.last();
  assert.equal(decodeFrame(out), null);
  assert.ok(out.subarray(STRIP_TOP * WIDTH, WIDTH * 1080).every((byte) => byte === GROUND.y));
  assert.equal(out[0], 200);
});

test("no capture gives the card", () => {
  assert.equal(setup().next(), "card");
});

test("hidden cuts a held valid frame on the next output frame", () => {
  const rig = setup();
  rig.paint();
  assert.equal(rig.next(), "game");
  rig.view.mode = "card";
  assert.equal(rig.next(), "card");
});

test("a stale tick gives the card", () => {
  const rig = setup();
  rig.paint({ tick: (rig.clock.now() - MAX_AGE_MS) % 2 ** 32 });
  assert.equal(rig.next(), "card");
});

test("a tick from the future gives the card", () => {
  const rig = setup();
  rig.paint({ tick: (rig.clock.now() + 500) % 2 ** 32 });
  assert.equal(rig.next(), "card");
});

test("a tick is compared across the 32-bit wrap", () => {
  const rig = setup();
  rig.clock.setWall(2 ** 32 - (rig.clock.now() % 2 ** 32) + 10);
  rig.paint({ tick: 2 ** 32 - 50 });
  assert.equal(rig.next(), "game");
  rig.paint({ tick: 2 ** 32 - 1000 });
  assert.equal(rig.next(), "card");
});

test("another browser generation gives the card", () => {
  const rig = setup();
  rig.paint({ generation: 2 });
  assert.equal(rig.next(), "card");
});

test("an older revision gives the card", () => {
  const rig = setup();
  rig.view.revision = 2;
  rig.paint({ revision: 1 });
  assert.equal(rig.next(), "card");
});

test("the revision is compared modulo 2^16", () => {
  const rig = setup();
  rig.view.revision = 65536 + 9;
  rig.paint({ revision: 9 });
  assert.equal(rig.next(), "game");
});

test("a frozen capture turns into the card once the held frame is old", () => {
  const rig = setup();
  rig.paint();
  const kinds = Array.from({ length: 30 }, () => rig.next());
  assert.equal(kinds[0], "game");
  assert.equal(kinds.indexOf("card"), Math.floor((MAX_AGE_MS - 1) / 34));
  assert.ok(kinds.slice(kinds.indexOf("card")).every((kind) => kind === "card"));
});

test("a picture without a code replaces a valid one with the card", () => {
  const rig = setup();
  rig.paint();
  rig.assembler.push(Buffer.alloc(FRAME_BYTES, 235));
  assert.equal(rig.next(), "card");
});

test("losing the capture drops the held frame", () => {
  const rig = setup();
  rig.paint();
  rig.pump.drop();
  assert.equal(rig.next(), "card");
});

test("the closing mode admits only the end scene", () => {
  const rig = setup();
  rig.view.mode = "end";
  rig.paint({ scene: 1 });
  assert.equal(rig.next(), "card");
  rig.paint({ scene: 4 });
  assert.equal(rig.next(), "game");
});

test("frames are assembled from any chunk boundary", () => {
  const rig = setup();
  const bytes = Buffer.concat([gameFrame({ tick: 1 }), gameFrame({ tick: rig.clock.now() % 2 ** 32 })]);
  for (let offset = 0; offset < bytes.length; offset += 65521) rig.assembler.push(bytes.subarray(offset, offset + 65521));
  assert.equal(rig.next(), "game");
  assert.equal(rig.assembler.skipped(), 0);
});

test("a stuck encoder holds one frame, never a queue, and buffers stay bounded", () => {
  const rig = setup();
  rig.paint();
  rig.stick(true);
  rig.next();
  const before = rig.sent.length;
  for (let index = 0; index < 40; index += 1) {
    rig.clock.pass(34);
    rig.paint();
    rig.pump.step();
  }
  assert.equal(rig.sent.length, before);
  assert.ok(rig.pump.dropped() >= 40 - MAX_OWED);
  assert.ok(rig.pool.available() >= 1);
  rig.stick(false);
  assert.ok(rig.sent.length - before <= MAX_OWED + 1);
  rig.pump.drop();
  assert.equal(rig.pool.available(), 5);
});

test("the output keeps 30 frames a second when ticks come late", () => {
  const rig = setup();
  for (let index = 0; index < 100; index += 1) {
    rig.clock.pass(index % 2 ? 90 : 10);
    rig.pump.step();
  }
  assert.equal(rig.sent.length, 151);
  assert.equal(rig.pump.dropped(), 0);
});

test("a caller learns of the first frame chosen after its command, not of one already under way", async () => {
  const rig = setup();
  rig.paint();
  rig.stick(true);
  rig.clock.pass(34);
  rig.pump.step();
  rig.view.mode = "card";
  let answer = null;
  rig.pump.settled(null).then((record) => {
    answer = record;
  });
  await null;
  assert.equal(answer, null);
  rig.stick(false);
  rig.next();
  await null;
  await null;
  assert.equal(answer.shown, "card");
});

test("a clock that jumps an hour costs a few frames, and the rest are counted as dropped", () => {
  const rig = setup();
  rig.next();
  const before = rig.sent.length;
  rig.clock.pass(3600000);
  rig.pump.step();
  assert.equal(rig.sent.length - before, MAX_BURST);
  assert.equal(rig.pump.dropped(), 108000 - MAX_OWED);
  for (let index = 0; index < 1000; index += 1) rig.pump.step();
  assert.equal(rig.sent.length - before, MAX_OWED);
});

test("a clock that stands still or goes back writes nothing more", () => {
  const rig = setup();
  rig.next();
  const before = rig.sent.length;
  for (let index = 0; index < 1000; index += 1) rig.pump.step();
  rig.clock.pass(-3600000);
  for (let index = 0; index < 1000; index += 1) rig.pump.step();
  assert.equal(rig.sent.length, before);
});

test("an encoder that never drains gets one frame however far the clock runs", () => {
  const rig = setup();
  rig.stick(true);
  rig.next();
  const before = rig.sent.length;
  for (let index = 0; index < 100; index += 1) {
    rig.clock.pass(3600000);
    rig.pump.step();
  }
  assert.equal(rig.sent.length, before);
});
