"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const fs = require("node:fs");
const os = require("node:os");
const path = require("node:path");
const { controlToken } = require("../../live/control-server.cjs");
const { startSupervisor } = require("../../live/supervisor.cjs");

const SECRET = "fixture-secret-not-real-0123456789";

test("neither the secret nor the control value reaches the log", async (t) => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), "live-supervisor-"));
  t.after(() => fs.rmSync(directory, { recursive: true, force: true }));
  const lines = [];
  const start = startSupervisor({
    env: {
      LIVE_BROADCAST_SECRET: SECRET,
      LIVE_APP_URL: "http://127.0.0.1:9",
      LIVE_CHROMIUM_PATH: process.execPath,
      LIVE_RUNTIME_DIR: directory,
    },
    stageDir: path.join(directory, "absent"),
    spawn: () => {
      throw new Error("first " + SECRET + " second " + controlToken(SECRET));
    },
    write: (line) => lines.push(line),
  });
  await assert.rejects(start, /stage_missing/);
  assert.equal(JSON.parse(lines[0]).reason, "first [hidden] second [hidden]");
});
