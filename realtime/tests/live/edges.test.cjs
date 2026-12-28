"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const childProcess = require("node:child_process");
const crypto = require("node:crypto");
const { once } = require("node:events");
const fs = require("node:fs");
const http = require("node:http");
const os = require("node:os");
const path = require("node:path");
const { FRAME_BYTES, HEIGHT, WIDTH } = require("../../live/frame-code.cjs");
const { captureArgs, chromiumArgs, roomChromiumArgs, xauthority, xvfbArgs } = require("../../live/processes.cjs");
const { createRoomPage } = require("../../live/room-page.cjs");

const chromiumPath = process.env.LIVE_CHROMIUM_PATH;
const PAGE =
  "<!doctype html><style>html,body{margin:0;height:100%;background:#fff}div{position:fixed;inset:0;background:#808080;border:1px solid #fff}</style><div></div>";
const [LINE, GROUND] = [235, 126];
const SPOTS = [0.1, 0.5, 0.9];

test("the screen is larger than the window, which Chromium would otherwise make one pixel smaller", () => {
  const [screenWidth, screenHeight] = xvfbArgs({ display: ":1", authFile: "/a" })[3].split("x").map(Number);
  const [width, height] = chromiumArgs({ stagePort: 1, profileDir: "/p" })
    .find((value) => value.startsWith("--window-size="))
    .split("=")[1]
    .split(",")
    .map(Number);
  assert.deepEqual([width, height], [WIDTH, HEIGHT]);
  assert.ok(screenWidth > width && screenHeight > height, screenWidth + "x" + screenHeight);
  const capture = captureArgs({ display: ":1" });
  assert.equal(capture[capture.indexOf("-video_size") + 1], WIDTH + "x" + HEIGHT);
});

function edges(frame) {
  const at = (x, y) => frame[y * WIDTH + x];
  const across = (y) => SPOTS.map((share) => at(Math.round(WIDTH * share), y));
  const down = (x) => SPOTS.map((share) => at(x, Math.round(HEIGHT * share)));
  return {
    left: [down(0), down(1)],
    right: [down(WIDTH - 1), down(WIDTH - 2)],
    top: [across(0), across(1)],
    bottom: [across(HEIGHT - 1), across(HEIGHT - 2)],
  };
}

function isFramed(frame) {
  const near = (values, wanted) => values.every((value) => Math.abs(value - wanted) <= 4);
  return Object.values(edges(frame)).every(([outer, inner]) => near(outer, LINE) && near(inner, GROUND));
}

async function capture(display, env) {
  const child = childProcess.spawn("ffmpeg", captureArgs({ display }), { env, stdio: ["ignore", "pipe", "ignore"] });
  const deadline = Date.now() + 20000;
  let rest = [];
  let size = 0;
  let frame = null;
  for await (const chunk of child.stdout) {
    rest.push(chunk);
    size += chunk.length;
    if (size < FRAME_BYTES) continue;
    const bytes = Buffer.concat(rest);
    const whole = size - (size % FRAME_BYTES);
    frame = bytes.subarray(whole - FRAME_BYTES, whole);
    rest = [bytes.subarray(whole)];
    size -= whole;
    if (isFramed(frame) || Date.now() > deadline) break;
  }
  child.kill("SIGKILL");
  return frame;
}

["bot show", "room"].forEach((show, index) => {
  const skip = chromiumPath ? false : "LIVE_CHROMIUM_PATH names no browser";
  test("a real captured frame of the " + show + " shows the page up to all four edges", { skip, timeout: 60000 }, async (t) => {
    const scratch = fs.mkdtempSync(path.join(os.tmpdir(), "live-edges-"));
    const display = ":" + (200 + ((process.pid * 2 + index) % 600));
    const authFile = path.join(scratch, "xauthority");
    const site = http.createServer((request, response) => response.writeHead(200, { "Content-Type": "text/html" }).end(PAGE));
    const children = [];
    t.after(async () => {
      for (const child of children.reverse()) {
        const gone = once(child, "exit");
        process.kill(-child.pid, "SIGKILL");
        await gone;
      }
      site.closeAllConnections();
      site.close();
      fs.rmSync(scratch, { recursive: true, force: true, maxRetries: 5 });
    });
    const start = (command, args, options) => {
      const child = childProcess.spawn(command, args, { ...options, detached: true });
      children.push(child);
      return child;
    };
    site.listen(0, "127.0.0.1");
    await once(site, "listening");
    const { port } = site.address();
    fs.writeFileSync(authFile, xauthority(display, crypto.randomBytes(16)), { mode: 0o600 });
    const screen = start("Xvfb", xvfbArgs({ display, authFile }), { stdio: ["ignore", "ignore", "ignore", "pipe"] });
    await once(screen.stdio[3], "data");

    const env = { PATH: process.env.PATH, DISPLAY: display, XAUTHORITY: authFile, HOME: scratch };
    const common = { profileDir: path.join(scratch, "profile"), noSandbox: process.getuid() === 0 };
    if (show === "room") {
      const origin = "http://room.test:" + port;
      const args = roomChromiumArgs({ ...common, host: "room.test", port, hosts: [] });
      const child = start(chromiumPath, args, { env, stdio: ["ignore", "ignore", "ignore", "pipe", "pipe"] });
      let page = null;
      await new Promise((resolve, reject) => {
        page = createRoomPage({ child, onReady: resolve, onFault: (kind) => reject(new Error(kind)) });
      });
      t.after(() => page.dispose());
      await page.open({ origin, address: origin + "/", ticket: "none", caption: null, frameCode: "", roomStrip: "", generation: 1, choice: 1 });
    } else {
      start(chromiumPath, chromiumArgs({ ...common, stagePort: port }), { env, stdio: "ignore" });
    }

    const frame = await capture(display, env);
    assert.ok(isFramed(frame), JSON.stringify(edges(frame)));
  });
});
