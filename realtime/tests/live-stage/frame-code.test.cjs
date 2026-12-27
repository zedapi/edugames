"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");

const load = () => import("../../live/stage/frame-code.js");
const hex = (bytes) => Buffer.from(bytes).toString("hex");

test("the checksum gives the published check value", async () => {
  const { crc16 } = await load();
  assert.equal(crc16(Buffer.from("123456789")), 0x29b1);
});

test("both contract vectors are encoded byte for byte", async () => {
  const { encodeFrameCode, SCENE_CODES } = await load();
  assert.equal(
    hex(encodeFrameCode({ generation: 7, tick: 1234567890, scene: SCENE_CODES.result, revision: 3 })),
    "ed6a0007499602d20200036acaaaaa",
  );
  assert.equal(
    hex(encodeFrameCode({ generation: 65535, tick: 4294967295, scene: SCENE_CODES.end, revision: 65535 })),
    "ed6affffffffffff04ffff7e23aaaa",
  );
});

test("a control revision above 16 bits is written modulo 65536", async () => {
  const { encodeFrameCode } = await load();
  const wrapped = encodeFrameCode({ generation: 7, tick: 1, scene: 1, revision: 65539 });
  assert.deepEqual(wrapped, encodeFrameCode({ generation: 7, tick: 1, scene: 1, revision: 3 }));
});

test("every scene has the code the pump expects", async () => {
  const { SCENE_CODES } = await load();
  assert.deepEqual({ ...SCENE_CODES }, { idle: 0, match: 1, result: 2, break: 3, end: 4 });
});

test("the strip is 120 cells of pure black and white, most significant bit first", async () => {
  const { drawFrameCode, encodeFrameCode } = await load();
  const bytes = encodeFrameCode({ generation: 7, tick: 1234567890, scene: 2, revision: 3 });
  const cells = [];
  const context = {
    fillStyle: "",
    fillRect(x, y, width, height) {
      cells.push({ x, y, width, height, color: this.fillStyle });
    },
  };
  drawFrameCode(context, bytes);

  assert.equal(cells.length, 120);
  cells.forEach((cell, index) => {
    assert.deepEqual([cell.x, cell.y, cell.width, cell.height], [index * 16, 0, 16, 16]);
  });
  const bits = cells.map((cell) => ({ "#ffffff": "1", "#000000": "0" })[cell.color]).join("");
  assert.equal(BigInt(`0b${bits}`).toString(16), "ed6a0007499602d20200036acaaaaa");
});
