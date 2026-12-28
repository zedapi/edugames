"use strict";

const { AHEAD_BYTES, createSoundGain } = require("./sound-gain.cjs");

const RATE = 44100;
const BLOCK = 4;
const FRAME_SAMPLES = 1470;
const FRAME_BYTES = FRAME_SAMPLES * BLOCK;
const FADE_SAMPLES = Math.round(RATE * 0.005);
const FRESH_MS = 500;
const LEVEL_FRAMES = 30;
const bytesOf = (ms) => Math.round((RATE * ms) / 1000) * BLOCK;
const RESERVE_BYTES = bytesOf(40);
const HIGH_BYTES = bytesOf(55);
const START_BYTES = FRAME_BYTES + RESERVE_BYTES;
const MAX_BYTES = bytesOf(100);
const STORE_BYTES = bytesOf(1000);

function createSoundQueue(options) {
  const { mono } = options;
  const loudness = createSoundGain();
  let chunks = [];
  let size = 0;
  let arrivedAt = null;
  let primed = false;
  let broken = true;
  let last = [0, 0];
  let lowest = Infinity;
  let counted = 0;

  function discard(bytes) {
    let left = Math.min(bytes, size);
    left -= left % BLOCK;
    size -= left;
    while (left > 0) {
      const length = Math.min(left, chunks[0].length);
      if (length === chunks[0].length) chunks.shift();
      else chunks[0] = chunks[0].subarray(length);
      left -= length;
    }
    broken = true;
  }

  function read(target) {
    const wanted = Math.min(target.length, size - (size % BLOCK));
    let filled = 0;
    while (filled < wanted) {
      const length = Math.min(wanted - filled, chunks[0].length);
      chunks[0].copy(target, filled, 0, length);
      if (length === chunks[0].length) chunks.shift();
      else chunks[0] = chunks[0].subarray(length);
      filled += length;
    }
    size -= wanted;
    return wanted;
  }

  function peek(bytes) {
    const ahead = Buffer.alloc(bytes);
    let filled = 0;
    for (let index = 0; index < chunks.length && filled < bytes; index += 1) filled += chunks[index].copy(ahead, filled);
    return ahead;
  }

  function hold(owed) {
    const spare = size - owed * FRAME_BYTES;
    if (spare > MAX_BYTES - FRAME_BYTES) discard(spare - RESERVE_BYTES);
    lowest = Math.min(lowest, size - owed * FRAME_BYTES);
    counted += 1;
    if (counted < LEVEL_FRAMES) return;
    if (lowest > HIGH_BYTES) discard(lowest - RESERVE_BYTES);
    lowest = Infinity;
    counted = 0;
  }

  function smooth(sound, from) {
    const until = Math.min(FADE_SAMPLES, FRAME_SAMPLES - from);
    for (let index = 0; index < until; index += 1) {
      const share = (index + 1) / FADE_SAMPLES;
      for (let side = 0; side < 2; side += 1) {
        const at = (from + index) * BLOCK + side * 2;
        sound.writeInt16LE(Math.round(last[side] * (1 - share) + sound.readInt16LE(at) * share), at);
      }
    }
  }

  function remember(sound, sample) {
    last = [sound.readInt16LE(sample * BLOCK), sound.readInt16LE(sample * BLOCK + 2)];
  }

  return {
    push(chunk) {
      chunks.push(chunk);
      size += chunk.length;
      arrivedAt = mono();
      if (size > STORE_BYTES) discard(size - START_BYTES);
    },
    take(audible, owed = 0) {
      const sound = Buffer.alloc(FRAME_BYTES);
      if (!primed && size >= START_BYTES) primed = true;
      const torn = broken;
      broken = false;
      let filled = 0;
      if (primed) {
        filled = read(sound);
        if (audible) loudness.raise(sound, peek(AHEAD_BYTES));
        hold(owed);
        primed = filled === FRAME_BYTES;
      }
      if (!audible) {
        sound.fill(0);
        filled = 0;
      }
      if (torn || filled === 0) smooth(sound, 0);
      if (filled < FRAME_BYTES) broken = true;
      if (filled > 0 && filled < FRAME_BYTES) {
        remember(sound, filled / BLOCK - 1);
        smooth(sound, filled / BLOCK);
      }
      remember(sound, FRAME_SAMPLES - 1);
      return sound;
    },
    skip(frames) {
      discard(frames * FRAME_BYTES);
    },
    reset() {
      chunks = [];
      size = 0;
      arrivedAt = null;
      primed = false;
      broken = true;
    },
    fresh: () => arrivedAt !== null && mono() - arrivedAt < FRESH_MS,
    level: () => (size / BLOCK / RATE) * 1000,
  };
}

module.exports = { RATE, BLOCK, FRAME_SAMPLES, FRAME_BYTES, FADE_SAMPLES, FRESH_MS, createSoundQueue };
