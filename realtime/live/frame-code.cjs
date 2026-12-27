"use strict";

const WIDTH = 1920;
const HEIGHT = 1080;
const FRAME_BYTES = (WIDTH * HEIGHT * 3) / 2;
const CELLS = 120;
const CELL = 16;
const STRIP_TOP = HEIGHT - CELL;
const CODE_BYTES = CELLS / 8;
const MAGIC = 0xed6a;
const TRAILER = 0xaaaa;
const LAST_SCENE = 4;
const SAMPLE_OFFSET = 4;
const SAMPLE = 8;
const LUMA_THRESHOLD = 128;
const GROUND = { y: 30, u: 138, v: 125 };

const LUMA_BYTES = WIDTH * HEIGHT;
const CHROMA_BYTES = LUMA_BYTES / 4;
const CHROMA_STRIP = (STRIP_TOP / 2) * (WIDTH / 2);

function crc16(bytes, length) {
  let crc = 0xffff;
  for (let index = 0; index < length; index += 1) {
    crc ^= bytes[index] << 8;
    for (let bit = 0; bit < 8; bit += 1) {
      crc = crc & 0x8000 ? ((crc << 1) ^ 0x1021) & 0xffff : (crc << 1) & 0xffff;
    }
  }
  return crc;
}

function encodeCode(fields) {
  const bytes = Buffer.alloc(CODE_BYTES);
  bytes.writeUInt16BE(MAGIC, 0);
  bytes.writeUInt16BE(fields.generation & 0xffff, 2);
  bytes.writeUInt32BE(fields.tick % 2 ** 32, 4);
  bytes.writeUInt8(fields.scene, 8);
  bytes.writeUInt16BE(fields.revision & 0xffff, 9);
  bytes.writeUInt16BE(crc16(bytes, 11), 11);
  bytes.writeUInt16BE(TRAILER, 13);
  return bytes;
}

function decodeCode(bytes) {
  if (bytes.length !== CODE_BYTES) return null;
  if (bytes.readUInt16BE(0) !== MAGIC) return null;
  if (bytes.readUInt16BE(13) !== TRAILER) return null;
  if (bytes.readUInt16BE(11) !== crc16(bytes, 11)) return null;
  const scene = bytes.readUInt8(8);
  if (scene > LAST_SCENE) return null;
  return {
    generation: bytes.readUInt16BE(2),
    tick: bytes.readUInt32BE(4),
    scene,
    revision: bytes.readUInt16BE(9),
  };
}

function readStrip(frame) {
  const bytes = Buffer.alloc(CODE_BYTES);
  for (let cell = 0; cell < CELLS; cell += 1) {
    let sum = 0;
    for (let row = 0; row < SAMPLE; row += 1) {
      const start = (STRIP_TOP + SAMPLE_OFFSET + row) * WIDTH + cell * CELL + SAMPLE_OFFSET;
      for (let column = 0; column < SAMPLE; column += 1) sum += frame[start + column];
    }
    if (sum > LUMA_THRESHOLD * SAMPLE * SAMPLE) bytes[cell >> 3] |= 0x80 >> (cell & 7);
  }
  return bytes;
}

function paintStrip(frame, bytes) {
  for (let cell = 0; cell < CELLS; cell += 1) {
    const luma = bytes[cell >> 3] & (0x80 >> (cell & 7)) ? 235 : 16;
    for (let row = 0; row < CELL; row += 1) {
      const start = (STRIP_TOP + row) * WIDTH + cell * CELL;
      frame.fill(luma, start, start + CELL);
    }
  }
}

function eraseStrip(frame) {
  frame.fill(GROUND.y, STRIP_TOP * WIDTH, LUMA_BYTES);
  frame.fill(GROUND.u, LUMA_BYTES + CHROMA_STRIP, LUMA_BYTES + CHROMA_BYTES);
  frame.fill(GROUND.v, LUMA_BYTES + CHROMA_BYTES + CHROMA_STRIP, FRAME_BYTES);
}

function coverStrip(frame) {
  const luma = frame.subarray((STRIP_TOP - 1) * WIDTH, STRIP_TOP * WIDTH);
  for (let row = STRIP_TOP; row < HEIGHT; row += 1) luma.copy(frame, row * WIDTH);
  const width = WIDTH / 2;
  for (let plane = LUMA_BYTES; plane < FRAME_BYTES; plane += CHROMA_BYTES) {
    const above = frame.subarray(plane + CHROMA_STRIP - width, plane + CHROMA_STRIP);
    for (let at = plane + CHROMA_STRIP; at < plane + CHROMA_BYTES; at += width) above.copy(frame, at);
  }
}

function decodeFrame(frame) {
  return decodeCode(readStrip(frame));
}

module.exports = {
  WIDTH,
  HEIGHT,
  FRAME_BYTES,
  STRIP_TOP,
  LUMA_BYTES,
  GROUND,
  crc16,
  encodeCode,
  decodeCode,
  readStrip,
  paintStrip,
  eraseStrip,
  coverStrip,
  decodeFrame,
};
