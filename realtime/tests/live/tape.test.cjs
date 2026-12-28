"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const childProcess = require("node:child_process");
const fs = require("node:fs");
const path = require("node:path");
const { DECODE_LIMIT_MS, HEAD_SAMPLES, JOIN_SAMPLES, MUSIC_PERCENT, TAIL_SAMPLES, createTape, joinEnds, loadTrack } = require("../../live/tape.cjs");
const { createSpawn } = require("./support/fakes.cjs");

const ROOT = path.join(__dirname, "../../..");
const FRAME = 1470;
const BOTH = { music: true, effects: true };
const OFF = { music: false, effects: false };

function stereo(samples, value) {
  const bytes = Buffer.alloc(samples * 4);
  for (let index = 0; index < samples; index += 1) {
    const level = typeof value === "function" ? value(index) : value;
    bytes.writeInt16LE(level, index * 4);
    bytes.writeInt16LE(level, index * 4 + 2);
  }
  return bytes;
}

function setup(options = {}) {
  const tape = createTape({ track: stereo(44100, 1000), levels: { music: 1, effects: 1 }, ...options });
  const next = (wish = BOTH, { cut = false, voice = 0 } = {}) => {
    const sound = stereo(FRAME, voice);
    tape.mix(sound, wish, cut);
    return Array.from({ length: FRAME }, (_, index) => sound.readInt16LE(index * 4));
  };
  const many = (count, wish, given) => Array.from({ length: count }, () => next(wish, given));
  return { many, next, tape };
}

test("the music comes in over 300 ms and is in force only when it is there", () => {
  const rig = setup();
  assert.equal(rig.tape.heard(), null);
  const rising = rig.many(8).flat();
  assert.equal(rig.tape.heard(), null);
  assert.ok(rising.every((value, index) => index === 0 || value >= rising[index - 1]));
  rig.next();
  assert.deepEqual([rig.tape.heard(), rig.next().every((value) => value === 1000)], [BOTH, true]);
});

test("a switch takes 300 ms, then every sample is zero, and the track has gone on meanwhile", () => {
  const rig = setup({ track: stereo(44100, (index) => index % 30000) });
  rig.many(20);
  const falling = rig.many(9, OFF);
  assert.equal(falling[8].at(-1), 0);
  assert.deepEqual(rig.tape.heard(), OFF);
  assert.ok(rig.many(21, OFF).flat().every((value) => value === 0));
  rig.many(9);
  assert.deepEqual(rig.next()[0], (59 * FRAME) % 44100 % 30000);
});

test("the break picture cuts the music within 5 ms", () => {
  const rig = setup();
  rig.many(20);
  const cut = rig.next(null, { cut: true });
  assert.ok(cut.slice(0, 200).some((value) => value > 0));
  assert.ok(cut.slice(221).every((value) => value === 0));
  assert.equal(rig.tape.heard(), null);
});

test("an effect starts at its moment, has its own level and gate, and is never started while off", () => {
  const rig = setup({ track: null, levels: { music: 1, effects: 0.5 } });
  const clip = stereo(4410, 2000);
  rig.tape.play(clip);
  assert.ok(rig.next().every((value) => value === 0));
  rig.tape.play(clip, 50);
  const heard = rig.many(6).flat();
  assert.deepEqual([heard.indexOf(1000), heard.lastIndexOf(1000)], [2205, 2205 + 4410 - 1]);
  assert.deepEqual(rig.tape.heard(), { music: false, effects: true });

  rig.tape.play(stereo(44100, 2000));
  rig.many(2);
  const falling = rig.many(9, OFF).flat();
  assert.deepEqual([falling[0] > 990, falling.at(-1)], [true, 0]);
  assert.ok(rig.many(5, BOTH).flat().every((value) => value === 0));
});

test("music, effects and the voice together never overflow", () => {
  for (const level of [32767, -32768]) {
    const rig = setup({ track: stereo(44100, level) });
    rig.next();
    rig.tape.play(stereo(44100, level));
    const loud = rig.many(12, BOTH, { voice: level }).flat();
    assert.ok(loud.every((value) => Math.sign(value) === Math.sign(level)));
  }
});

