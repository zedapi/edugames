"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const childProcess = require("node:child_process");
const fs = require("node:fs");
const path = require("node:path");
const { EFFECTS, createTape, levelClip, loadEffects, loadTrack } = require("../../live/tape.cjs");

const ROOT = path.join(__dirname, "../../..");
const SOUND = path.join(ROOT, "realtime/live/sound");
const FRAME = 1470;
const BOTH = { music: true, effects: true };
const ORIGINALS = {
  start: ["public/assets/game-online/sound/intro.mp3", "intro"],
  right: ["resources/game-online/sound/puntos.mp3", "puntos"],
  wrong: ["public/assets/game-online/sound/fallo.mp3", "fallo"],
  winner: ["public/assets/game-online/sound/winner.mp3", "winner"],
};

function mono(samples, level) {
  const bytes = Buffer.alloc(samples * 4);
  for (let at = 0; at < bytes.length; at += 2) bytes.writeInt16LE(level, at);
  return bytes;
}

const peakOf = (bytes) => {
  let peak = 0;
  for (let at = 0; at < bytes.length; at += 2) peak = Math.max(peak, Math.abs(bytes.readInt16LE(at)));
  return peak;
};

test("the effects are the files a match on air uses, at the levels of its page", () => {
  const page = fs.readFileSync(path.join(ROOT, "resources/game-online/broadcast-sound.js"), "utf8");
  assert.deepEqual(Object.keys(EFFECTS), Object.keys(ORIGINALS));
  for (const [name, [file, own]] of Object.entries(ORIGINALS)) {
    assert.ok(fs.readFileSync(path.join(SOUND, name + ".mp3")).equals(fs.readFileSync(path.join(ROOT, file))), name);
    assert.equal(Math.round(Number(page.match(new RegExp(own + ": ([0-9.]+)"))[1]) * 100), EFFECTS[name].percent, name);
  }
});

test("the effects begin at once, end when they do in a match, and never overflow together with the music", async () => {
  const log = { event: (...given) => assert.fail(JSON.stringify(given)) };
  const clips = await loadEffects({ spawn: childProcess.spawn, directory: SOUND, log });
  assert.deepEqual(Object.keys(clips).sort(), Object.keys(ORIGINALS).sort());
  const seconds = Object.fromEntries(Object.entries(clips).map(([name, clip]) => [name, clip.length / 4 / 44100]));
  assert.equal(seconds.winner, 7.9);
  assert.ok(Math.abs(clips.winner.readInt16LE(clips.winner.length - 2)) <= 1);
  const first = (clip) => {
    for (let at = 0; at < clip.length; at += 4) if (Math.abs(clip.readInt16LE(at)) > 65) return at / 4 / 44.1;
    return Infinity;
  };
  Object.entries(clips).forEach(([name, clip]) => assert.ok(first(clip) < 30, name + " " + first(clip)));

  const music = await loadTrack({ spawn: childProcess.spawn, source: path.join(SOUND, "audio.mp3") });
  const later = (name, ms) => peakOf(clips[name].subarray(Math.round(44.1 * ms) * 4));
  const together = [
    later("start", 3600) + later("right", 0),
    later("start", 3600) + later("wrong", 0),
    later("right", 2500) + later("winner", 0),
    ...Object.keys(clips).map((name) => later(name, 0)),
  ];
  const loudest = (peakOf(music) * 0.16 + Math.max(...together)) * 10 ** (6 / 20);
  assert.ok(loudest < 32767 * 10 ** (-1 / 20), String(loudest));
});

test("a clip gets its level, and only a clip with an end is cut and faded", () => {
  const plain = levelClip(mono(1000, 10000), { percent: 25 });
  assert.deepEqual([plain.length, plain.readInt16LE(0), plain.readInt16LE(3998)], [4000, 2500, 2500]);
  const cut = levelClip(mono(1000, 10000), { percent: 50, samples: 400, fade: 200 });
  assert.deepEqual([cut.length, cut.readInt16LE(199 * 4), cut.readInt16LE(300 * 4)], [1600, 5000, 2500]);
  assert.throws(() => levelClip(Buffer.alloc(0), { percent: 25 }), /track_short/);
});

test("a broken effect is named in the log and the others are there", async (t) => {
  const directory = fs.mkdtempSync(path.join(require("node:os").tmpdir(), "live-sound-"));
  t.after(() => fs.rmSync(directory, { recursive: true, force: true }));
  fs.copyFileSync(path.join(SOUND, "wrong.mp3"), path.join(directory, "wrong.mp3"));
  fs.writeFileSync(path.join(directory, "right.mp3"), "no sound");
  const lines = [];
  const clips = await loadEffects({ spawn: childProcess.spawn, directory, log: { event: (...given) => lines.push(given) } });
  assert.deepEqual(Object.keys(clips), ["wrong"]);
  assert.deepEqual(lines.map(([event, { name }]) => event + ":" + name).sort(), ["effect_failed:right", "effect_failed:start", "effect_failed:winner"]);
});

test("a clip given with a frame begins with its first sample, also in the first frame after the break picture", () => {
  const tape = createTape({ track: null, levels: { music: 1, effects: 1 } });
  const clip = mono(FRAME * 12, 1000);
  const next = (wish, cut, clips) => {
    const sound = Buffer.alloc(FRAME * 4);
    tape.mix(sound, wish, cut, clips);
    return sound;
  };
  next(null, true);
  assert.ok(next(BOTH, false, [clip]).equals(mono(FRAME, 1000)));

  const fading = Array.from({ length: 9 }, () => next({ music: true, effects: false }, false));
  assert.deepEqual([fading[0].readInt16LE(0) > 990, fading[8].readInt16LE(FRAME * 4 - 2)], [true, 0]);
  assert.equal(peakOf(next({ music: true, effects: false }, false, [clip])), 0);
  assert.equal(peakOf(next(BOTH, false)), 0);

  next(BOTH, false, [clip]);
  assert.equal(next(null, true).readInt16LE(FRAME * 4 - 2), 0);
  assert.equal(peakOf(next(BOTH, false)), 0);
});
