"use strict";

const { FRAME_BYTES } = require("./frame-code.cjs");

function createFramePool(size) {
  const free = Array.from({ length: size }, () => ({ bytes: Buffer.alloc(FRAME_BYTES), holders: 0 }));

  return {
    take() {
      const slot = free.pop() || null;
      if (slot) slot.holders = 1;
      return slot;
    },
    hold(slot) {
      slot.holders += 1;
    },
    release(slot) {
      slot.holders -= 1;
      if (slot.holders === 0) free.push(slot);
    },
    available() {
      return free.length;
    },
  };
}

function createFrameAssembler(options) {
  const pool = options.pool;
  let slot = null;
  let filled = 0;
  let skipped = 0;

  return {
    push(chunk) {
      let offset = 0;
      while (offset < chunk.length) {
        if (filled === 0) slot = pool.take();
        const size = Math.min(chunk.length - offset, FRAME_BYTES - filled);
        if (slot) chunk.copy(slot.bytes, filled, offset, offset + size);
        filled += size;
        offset += size;
        if (filled === FRAME_BYTES) {
          const complete = slot;
          slot = null;
          filled = 0;
          if (complete) options.onFrame(complete);
          else skipped += 1;
        }
      }
    },
    reset() {
      if (slot) pool.release(slot);
      slot = null;
      filled = 0;
    },
    skipped() {
      return skipped;
    },
  };
}

module.exports = { createFramePool, createFrameAssembler };
