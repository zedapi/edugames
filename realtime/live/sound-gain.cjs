"use strict";

const BLOCK_SAMPLES = 49;
const BLOCK_BYTES = BLOCK_SAMPLES * 4;
const AHEAD_BLOCKS = 5;
const GAIN = 10 ** (6 / 20);
const CEILING = Math.floor(32767 * 10 ** (-2 / 20));
const FALL = GAIN / (AHEAD_BLOCKS - 1);
const RISE = GAIN / 250;

function createSoundGain() {
  let previous = GAIN;

  function allowed(bytes, from) {
    let peak = 1;
    const until = Math.min(from + BLOCK_BYTES, bytes.length);
    for (let at = from; at < until; at += 2) peak = Math.max(peak, Math.abs(bytes.readInt16LE(at)));
    return Math.min(GAIN, CEILING / peak);
  }

  return {
    raise(sound, ahead) {
      const blocks = sound.length / BLOCK_BYTES;
      const limits = [];
      for (let block = 0; block < blocks; block += 1) limits.push(allowed(sound, block * BLOCK_BYTES));
      for (let block = 0; block < AHEAD_BLOCKS; block += 1) limits.push(allowed(ahead, block * BLOCK_BYTES));
      const level = (node) => {
        let gain = Math.min(GAIN, previous + RISE);
        if (node > 0) gain = Math.min(gain, limits[node - 1]);
        for (let step = 0; step < AHEAD_BLOCKS && node + step < limits.length; step += 1) {
          gain = Math.min(gain, limits[node + step] + step * FALL);
        }
        return gain;
      };
      let from = level(0);
      for (let block = 0; block < blocks; block += 1) {
        previous = from;
        const to = level(block + 1);
        for (let index = 0; index < BLOCK_SAMPLES; index += 1) {
          const gain = from + ((to - from) * index) / BLOCK_SAMPLES;
          for (let at = (block * BLOCK_SAMPLES + index) * 4, end = at + 4; at < end; at += 2) {
            const value = Math.round(sound.readInt16LE(at) * gain);
            sound.writeInt16LE(Math.max(-CEILING, Math.min(CEILING, value)), at);
          }
        }
        from = to;
      }
      previous = from - RISE;
    },
  };
}

module.exports = { AHEAD_BYTES: AHEAD_BLOCKS * BLOCK_BYTES, CEILING, GAIN, createSoundGain };
