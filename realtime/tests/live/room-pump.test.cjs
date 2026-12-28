"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { createFramePool } = require("../../live/frame-assembler.cjs");
const { FRAME_BYTES, STRIP_TOP, WIDTH, coverStrip } = require("../../live/frame-code.cjs");
const { createFramePump } = require("../../live/frame-pump.cjs");
const { createSoundQueue } = require("../../live/sound-queue.cjs");
const { createTape } = require("../../live/tape.cjs");
const { createClock, gameFrame } = require("./support/fakes.cjs");

const CARD = Buffer.alloc(FRAME_BYTES, 1);
const WAITING = Buffer.alloc(FRAME_BYTES, 2);
const NAMES = new Map([
  [CARD, "card"],
  [WAITING, "waiting"],
]);
const LOUD = Buffer.alloc(1470 * 4, 0x20);

function setup(given = {}) {
  const clock = createClock();
  const view = {
    source: "room",
    mode: "room",
    revision: 9,
    generation: 4,
    launches: 4,
    locale: "uz",
    room: { choice: 3, mark: "a".repeat(32) },
  };
  const pool = createFramePool(6);
  const sound = Object.assign(createSoundQueue(clock), given.sound);
  const sent = [];
  const holds = [];
  let stuck = null;
  let quiet = false;
  let stick = false;
  const pump = createFramePump({
    pool,
    sound,
    card: CARD,
    waiting: { uz: WAITING },
    tape: given.tape,
    now: clock.now,
    mono: clock.mono,
    view: () => view,
    onHold: (hold) => holds.at(-1) !== hold && holds.push(hold),
  });
  pump.attach({
    write(bytes, done, voice) {
      sent.push({ kind: NAMES.get(bytes) || "page", bytes, loud: voice.some((byte) => byte !== 0), size: voice.length });
      if (stick) stuck = done;
      else done();
    },
  });
  const paint = (fields = {}) => {
    const slot = pool.take();
    gameFrame({ tick: clock.now() % 2 ** 32, generation: 4, revision: 3, ...fields }).copy(slot.bytes);
    pump.accept(slot);
  };
  const next = (fields) => {
    if (!quiet) sound.push(LOUD);
    if (fields !== null) paint(fields);
    clock.pass(34);
    pump.step();
    return sent.at(-1).kind;
  };
  const many = (count, fields) => Array.from({ length: count }, () => next(fields));
  return {
    clock,
    holds,
    many,
    next,
    paint,
    pool,
    pump,
    sent,
    sound,
    view,
    mute: (value) => (quiet = value),
    stick(value) {
      stick = value;
      if (!value && stuck) stuck();
    },
  };
}

function onAir() {
  const rig = setup();
  rig.many(5);
  assert.deepEqual([rig.sent.at(-1).kind, rig.sent.at(-1).loud], ["page", true]);
  return rig;
}

test("a room shows the page with its sound and always 1,470 samples", () => {
  const rig = onAir();
  assert.deepEqual([rig.sent[0].kind, rig.sent[0].loud], ["waiting", false]);
  assert.equal(rig.pump.shown(), "game");
  assert.ok(rig.sent.every(({ size }) => size === 5880));
  assert.equal(rig.many(60).every((kind) => kind === "page"), true);
});

test("each missing condition gives the waiting picture and silence on that very frame", () => {
  const breaks = {
    "another generation": (rig) => rig.many(3, { generation: 5 }),
    "another choice in the strip": (rig) => rig.many(3, { revision: 2 }),
    "a new choice in the order": (rig) => {
      rig.view.room = { ...rig.view.room, choice: 4 };
      rig.next();
    },
    "nothing chosen": (rig) => {
      rig.view.room = { ...rig.view.room, mark: null };
      rig.next();
    },
    "no page open": (rig) => {
      rig.view.generation = null;
      rig.next();
    },
    "scene 0": (rig) => rig.many(3, { scene: 0 }),
    "scene 3": (rig) => rig.many(3, { scene: 3 }),
    "scene 4": (rig) => rig.many(3, { scene: 4 }),
    "an old beat": (rig) => rig.many(3, { tick: (rig.clock.now() - 1100) % 2 ** 32 }),
    "a picture without a strip": (rig) => {
      const slot = rig.pool.take();
      slot.bytes.fill(200);
      rig.pump.accept(slot);
      rig.next(null);
    },
    "a lost capture": (rig) => {
      rig.pump.drop();
      rig.next(null);
    },
  };
  Object.entries(breaks).forEach(([name, harm]) => {
    const rig = onAir();
    harm(rig);
    assert.equal(rig.sent.at(-1).kind, "waiting", name);
    rig.next(null);
    assert.equal(rig.sent.at(-1).loud, false, name);
  });
});

