"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const { buildWaiting } = require("../../live/card.cjs");
const { FRAME_BYTES } = require("../../live/frame-code.cjs");
const { createSpawn } = require("./support/fakes.cjs");

test("waiting pictures are read whole, and missing or broken ones are logged once", async (t) => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), "live-waiting-"));
  t.after(() => fs.rmSync(directory, { recursive: true, force: true }));
  ["uz", "ru"].forEach((locale) => fs.writeFileSync(path.join(directory, locale + ".png"), locale));
  const lines = [];
  const calls = createSpawn();
  const spawn = (command, args, options) => {
    const child = calls(command, args, options);
    const good = args.some((value) => value.endsWith("uz.png"));
    child.stdout.on("end", () => child.leave(good ? 0 : 1));
    child.stdout.end(good ? Buffer.alloc(FRAME_BYTES, 9) : Buffer.alloc(10));
    return child;
  };
  const log = { event: (name, fields) => lines.push([name, fields]) };
  const pictures = await buildWaiting({ fs, directory, locales: ["en", "uz", "ru"], log, spawn });
  assert.deepEqual(Object.keys(pictures).filter((locale) => pictures[locale]), ["uz"]);
  assert.ok(pictures.uz.every((byte) => byte === 9));
  assert.deepEqual(lines, [["waiting_missing", { locales: ["en", "ru"] }]]);
});
