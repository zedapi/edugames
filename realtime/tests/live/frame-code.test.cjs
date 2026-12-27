"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const {
  FRAME_BYTES,
  GROUND,
  LUMA_BYTES,
  STRIP_TOP,
  WIDTH,
  crc16,
  decodeCode,
  decodeFrame,
  encodeCode,
  eraseStrip,
  paintStrip,
} = require("../../live/frame-code.cjs");

const VECTORS = [
  [{ generation: 7, tick: 1234567890, scene: 2, revision: 3 }, "ed6a0007499602d20200036acaaaaa"],
  [{ generation: 65535, tick: 4294967295, scene: 4, revision: 65535 }, "ed6affffffffffff04ffff7e23aaaa"],
];

test("crc16 answers the published check value", () => {
  assert.equal(crc16(Buffer.from("123456789"), 9).toString(16), "29b1");
});

test("encode and decode agree with both contract vectors", () => {
  VECTORS.forEach(([fields, hex]) => {
    assert.equal(encodeCode(fields).toString("hex"), hex);
    assert.deepEqual(decodeCode(Buffer.from(hex, "hex")), fields);
  });
});

function altered(index, value) {
  const bytes = Buffer.from(VECTORS[0][1], "hex");
  bytes[index] = value;
  return bytes;
}

function resealed(index, value) {
  const bytes = altered(index, value);
  bytes.writeUInt16BE(crc16(bytes, 11), 11);
  return bytes;
}

test("a corrupted magic is refused even with a matching checksum", () => {
  assert.equal(decodeCode(resealed(0, 0xec)), null);
});

test("a corrupted checksum is refused", () => {
  assert.equal(decodeCode(altered(12, 0x00)), null);
  assert.equal(decodeCode(altered(5, 0x97)), null);
});

test("a corrupted trailer is refused", () => {
  assert.equal(decodeCode(altered(14, 0xab)), null);
});

test("an unknown scene is refused even with a matching checksum", () => {
  assert.equal(decodeCode(resealed(8, 5)), null);
});

test("a code painted into a picture is read back, and a plain picture has none", () => {
  const frame = Buffer.alloc(FRAME_BYTES, 90);
  assert.equal(decodeFrame(frame), null);
  paintStrip(frame, encodeCode(VECTORS[0][0]));
  assert.deepEqual(decodeFrame(frame), VECTORS[0][0]);
});

test("only the centre of a cell decides its bit", () => {
  const frame = Buffer.alloc(FRAME_BYTES, 90);
  paintStrip(frame, encodeCode(VECTORS[0][0]));
  for (let x = 0; x < WIDTH; x += 1) {
    if (x % 16 < 4 || x % 16 > 11) for (let y = STRIP_TOP; y < STRIP_TOP + 16; y += 1) frame[y * WIDTH + x] = 128;
  }
  assert.deepEqual(decodeFrame(frame), VECTORS[0][0]);
});

test("erasing covers the strip in all three planes and nothing above it", () => {
  const frame = Buffer.alloc(FRAME_BYTES, 200);
  eraseStrip(frame);
  const chroma = LUMA_BYTES / 4;
  const above = (STRIP_TOP / 2) * (WIDTH / 2);
  const only = (from, to, value) => assert.ok(frame.subarray(from, to).every((byte) => byte === value));
  only(0, STRIP_TOP * WIDTH, 200);
  only(STRIP_TOP * WIDTH, LUMA_BYTES, GROUND.y);
  only(LUMA_BYTES, LUMA_BYTES + above, 200);
  only(LUMA_BYTES + above, LUMA_BYTES + chroma, GROUND.u);
  only(LUMA_BYTES + chroma, LUMA_BYTES + chroma + above, 200);
  only(LUMA_BYTES + chroma + above, FRAME_BYTES, GROUND.v);
});