test("with no page open even a strip of generation 0 shows nothing", () => {
  const rig = setup();
  rig.view.generation = null;
  assert.ok(rig.many(10, { generation: 0 }).every((kind) => kind === "waiting"));
  rig.view.generation = 65536;
  assert.equal(rig.many(3, { generation: 0 }).at(-1), "page");
});

test("a beat is good below 1,000 ms", () => {
  for (const [age, kind] of [
    [960, "page"],
    [1000, "waiting"],
  ]) {
    const rig = onAir();
    const tick = (rig.clock.now() + 68 - age) % 2 ** 32;
    rig.many(3, { tick });
    assert.equal(rig.sent.at(-1).kind, kind, String(age));
  }
});

test("without sound for 500 ms the page goes, and the pictures go on", () => {
  const rig = onAir();
  rig.mute(true);
  const kinds = rig.many(30);
  assert.equal(kinds.indexOf("waiting"), 13);
  assert.ok(kinds.slice(13).every((kind) => kind === "waiting"));
  rig.mute(false);
  assert.equal(rig.many(28).includes("page"), false);
  assert.equal(rig.many(6).at(-1), "page");
});

test("hidden gives the card at once and Show the page at once", () => {
  const rig = onAir();
  rig.view.mode = "card";
  rig.view.revision = 10;
  assert.equal(rig.next(), "card");
  rig.many(30);
  assert.deepEqual([rig.sent.at(-1).kind, rig.sent.at(-1).loud], ["card", false]);
  rig.view.mode = "room";
  rig.view.revision = 11;
  assert.equal(rig.next(), "page");
  assert.equal(rig.pump.writtenRevision(), 11);
  assert.equal(rig.holds.length, 0);
});

test("after a loss the page needs one good second, a new choice does not", () => {
  const rig = onAir();
  rig.many(35, null);
  assert.equal(rig.sent.at(-1).kind, "waiting");
  const kinds = rig.many(40);
  const back = kinds.indexOf("page");
  assert.ok(back >= 29 && back <= 32, String(back));

  rig.many(35, null);
  rig.view.room = { ...rig.view.room, choice: 4 };
  rig.view.generation = 5;
  assert.ok(rig.many(3, { generation: 5, revision: 4 }).includes("page"));
  assert.equal(rig.holds.at(-1).outcome, "replaced");
});

test("a gap inside the second starts it again", () => {
  const rig = onAir();
  rig.many(35, null);
  rig.many(20);
  rig.many(33, null);
  assert.equal(rig.many(28).includes("page"), false);
  assert.equal(rig.many(6).at(-1), "page");
});

test("the end of a match is no loss, so a rematch is shown at once", () => {
  const rig = onAir();
  rig.many(20, { scene: 0 });
  assert.deepEqual([rig.sent.at(-1).kind, rig.pump.holding(), rig.holds.length], ["waiting", false, 0]);
  assert.ok(rig.many(3, { scene: 1 }).includes("page"));
});

