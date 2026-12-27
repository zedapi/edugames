"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { FADE_SAMPLES, FRAME_BYTES, FRESH_MS, createSoundQueue } = require("../../live/sound-queue.cjs");
const { CEILING, GAIN, createSoundGain } = require("../../live/sound-gain.cjs");
const { createClock } = require("./support/fakes.cjs");

const GIVEN = 6000;
const LEVEL = Math.round(GIVEN * GAIN);
const samples = (ms, value = GIVEN) => {
  const bytes = Buffer.alloc(Math.round(44.1 * ms) * 4);
  for (let at = 0; at < bytes.length; at += 2) bytes.writeInt16LE(value, at);
  return bytes;
};
const left = (sound) => Array.from({ length: sound.length / 4 }, (_, index) => sound.readInt16LE(index * 4));

function setup() {
  const clock = createClock();
  const queue = createSoundQueue(clock);
  return { clock, queue };
}

function largestStep(values, from = 0) {
  let previous = from;
  return values.reduce((most, value) => {
    const step = Math.abs(value - previous);
    previous = value;
    return Math.max(most, step);
  }, 0);
}

test("every frame takes exactly 1,470 samples, also when nothing was captured", () => {
  const { queue } = setup();
  assert.equal(FRAME_BYTES, 1470 * 4);
  const empty = queue.take(true);
  assert.deepEqual([empty.length, empty.every((byte) => byte === 0)], [FRAME_BYTES, true]);
  queue.push(samples(80));
  assert.equal(queue.take(true).length, FRAME_BYTES);
  assert.ok(Math.abs(queue.level() - (80 - 1000 / 30)) < 0.1);
});

test("sound starts only with 40 ms to spare after a frame and never holds more than 100 ms", () => {
  const { queue } = setup();
  queue.push(samples(72));
  assert.ok(left(queue.take(true)).every((value) => value === 0));
  queue.push(samples(2));
  assert.equal(left(queue.take(true)).at(-1), LEVEL);
  queue.push(samples(900));
  queue.take(true);
  assert.ok(Math.abs(queue.level() - 40) < 0.1);
  queue.push(samples(1200));
  assert.ok(queue.level() < 75);
});

test("a queue that stays too long is cut back to 40 ms after a frame", () => {
  const { queue } = setup();
  queue.push(samples(95));
  for (let frame = 0; frame < 31; frame += 1) {
    queue.take(true);
    queue.push(samples(1000 / 30));
  }
  assert.ok(Math.abs(queue.level() - (40 + 1000 / 30)) < 1, String(queue.level()));
});

test("sound that overdue frames are about to use is not thrown away", () => {
  const { queue } = setup();
  queue.push(samples(75));
  queue.take(true);
  queue.push(samples(100));
  const sounds = [2, 1, 0].map((owed) => left(queue.take(true, owed)));
  assert.ok(sounds.flat().every((value) => value === LEVEL));
  assert.ok(Math.abs(queue.level() - (175 - 4000 / 30)) < 0.1);
});

function wave(frames, level) {
  const sound = Buffer.alloc(frames * FRAME_BYTES);
  for (let index = 0; index < sound.length / 4; index += 1) {
    const value = Math.round(level(index) * Math.sin((index * 2 * Math.PI * 440) / 44100));
    sound.writeInt16LE(value, index * 4);
    sound.writeInt16LE(value, index * 4 + 2);
  }
  return sound;
}

function raised(sound, blind) {
  const gain = createSoundGain();
  const out = Buffer.from(sound);
  for (let at = 0; at < out.length; at += FRAME_BYTES) {
    const ahead = Buffer.alloc(980);
    if (!blind) sound.copy(ahead, 0, at + FRAME_BYTES, at + FRAME_BYTES + 980);
    gain.raise(out.subarray(at, at + FRAME_BYTES), ahead);
  }
  return out;
}

