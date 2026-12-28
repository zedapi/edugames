"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const childProcess = require("node:child_process");
const fs = require("node:fs");
const net = require("node:net");
const os = require("node:os");
const path = require("node:path");
const { FRAME_BYTES } = require("../../live/frame-code.cjs");
const { createLog } = require("../../live/log.cjs");
const { createStageRig } = require("../../live/stage-rig.cjs");
const { createStateServer } = require("../../live/state-server.cjs");
const { startSupervisor } = require("../../live/supervisor.cjs");
const { createClock, createSpawn, settle } = require("./support/fakes.cjs");
const { signedCall } = require("./support/signed-call.cjs");

const ROOT = path.join(__dirname, "../../..");
const SECRET = "fixture-secret-not-real-0123456789";

function scratch(t) {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), "live-show-"));
  t.after(() => fs.rmSync(directory, { recursive: true, force: true }));
  return directory;
}

function stageWithShow(directory) {
  const stageDir = path.join(directory, "stage");
  fs.mkdirSync(path.join(stageDir, "show"), { recursive: true });
  fs.writeFileSync(path.join(stageDir, "index.html"), "<p>stage</p>");
  fs.writeFileSync(path.join(stageDir, "show", "index.html"), "<p>show</p>");
  return stageDir;
}

test("the page of the show has its own address beside the stage", async (t) => {
  const server = createStateServer({ stageDir: stageWithShow(scratch(t)), state: () => ({ v: 2 }) });
  await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
  t.after(() => server.close());
  const base = "http://127.0.0.1:" + server.address().port;
  const read = async (target) => (await fetch(base + target)).text();
  assert.deepEqual([await read("/"), await read("/show/")], ["<p>stage</p>", "<p>show</p>"]);
  assert.equal((await fetch(base + "/show")).status, 404);
});

test("another kind of broadcast gets a fresh browser on its own page", async (t) => {
  const clock = createClock();
  const spawn = createSpawn();
  const killed = [];
  const rig = createStageRig({
    config: { runtimeDir: scratch(t), display: ":97", chromiumPath: "/opt/chrome", stagePort: 3400 },
    fs,
    spawn,
    mono: clock.mono,
    log: createLog({ now: clock.now, write() {} }),
    assembler: { reset() {}, push() {} },
    freshAt: () => null,
    missing: () => null,
    onCaptureLost() {},
    signal: (child, signal) => killed.push([spawn.calls.find((call) => call.child === child).command, signal]),
  });
  const pageOf = (index) => spawn.named("chrome")[index].args.find((value) => value.startsWith("--app="));
  rig.want(true);
  rig.step();
  spawn.named("Xvfb")[0].child.stdio[3].write("97\n");
  await settle();
  rig.step();
  rig.want(true, "/");
  rig.step();
  assert.deepEqual([pageOf(0), rig.generation(), killed], ["--app=http://127.0.0.1:3400/", 1, []]);

  rig.want(true, "/show/");
  rig.step();
  assert.deepEqual([rig.generation(), killed], [2, [["/opt/chrome", "SIGTERM"]]]);
  spawn.named("chrome")[0].child.leave(0);
  clock.pass(1000);
  rig.want(true, "/show/");
  rig.step();
  assert.deepEqual([pageOf(1), rig.generation(), spawn.named("chrome").length], ["--app=http://127.0.0.1:3400/show/", 3, 2]);
  rig.want(false, "/");
  rig.want(true, "/show/");
  assert.equal(killed.length, 1);
});

async function freePort() {
  const server = net.createServer();
  await new Promise((resolve) => server.listen(0, "127.0.0.1", resolve));
  const { port } = server.address();
  await new Promise((resolve) => server.close(resolve));
  return String(port);
}

