"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { createFrameAssembler, createFramePool } = require("../../live/frame-assembler.cjs");
const { FRAME_BYTES, GROUND, STRIP_TOP, WIDTH, decodeFrame } = require("../../live/frame-code.cjs");
const { CARD_HOLD_MS, FPS, MAX_AGE_MS, MAX_BURST, MAX_OWED, createFramePump } = require("../../live/frame-pump.cjs");
const { HOLD_LOG_MS, createHoldLog } = require("../../live/hold-log.cjs");
const { createClock, gameFrame } = require("./support/fakes.cjs");

const CARD = Buffer.alloc(FRAME_BYTES, 1);

function setup(options = {}) {
  const clock = createClock();
  const view = { mode: "game", revision: 1, generation: 1 };
  const pool = createFramePool(5);
  const lines = [];
  const log = { event: (name, fields) => lines.push([name, fields]) };
  const onHold = createHoldLog({ log, mono: clock.mono });
  const pump = createFramePump({ pool, card: CARD, now: clock.now, mono: clock.mono, view: () => view, onHold, ...options });
  const assembler = createFrameAssembler({ pool, onFrame: pump.accept });
  const sent = [];
  const times = [];
  const pending = [];
  let last = null;
  let stuck = false;
  pump.attach({
    write(bytes, done) {
      sent.push(bytes === CARD ? "card" : "game");
      times.push(clock.mono());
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
    times,
    lines,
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

test("a written frame is passed on with its bytes and the revision it was chosen for", () => {
  const records = [];
  const rig = setup({ onWritten: (record) => records.push([record.bytes, record.shown]) });
  assert.equal(rig.pump.writtenRevision(), null);
  rig.next();
  assert.deepEqual([records.at(-1)[0] === CARD, records.at(-1)[1], rig.pump.writtenRevision()], [true, "card", 1]);
  rig.view.revision = 2;
  rig.paint({ revision: 2 });
  rig.stick(true);
  rig.next();
  rig.view.revision = 3;
  assert.equal(rig.pump.writtenRevision(), 1);
  rig.stick(false);
  assert.deepEqual([records.at(-1)[0] === rig.last(), records.at(-1)[1], rig.pump.writtenRevision()], [true, "game", 2]);
  rig.pump.detach();
  assert.equal(rig.pump.writtenRevision(), null);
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

function changes(rig) {
  return rig.sent.flatMap((kind, index) => (index && kind !== rig.sent[index - 1] ? [{ frame: index, at: rig.times[index] }] : []));
}

function busiest(rig) {
  const all = changes(rig);
  return Math.max(
    ...all.map((first) => all.filter((next) => next.at >= first.at && next.at - first.at < 1000).length),
    ...all.map((first) => all.filter((next) => next.frame >= first.frame && next.frame - first.frame < FPS).length),
  );
}

function play(rig, frames, age = 0) {
  return Array.from({ length: frames }, () => {
    rig.clock.pass(34);
    rig.paint({ revision: rig.view.revision, tick: (rig.clock.now() - age) % 2 ** 32 });
    rig.pump.step();
    return rig.sent[rig.sent.length - 1];
  });
}

function lose(rig) {
  play(rig, 3);
  rig.pump.drop();
  assert.equal(rig.next(), "card");
}

for (const [fresh, stale] of [
  [1, 1],
  [3, 2],
  [12, 1],
  [28, 1],
  [33, 1],
  [40, 1],
]) {
  test("a source at the age limit changes the picture at most twice a second: " + fresh + " fresh, " + stale + " stale", () => {
    const rig = setup();
    for (let round = 0; round < 300 / (fresh + stale); round += 1) {
      play(rig, fresh, MAX_AGE_MS - 1);
      play(rig, stale, MAX_AGE_MS);
    }
    assert.ok(rig.sent.includes("game") && rig.sent.includes("card"));
    assert.ok(busiest(rig) <= 2, busiest(rig) + " changes in one second");
  });
}

test("after a lost picture the card stays for a second and the game follows", () => {
  const rig = setup();
  lose(rig);
  const lostAt = rig.times.at(-1);
  const kinds = play(rig, 40);
  const back = kinds.indexOf("game");
  assert.ok(kinds.slice(back).every((kind) => kind === "game"));
  const took = changes(rig).at(-1).at - lostAt;
  assert.ok(took >= CARD_HOLD_MS && took < CARD_HOLD_MS + 100, "back after " + took);
});

test("a picture that fails again during the second starts it anew", () => {
  const rig = setup();
  lose(rig);
  assert.ok(play(rig, 25).every((kind) => kind === "card"));
  assert.deepEqual(play(rig, 1, MAX_AGE_MS), ["card"]);
  assert.ok(play(rig, 29).every((kind) => kind === "card"));
  assert.equal(play(rig, 5).at(-1), "game");
});

test("a picture that returns after a long silence still has to last a second", () => {
  const rig = setup();
  lose(rig);
  for (let index = 0; index < 60; index += 1) assert.equal(rig.next(), "card");
  assert.ok(play(rig, 29).every((kind) => kind === "card"));
  assert.equal(play(rig, 5).at(-1), "game");
});

test("a stalled output owes the viewer a second of card, not only a second of time", () => {
  const rig = setup();
  lose(rig);
  const from = rig.sent.length;
  play(rig, 2);
  rig.stick(true);
  play(rig, 60);
  rig.stick(false);
  play(rig, 40);
  assert.ok(rig.sent.indexOf("game", from) - from >= FPS);
});

test("hide cuts at once, and resume or a new revision waits for its first frame only", () => {
  const rig = setup();
  play(rig, 3);
  Object.assign(rig.view, { mode: "card", revision: 2 });
  assert.equal(rig.next(), "card");
  play(rig, 3);
  Object.assign(rig.view, { mode: "game", revision: 3 });
  assert.equal(rig.next(), "card");
  assert.deepEqual(play(rig, 1), ["game"]);
  rig.view.revision = 4;
  assert.equal(rig.next(), "card");
  assert.deepEqual(play(rig, 1), ["game"]);
});

test("the end scene follows the game without a wait", () => {
  const rig = setup();
  play(rig, 3);
  rig.view.mode = "end";
  assert.equal(rig.next(), "card");
  rig.paint({ scene: 4 });
  assert.equal(rig.next(), "game");
});

test("a second that passed while hidden is not asked for again on resume", () => {
  const rig = setup();
  lose(rig);
  Object.assign(rig.view, { mode: "card", revision: 2 });
  play(rig, 35);
  Object.assign(rig.view, { mode: "game", revision: 3 });
  assert.equal(rig.next(), "card");
  assert.deepEqual(play(rig, 1), ["game"]);
});

test("a dead source while hidden does not count towards the second", () => {
  const rig = setup();
  lose(rig);
  rig.view.mode = "card";
  play(rig, 35, MAX_AGE_MS);
  rig.view.mode = "game";
  assert.deepEqual(play(rig, 1), ["card"]);
});

test("a new revision does not shorten the second after a lost picture", () => {
  const rig = setup();
  lose(rig);
  rig.view.revision = 2;
  assert.ok(play(rig, 29).every((kind) => kind === "card"));
  assert.equal(play(rig, 5).at(-1), "game");
});

test("an older revision that comes back during the second starts it anew", () => {
  const rig = setup();
  rig.view.revision = 2;
  lose(rig);
  play(rig, 25);
  rig.paint({ revision: 1 });
  assert.equal(rig.next(), "card");
  assert.ok(play(rig, 29).every((kind) => kind === "card"));
  assert.equal(play(rig, 5).at(-1), "game");
});

test("an output that catches up does not shorten the second", () => {
  const rig = setup();
  play(rig, 3);
  rig.clock.pass(450);
  rig.pump.drop();
  rig.pump.step();
  assert.equal(rig.sent.at(-1), "card");
  play(rig, 40);
  const [lost, back] = changes(rig).slice(-2);
  assert.ok(back.at - lost.at >= CARD_HOLD_MS, "back after " + (back.at - lost.at));
});

for (const [name, leave] of [
  ["a lost picture", lose],
  ["a good picture", (rig) => play(rig, 3)],
]) {
  test("a new encoder waits for its first frame only, after " + name, () => {
    const rig = setup();
    leave(rig);
    rig.pump.drop();
    const kinds = [];
    rig.pump.attach({
      write(bytes, done) {
        kinds.push(bytes === CARD ? "card" : "game");
        done();
      },
    });
    rig.pump.step();
    rig.clock.pass(34);
    rig.paint();
    rig.pump.step();
    assert.deepEqual(kinds, ["card", "game"]);
  });
}

test("a hold is logged once when it starts and once when it ends", () => {
  const rig = setup();
  play(rig, 3);
  play(rig, 1, MAX_AGE_MS);
  assert.deepEqual(rig.lines, [["hold_started", { cause: "stale", held_ms: 0, skipped: 0 }]]);
  play(rig, 10);
  play(rig, 1, MAX_AGE_MS);
  play(rig, 10);
  play(rig, 2, MAX_AGE_MS);
  rig.view.generation = 2;
  play(rig, 3);
  for (let index = 0; index < 40; index += 1) {
    rig.clock.pass(34);
    rig.paint({ generation: 2 });
    rig.pump.step();
  }
  assert.equal(rig.lines.length, 2);
  const [name, fields] = rig.lines[1];
  assert.equal(name, "hold_ended");
  assert.ok(fields.held_ms > 1900 && fields.held_ms < 2000, String(fields.held_ms));
  assert.deepEqual({ ...fields, held_ms: 0 }, { cause: "stale", outcome: "recovered", held_ms: 0, restarts: 2, relaunches: 1 });
});

for (const [cause, by, spoil] of [
  ["no_frame", "a lost capture", (rig) => rig.pump.drop()],
  ["invalid", "a picture without a code", (rig) => rig.assembler.push(Buffer.alloc(FRAME_BYTES, 235))],
  ["invalid", "another revision", (rig) => rig.paint({ revision: 9 })],
  [
    "no_frame",
    "a lost capture after an unreadable picture",
    (rig) => {
      rig.assembler.push(Buffer.alloc(FRAME_BYTES, 235));
      play(rig, 1);
      rig.pump.drop();
    },
  ],
  ["stale", "an old picture", (rig) => rig.clock.pass(MAX_AGE_MS)],
]) {
  test("the cause of a hold is named: " + cause + " by " + by, () => {
    const rig = setup();
    play(rig, 3);
    spoil(rig);
    rig.next();
    assert.equal(rig.lines[0][1].cause, cause);
  });
}

test("a source that keeps failing leaves two lines a minute, and the long hold is still named", () => {
  const rig = setup();
  for (let round = 0; round < 30; round += 1) {
    play(rig, 33);
    play(rig, 1, MAX_AGE_MS);
  }
  assert.deepEqual(rig.lines.map(([name]) => name), ["hold_started", "hold_ended"]);
  for (let index = 0; index < HOLD_LOG_MS / 34; index += 1) rig.next();
  assert.deepEqual(rig.lines.map(([name]) => name), ["hold_started", "hold_ended", "hold_started"]);
  const { cause, held_ms: heldMs, skipped } = rig.lines[2][1];
  assert.equal(cause, "stale");
  assert.ok(heldMs > 20000 && skipped > 20, heldMs + " " + skipped);
  for (let index = 0; index < HOLD_LOG_MS / 34; index += 1) rig.next();
  assert.equal(rig.lines.length, 3);
  play(rig, 40);
  lose(rig);
  assert.deepEqual(rig.lines.slice(3).map(([name, fields]) => [name, fields.skipped]), [["hold_ended", undefined], ["hold_started", 0]]);
});

test("a hold ends with its encoder", () => {
  const rig = setup();
  lose(rig);
  assert.equal(rig.pump.holding(), true);
  rig.pump.detach();
  assert.equal(rig.pump.holding(), false);
  assert.deepEqual([rig.lines.length, rig.lines[1][1].outcome], [2, "closed"]);
});

test("a missing game is measured over written frames, and only while the game is asked for", () => {
  const rig = setup();
  const length = () => rig.pump.missing() && rig.pump.missing().until - rig.pump.missing().since;
  play(rig, 3);
  assert.equal(rig.pump.missing(), null);
  play(rig, 60, MAX_AGE_MS);
  const before = length();
  assert.ok(before > 1900 && before < 2050, String(before));
  rig.stick(true);
  play(rig, 60, MAX_AGE_MS);
  assert.ok(length() - before <= 34);
  rig.stick(false);
  rig.view.mode = "card";
  rig.next();
  assert.equal(rig.pump.missing(), null);
  rig.view.mode = "game";
  rig.next();
  assert.equal(length(), 0);
  rig.pump.detach();
  assert.equal(rig.pump.missing(), null);
});