test("quiet sound becomes 6 dB louder and loud sound stops at the ceiling without a click", () => {
  const quiet = wave(6, () => 8000);
  const louder = left(raised(quiet));
  assert.ok(left(quiet).every((value, index) => Math.abs(value * 1.9953 - louder[index]) <= 1));

  const burst = wave(12, (index) => (index > 5000 && index < 9000 ? 32000 : 6000));
  const [before, after] = [left(burst), left(raised(burst))];
  assert.ok(after.every((value) => Math.abs(value) <= CEILING));
  assert.ok(Math.max(...after.slice(5500, 8500)) > CEILING * 0.98);
  const gains = after.map((value, index) => (Math.abs(before[index]) > 3000 ? value / before[index] : null));
  let last = null;
  let jump = 0;
  gains.forEach((gain, index) => {
    if (gain === null) return;
    if (last !== null) jump = Math.max(jump, Math.abs(gain - last.gain) / (index - last.index));
    last = { gain, index };
  });
  assert.ok(jump < 0.02, String(jump));
  assert.ok(left(raised(burst, true)).every((value) => Math.abs(value) <= CEILING));
});

test("a frame already turns down for the loud sound that follows it in the queue", () => {
  const { queue } = setup();
  queue.push(samples(1000 / 30));
  queue.push(samples(60, 30000));
  const first = left(queue.take(true));
  assert.equal(first[1000], LEVEL);
  assert.ok(first.at(-1) < LEVEL * 0.8, String(first.at(-1)));
});

function joined(queue, frames, feed, owed = () => 0) {
  const heard = [];
  for (let frame = 0; frame < frames; frame += 1) {
    feed(frame);
    heard.push(...left(queue.take(true, owed(frame))));
  }
  return heard;
}

const STEEPEST = Math.ceil(LEVEL * 2 * Math.PI * (440 / 44100));

test("a cut inside a changing wave is faded at the join and leaves the frame before it alone", () => {
  const sound = wave(80, () => GIVEN);
  const limit = STEEPEST + Math.ceil((2 * LEVEL) / FADE_SAMPLES) + 2;
  for (const extra of [9000, 9040, 9080]) {
    const slow = setup().queue;
    slow.push(sound.subarray(0, extra + FRAME_BYTES));
    let at = extra + FRAME_BYTES;
    const heard = joined(slow, 40, () => {
      slow.push(sound.subarray(at, at + FRAME_BYTES));
      at += FRAME_BYTES;
    });
    assert.ok(slow.level() < 80, String(slow.level()));
    assert.ok(largestStep(heard) <= limit, "slow " + extra + " " + largestStep(heard));

    const sudden = setup().queue;
    sudden.push(sound.subarray(0, 14000));
    const before = joined(sudden, 1, () => {});
    sudden.push(sound.subarray(14000, 14000 + extra * 2));
    const during = left(sudden.take(true));
    const after = left(sudden.take(true));
    assert.ok(sudden.level() < 45, String(sudden.level()));
    const plain = left(raised(sound.subarray(FRAME_BYTES, 2 * FRAME_BYTES)));
    assert.ok(during.every((value, index) => Math.abs(value - plain[index]) <= 1));
    assert.ok(largestStep([...before, ...during, ...after]) <= limit, "sudden " + extra);
  }
});