async function start(t, options) {
  const directory = scratch(t);
  const lines = [];
  const controlPort = await freePort();
  const spawn = (command, args, given) => {
    const child = createSpawn()(command, args, given);
    child.stdout.on("end", () => child.leave(0));
    child.kill = () => child.leave(null);
    child.stdout.end(Buffer.alloc(args.some((value) => value.endsWith("card.png")) ? FRAME_BYTES : 0, 1));
    return child;
  };
  const supervisor = await startSupervisor({
    env: {
      LIVE_BROADCAST_SECRET: SECRET,
      LIVE_APP_URL: "http://127.0.0.1:9",
      LIVE_CHROMIUM_PATH: process.execPath,
      LIVE_RUNTIME_DIR: directory,
      LIVE_STAGE_PORT: await freePort(),
      LIVE_CONTROL_PORT: controlPort,
    },
    waitingDir: path.join(directory, "absent"),
    stageDir: stageWithShow(directory),
    spawn,
    write: (line) => lines.push(JSON.parse(line)),
    ...options(directory),
  });
  const base = "http://127.0.0.1:" + controlPort;
  const state = (await signedCall(base, { secret: SECRET, path: "/state" })).json();
  const { ok } = await (await fetch(base + "/healthz")).json();
  await supervisor.stop();
  return { ok, offered: state.show, refused: lines.filter(({ event }) => event === "show_unavailable").map(({ reason }) => reason) };
}

function copyOfShow(directory) {
  const showDir = path.join(directory, "engine");
  fs.cpSync(path.join(ROOT, "realtime/live/show"), showDir, { recursive: true });
  return showDir;
}

test("the state names the languages of the show", async (t) => {
  assert.deepEqual(await start(t, () => ({})), { ok: true, offered: ["uz", "en", "ru", "de", "es"], refused: [] });
  const one = (directory) => {
    const showDir = copyOfShow(directory);
    for (const locale of ["en", "ru", "de", "es"]) fs.rmSync(path.join(showDir, "questions", locale + ".json"));
    return { showDir };
  };
  assert.deepEqual(await start(t, one), { ok: true, offered: ["uz"], refused: [] });
});

test("a damaged or missing file of the show costs the show and not the service", async (t) => {
  const change = (work) => (directory) => {
    const showDir = copyOfShow(directory);
    work(showDir);
    return { showDir };
  };
  const cases = [
    [change((showDir) => fs.writeFileSync(path.join(showDir, "questions/uz.json"), "{")), "uz.json is not JSON"],
    [change((showDir) => fs.writeFileSync(path.join(showDir, "questions/ru.json"), "{}")), "questions/ru.json is damaged"],
    [change((showDir) => fs.rmSync(path.join(showDir, "questions"), { recursive: true })), "the show has no questions"],
    [(directory) => ({ showDir: path.join(directory, "absent") }), /ENOENT/],
    [(directory) => {
      fs.rmSync(path.join(directory, "stage", "show"), { recursive: true });
      return {};
    }, "the show has no page"],
  ];
  for (const [options, reason] of cases) {
    const { ok, offered, refused } = await start(t, options);
    assert.deepEqual([ok, offered, refused.length], [true, [], 1]);
    assert.match(refused[0], reason instanceof RegExp ? reason : new RegExp("^" + reason + "$"));
  }
});

test("the host scripts name every file the service needs for the show", () => {
  const script = '. scripts/live-host-common.sh; printf "%s\\n" "${LIVE_RELEASE_FILES[@]}"';
  const named = childProcess.execFileSync("bash", ["-c", script], { cwd: ROOT, encoding: "utf8" }).trim().split("\n");
  const list = (directory, test) => fs.readdirSync(path.join(ROOT, directory)).filter(test).map((name) => directory + "/" + name);
  const page = "realtime/live/stage/show";
  const drawn = fs.existsSync(path.join(ROOT, page));
  const parts = drawn ? fs.readdirSync(path.join(ROOT, page), { withFileTypes: true, recursive: true }).filter((entry) => entry.isFile()) : [];
  const needed = [
    ...list("realtime/live/show", (name) => /\.(cjs|json)$/.test(name)),
    ...list("realtime/live/show/questions", (name) => /^[a-z]{2}\.json$/.test(name)),
    ...list("realtime/live/sound", (name) => name.endsWith(".mp3")),
    ...parts.map((entry) => path.relative(ROOT, path.join(entry.parentPath, entry.name))),
    "realtime/lib/math-questions.cjs",
    page + "/index.html",
  ];
  assert.deepEqual(needed.filter((file) => !named.includes(file)), []);
  const absent = named.filter((file) => (drawn || !file.startsWith(page)) && !fs.existsSync(path.join(ROOT, file)));
  assert.deepEqual(absent, []);
});
