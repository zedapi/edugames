"use strict";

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

function loadTrack({ spawn, source }) {
  return new Promise((resolve, reject) => {
    const child = spawn("ffmpeg", trackArgs(source), { env: childEnv(), stdio: ["ignore", "pipe", "ignore"] });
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
        resolve(joinEnds(Buffer.concat(chunks)));
      } catch (error) {
        reject(error);
      }
    });
  });
}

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
    mix(sound, wish, cut = false) {
      const step = 1 / (cut ? FADE_SAMPLES : RAMP_SAMPLES);
      const music = wish && wish.music && track ? 1 : 0;
      const effects = wish && wish.effects ? 1 : 0;
      open = effects === 1;
      if (!running.length) gates.effects = effects;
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

module.exports = { DECODE_LIMIT_MS, HEAD_SAMPLES, JOIN_SAMPLES, MUSIC_PERCENT, RAMP_SAMPLES, TAIL_SAMPLES, createTape, joinEnds, loadTrack };