test("a cut never leaves part of a sample", () => {
  const sound = samples(3000);
  for (let at = 2; at < sound.length; at += 4) sound.writeInt16LE(-GIVEN, at);
  const pure = (frame) => [frame.readInt16LE(FRAME_BYTES - 4), frame.readInt16LE(FRAME_BYTES - 2)];
  for (const part of [1, 2, 3]) {
    const sudden = setup().queue;
    sudden.push(sound.subarray(0, 24000 + part));
    sudden.take(true);
    sudden.push(sound.subarray(24000 + part, 48000));
    assert.deepEqual(pure(sudden.take(true)), [LEVEL, -LEVEL], "sudden " + part);

    const slow = setup().queue;
    slow.push(sound.subarray(0, 15000 + part));
    let at = 15000 + part;
    for (let frame = 0; frame < 35; frame += 1) {
      const heard = slow.take(true);
      assert.deepEqual(pure(heard), [LEVEL, -LEVEL], "slow " + part + " " + frame);
      slow.push(sound.subarray(at, at + FRAME_BYTES));
      at += FRAME_BYTES;
    }

    const flooded = setup().queue;
    flooded.push(sound.subarray(0, 200000 + part));
    flooded.push(sound.subarray(200000 + part, 240000));
    assert.deepEqual(pure(flooded.take(true)), [LEVEL, -LEVEL], "flooded " + part);
  }
});

test("deliveries that come up to 35 ms late leave no hole", () => {
  const { queue } = setup();
  const late = [0, 35, 5, 33, 0, 12, 35, 3];
  let at = 0;
  let given = 0;
  let holes = 0;
  for (let frame = 0; frame < 300; frame += 1) {
    at += 1000 / 30;
    const until = Math.max(given, at - late[frame % late.length]);
    queue.push(samples(until - given));
    given = until;
    const sound = left(queue.take(true));
    if (frame > 5 && sound.some((value) => value === 0)) holes += 1;
  }
  assert.equal(holes, 0);
});

test("a cut and a return are faded over 5 ms", () => {
  assert.equal(FADE_SAMPLES, 221);
  const { queue } = setup();
  queue.push(samples(90));
  const start = left(queue.take(true));
  const limit = Math.ceil(LEVEL / FADE_SAMPLES) + 1;
  assert.ok(largestStep(start) <= limit);
  assert.equal(start[FADE_SAMPLES - 1], LEVEL);
  const cut = left(queue.take(false));
  assert.ok(largestStep(cut, LEVEL) <= limit);
  assert.equal(cut[FADE_SAMPLES - 1], 0);
  assert.ok(cut.slice(FADE_SAMPLES).every((value) => value === 0));
  assert.ok(left(queue.take(false)).every((value) => value === 0));
});

test("sound that runs out inside a frame ends in silence without a jump", () => {
  const { queue } = setup();
  queue.push(samples(75));
  queue.take(true);
  queue.take(true);
  const rest = left(queue.take(true));
  assert.ok(largestStep(rest, LEVEL) <= Math.ceil(LEVEL / FADE_SAMPLES) + 1);
  assert.equal(rest.at(-1), 0);
});

test("a frame without sound uses up its time and a skipped frame throws the same time away", () => {
  const { queue } = setup();
  queue.push(samples(100));
  queue.take(false);
  assert.ok(Math.abs(queue.level() - (100 - 1000 / 30)) < 0.1);
  queue.skip(1);
  assert.ok(Math.abs(queue.level() - (100 - 2000 / 30)) < 0.1);
  queue.skip(9);
  assert.equal(queue.level(), 0);
});

test("a chunk cut inside a sample keeps left and right apart", () => {
  const { queue } = setup();
  const sound = samples(80);
  for (let at = 2; at < sound.length; at += 4) sound.writeInt16LE(-GIVEN, at);
  queue.push(sound.subarray(0, 1001));
  queue.push(sound.subarray(1001));
  const out = queue.take(true);
  assert.deepEqual([out.readInt16LE(FRAME_BYTES - 4), out.readInt16LE(FRAME_BYTES - 2)], [LEVEL, -LEVEL]);
});

test("sound counts as present for half a second after the last piece", () => {
  const { clock, queue } = setup();
  assert.equal(queue.fresh(), false);
  queue.push(samples(20, 0));
  clock.pass(FRESH_MS - 1);
  assert.equal(queue.fresh(), true);
  clock.pass(1);
  assert.equal(queue.fresh(), false);
  queue.push(samples(20));
  queue.reset();
  assert.deepEqual([queue.fresh(), queue.level()], [false, 0]);
});
