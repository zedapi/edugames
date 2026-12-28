"use strict";

const path = require("node:path");
const { childEnv, trackArgs } = require("./processes.cjs");
const { GAIN } = require("./sound-gain.cjs");
const { BLOCK, FADE_SAMPLES, FRAME_SAMPLES, RATE } = require("./sound-queue.cjs");

const RAMP_SAMPLES = RATE * 0.3;
const HEAD_SAMPLES = RATE * 0.3;
const TAIL_SAMPLES = Math.round(RATE * 1.4);
const JOIN_SAMPLES = RATE;
const PEAK = 32767;
const DECODE_LIMIT_MS = 5000;
const MUSIC_PERCENT = 16;
const EFFECTS = {
  start: { percent: 21 },
  right: { percent: 36, sides: "c0=c0|c1=c1" },
  wrong: { percent: 25 },
  winner: { percent: 22, samples: RATE * 7.9, fade: RATE * 1.5 },
};
const LEVELS = { music: (MUSIC_PERCENT / 100) * GAIN, effects: GAIN };

function joinEnds(bytes) {
  const whole = Math.floor(bytes.length / BLOCK);
  const length = whole - HEAD_SAMPLES - TAIL_SAMPLES - JOIN_SAMPLES;
  if (length < JOIN_SAMPLES) throw new Error("track_short");
  const loop = bytes.subarray(HEAD_SAMPLES * BLOCK, (HEAD_SAMPLES + length) * BLOCK);
  const tail = bytes.subarray((HEAD_SAMPLES + length) * BLOCK);
  for (let at = 0; at < JOIN_SAMPLES * BLOCK; at += 2) {
    const share = Math.floor(at / BLOCK) / JOIN_SAMPLES;
    loop.writeInt16LE(Math.round(loop.readInt16LE(at) * share + tail.readInt16LE(at) * (1 - share)), at);
  }
  return loop;
}

function decode({ spawn, source, sides, shape }) {
  return new Promise((resolve, reject) => {
    const child = spawn("ffmpeg", trackArgs(source, sides), { env: childEnv(), stdio: ["ignore", "pipe", "ignore"] });
    const chunks = [];
    const limit = setTimeout(() => {
      child.kill("SIGKILL");
      reject(new Error("track_slow"));
    }, DECODE_LIMIT_MS);
    child.stdout.on("data", (chunk) => chunks.push(chunk));
    child.on("error", () => {
      clearTimeout(limit);
      reject(new Error("track_unavailable"));
    });
    child.on("close", (code) => {
      clearTimeout(limit);
      if (code !== 0) {
        reject(new Error("track_unavailable"));
        return;
      }
      try {
        resolve(shape(Buffer.concat(chunks)));
      } catch (error) {
        reject(error);
      }
    });
  });
}

const loadTrack = ({ spawn, source }) => decode({ spawn, source, shape: joinEnds });

function levelClip(bytes, { percent, samples = Infinity, fade = 0 }) {
  const length = Math.min(Math.floor(bytes.length / BLOCK), samples);
  if (length === 0) throw new Error("track_short");
  const clip = bytes.subarray(0, length * BLOCK);
  for (let at = 0; at < clip.length; at += 2) {
    const share = fade ? Math.min(1, (samples - Math.floor(at / BLOCK)) / fade) : 1;
    clip.writeInt16LE(Math.round((clip.readInt16LE(at) * percent * share) / 100), at);
  }
  return clip;
}

async function loadEffects({ spawn, directory, log }) {
  const clips = {};
  const load = async ([name, effect]) => {
    const source = path.join(directory, name + ".mp3");
    try {
      clips[name] = await decode({ spawn, source, sides: effect.sides, shape: (bytes) => levelClip(bytes, effect) });
    } catch (error) {
      log.event("effect_failed", { name, reason: error.message });
    }
  };
  await Promise.all(Object.entries(EFFECTS).map(load));
  return clips;
}

const clipsFor = (names, clips) => names.flatMap((name) => clips[name] || []);

function toward(level, target, step) {
  return level < target ? Math.min(target, level + step) : Math.max(target, level - step);
}

function createTape(options = {}) {
  const { track = null, levels = LEVELS } = options;
  const length = track ? track.length / BLOCK : 0;
  const gates = { music: 0, effects: 0 };
  let position = 0;
  let running = [];
  let open = false;
  let heard = null;

  function valueAt(sample, side) {
    const at = side * 2;
    let value = gates.music > 0 ? track.readInt16LE(((position + sample) % length) * BLOCK + at) * gates.music * levels.music : 0;
    running.forEach(({ clip, from }) => {
      const place = (sample - from) * BLOCK + at;
      if (place >= 0 && place < clip.length) value += clip.readInt16LE(place) * gates.effects * levels.effects;
    });
    return value;
  }

  return {
    play(clip, delayMs = 0) {
      if (open) running.push({ clip, from: Math.round((RATE * delayMs) / 1000) });
    },
    mix(sound, wish, cut = false, clips = []) {
      const step = 1 / (cut ? FADE_SAMPLES : RAMP_SAMPLES);
      const music = wish && wish.music && track ? 1 : 0;
      const effects = wish && wish.effects ? 1 : 0;
      open = effects === 1;
      if (!running.length) gates.effects = effects;
      if (open) clips.forEach((clip) => running.push({ clip, from: 0 }));
      if (gates.music || music || running.length) {
        for (let sample = 0; sample < FRAME_SAMPLES; sample += 1) {
          gates.music = toward(gates.music, music, step);
          gates.effects = toward(gates.effects, effects, step);
          for (let side = 0; side < 2; side += 1) {
            const at = sample * BLOCK + side * 2;
            const value = Math.round(sound.readInt16LE(at) + valueAt(sample, side));
            sound.writeInt16LE(Math.max(-PEAK, Math.min(PEAK, value)), at);
          }
        }
      }
      if (track) position = (position + FRAME_SAMPLES) % length;
      running.forEach((effect) => (effect.from -= FRAME_SAMPLES));
      running = running.filter(({ clip, from }) => gates.effects > 0 && clip.length > -from * BLOCK);
      const settled = wish && gates.music === music && gates.effects === effects;
      heard = settled ? { music: music === 1, effects: open } : null;
    },
    heard: () => heard,
  };
}

module.exports = {
  DECODE_LIMIT_MS,
  EFFECTS,
  HEAD_SAMPLES,
  JOIN_SAMPLES,
  MUSIC_PERCENT,
  RAMP_SAMPLES,
  TAIL_SAMPLES,
  clipsFor,
  createTape,
  joinEnds,
  levelClip,
  loadEffects,
  loadTrack,
};