test("the strip rows become a copy of the row above and nothing else changes", () => {
  const rig = onAir();
  const { bytes } = rig.sent.at(-1);
  assert.ok(bytes.every((byte) => byte === 200));
  const frame = Buffer.alloc(FRAME_BYTES);
  for (let at = 0; at < frame.length; at += 1) frame[at] = at % 251;
  const before = Buffer.from(frame);
  coverStrip(frame);
  const luma = (row, source = frame) => source.subarray(row * WIDTH, (row + 1) * WIDTH);
  assert.equal(luma(STRIP_TOP - 1).equals(luma(STRIP_TOP - 1, before)), true);
  assert.equal(luma(STRIP_TOP).equals(luma(STRIP_TOP - 1)) && luma(1079).equals(luma(STRIP_TOP - 1)), true);
  const half = WIDTH / 2;
  for (const plane of [WIDTH * 1080, WIDTH * 1080 + half * 540]) {
    const chroma = (row) => frame.subarray(plane + row * half, plane + (row + 1) * half);
    assert.equal(chroma(532).equals(chroma(531)) && chroma(539).equals(chroma(531)), true);
    assert.equal(chroma(531).equals(before.subarray(plane + 531 * half, plane + 532 * half)), true);
  }
  assert.equal(frame.subarray(0, STRIP_TOP * WIDTH).equals(before.subarray(0, STRIP_TOP * WIDTH)), true);
});

test("a language without a waiting picture gets the card in its place, under its own name", () => {
  const rig = setup();
  rig.view.locale = "de";
  assert.equal(rig.next(null), "card");
  assert.equal(rig.pump.shown(), "waiting");
});

test("a skipped second of pictures throws its sound away and no slot is lost", () => {
  let skipped = 0;
  const overdue = [];
  const take = (audible, owed) => {
    overdue.push(owed);
    return Buffer.alloc(5880);
  };
  const rig = setup({ sound: { take, skip: (count) => (skipped += count) } });
  rig.many(5);
  rig.stick(true);
  rig.next();
  rig.clock.pass(1000);
  rig.stick(false);
  rig.pump.step();
  assert.ok(rig.pump.dropped() > 10);
  assert.equal(skipped, rig.pump.dropped());
  assert.deepEqual(overdue.slice(-7), [14, 13, 12, 11, 10, 9, 8]);
  rig.many(60);
  assert.equal(rig.sent.at(-1).kind, "page");
  rig.pump.drop();
  assert.equal(rig.pool.available(), 6);
});

function withTape(resting) {
  const rig = setup({ tape: createTape({ track: Buffer.alloc(44100 * 4, 0x10) }) });
  Object.assign(rig.view, { sound: { music: true, effects: true }, resting, heard: { music: true, effects: true } });
  return rig;
}

test("the waiting picture has music only while nothing is expected", () => {
  const rig = withTape(true);
  rig.many(12, null);
  assert.deepEqual([rig.sent.at(-1).kind, rig.sent.at(-1).loud, rig.pump.heard()], ["waiting", true, { music: true, effects: true }]);

  rig.view.resting = false;
  rig.many(10, null);
  assert.deepEqual([rig.sent.at(-1).kind, rig.sent.at(-1).loud, rig.pump.heard()], ["waiting", false, null]);

  const lost = withTape(false);
  lost.many(5);
  assert.deepEqual([lost.sent.at(-1).kind, lost.pump.heard()], ["page", { music: true, effects: true }]);
  lost.pump.drop();
  assert.ok(lost.many(40, null).every((kind) => kind === "waiting"));
  assert.deepEqual([lost.sent.slice(-38).some(({ loud }) => loud), lost.pump.heard()], [false, null]);
});

test("the switch of the music rules the waiting picture, and hidden is silent on the next frame but one", () => {
  const rig = withTape(true);
  rig.many(12, null);
  rig.view.sound = { music: false, effects: true };
  rig.next(null);
  assert.equal(rig.pump.heard(), null);
  rig.many(9, null);
  assert.deepEqual([rig.sent.at(-1).loud, rig.pump.heard()], [false, { music: false, effects: true }]);

  rig.view.sound = { music: true, effects: true };
  rig.many(12, null);
  rig.view.mode = "card";
  rig.many(2, null);
  assert.deepEqual([rig.sent.at(-1).kind, rig.sent.at(-1).loud, rig.pump.heard()], ["card", false, null]);
  rig.pump.detach();
  assert.equal(rig.pump.heard(), null);
});

test("an encoder that is lost takes the sound in force with it", () => {
  for (const rig of [withTape(true), withTape(false)]) {
    rig.many(12, rig.view.resting ? null : {});
    assert.deepEqual(rig.pump.heard(), { music: true, effects: true });
    rig.pump.detach();
    assert.equal(rig.pump.heard(), null);
  }
});