test("the loop leaves out both quiet ends and joins what remains without a step", () => {
  const length = 10 * 44100;
  const loop = joinEnds(stereo(length, (index) => (index < HEAD_SAMPLES || index >= length - TAIL_SAMPLES ? 0 : 5000)));
  assert.equal(loop.length / 4, length - HEAD_SAMPLES - TAIL_SAMPLES - JOIN_SAMPLES);
  for (let at = 0; at < loop.length; at += 2) assert.ok(Math.abs(loop.readInt16LE(at) - 5000) <= 1);
  assert.throws(() => joinEnds(stereo(44100, 1)), /track_short/);
});

test("the join goes on where the loop ends, also in a rising signal", () => {
  const length = 10 * 44100;
  const loop = joinEnds(stereo(length, (index) => Math.floor(index / 20)));
  for (const side of [0, 2]) {
    const at = (sample) => loop.readInt16LE((sample % (loop.length / 4)) * 4 + side);
    assert.ok(at(loop.length / 4 - 1) > at(JOIN_SAMPLES));
    for (let sample = 0; sample < loop.length / 4; sample += 1) assert.ok(Math.abs(at(sample + 1) - at(sample)) <= 2, String(sample));
  }
});

test("a decoder that hangs is ended after five seconds", async (t) => {
  t.mock.timers.enable({ apis: ["setTimeout"] });
  const killed = [];
  const spawn = (...given) => Object.assign(createSpawn()(...given), { kill: (signal) => killed.push(signal) });
  const loading = assert.rejects(loadTrack({ spawn, source: "absent.mp3" }), /track_slow/);
  t.mock.timers.tick(DECODE_LIMIT_MS - 1);
  assert.deepEqual([DECODE_LIMIT_MS, killed], [5000, []]);
  t.mock.timers.tick(1);
  assert.deepEqual(killed, ["SIGKILL"]);
  await loading;
});

test("the music has the level of a match on both sides", () => {
  const tape = createTape({ track: stereo(44100, 10000) });
  let sound = null;
  for (let frame = 0; frame < 12; frame += 1) {
    sound = Buffer.alloc(FRAME * 4);
    tape.mix(sound, BOTH);
  }
  const wanted = 10000 * 0.16 * 10 ** (6 / 20);
  for (const at of [0, 2]) assert.ok(Math.abs(sound.readInt16LE(at) - wanted) <= 1, String(sound.readInt16LE(at)));
});

test("a track that cannot be read is an error, not a silent success", async () => {
  const spawn = (...given) => {
    const fake = createSpawn();
    const child = fake(...given);
    setImmediate(() => child.leave(1));
    return child;
  };
  await assert.rejects(loadTrack({ spawn, source: "absent.mp3" }), /track_unavailable/);
});

test("the track of the service is the music of the game at the level of the game", async () => {
  const source = path.join(ROOT, "realtime/live/sound/audio.mp3");
  assert.ok(fs.readFileSync(source).equals(fs.readFileSync(path.join(ROOT, "public/assets/tug-of-war/audio.mp3"))));
  const page = fs.readFileSync(path.join(ROOT, "resources/game-online/broadcast-sound.js"), "utf8");
  assert.equal(Number(page.match(/MUSIC_PERCENT = (\d+)/)[1]), MUSIC_PERCENT);

  const track = await loadTrack({ spawn: childProcess.spawn, source });
  assert.ok(Math.abs(track.length / 4 / 44100 - 132.48) < 0.1, String(track.length / 4 / 44100));
  const step = 4410;
  const levels = [];
  for (let from = 0; from + step <= track.length / 4; from += step) {
    let sum = 0;
    for (let index = 0; index < step; index += 1) sum += track.readInt16LE((from + index) * 4) ** 2;
    levels.push(sum / step);
  }
  const mean = levels.reduce((sum, value) => sum + value) / levels.length;
  assert.ok(Math.abs(10 * Math.log10(mean / 32768 ** 2) + 9.4) < 0.3, String(mean));
  for (let at = 0; at < track.length; at += 4) if (track.readInt16LE(at) !== track.readInt16LE(at + 2)) assert.fail("sides differ at " + at);
  const under = 10 * Math.log10(mean / Math.min(...levels));
  assert.ok(under < 20, String(under));
});
