"use strict";

const childProcess = require("node:child_process");
const fs = require("node:fs");
const path = require("node:path");
const { FRAME_BYTES, LUMA_BYTES, WIDTH, decodeFrame } = require("../../../live/frame-code.cjs");
const { startSupervisor } = require("../../../live/supervisor.cjs");
const { createFakeLaravel } = require("./fake-laravel.cjs");
const { createFakeRoomSite } = require("./fake-room-site.cjs");
const { signedCall } = require("./signed-call.cjs");

const SECRET = "fixture-secret-not-real-0123456789";
const KEY = "fixture-key-0000-1111";
const USAGE = "Manual tool, not a test: LIVE_CHROMIUM_PATH=/path/to/chrome node room-run.cjs <empty scratch directory> [part ...]\n";
const scratch = process.argv[2];
const parts = process.argv.slice(3);
const COLORS = { card: [64, 64, 64], waiting: [192, 160, 48], A: [192, 48, 48], B: [48, 192, 48], C: [48, 48, 192] };
const SAMPLE_BYTES = 5880;
const frames = [];
const lines = [];
const commands = [];
const results = {};
const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

function nearest(red, green, blue) {
  let best = ["other", 45];
  Object.entries(COLORS).forEach(([name, color]) => {
    const distance = Math.hypot(color[0] - red, color[1] - green, color[2] - blue);
    if (distance < best[1]) best = [name, distance];
  });
  return best[0];
}

function kindOf(bytes) {
  const [x, y] = [1500, 300];
  const luma = 1.164 * (bytes[y * WIDTH + x] - 16);
  const at = (y / 2) * (WIDTH / 2) + x / 2;
  const u = bytes[LUMA_BYTES + at] - 128;
  const v = bytes[LUMA_BYTES + LUMA_BYTES / 4 + at] - 128;
  return nearest(luma + 1.793 * v, luma - 0.213 * u - 0.533 * v, luma + 2.112 * u);
}

function isClean(bytes) {
  const wanted = bytes[300 * WIDTH + 1500];
  for (let y = 8; y < 680; y += 16) {
    for (let x = 968; x < 1912; x += 16) if (Math.abs(bytes[y * WIDTH + x] - wanted) > 6) return false;
  }
  return true;
}

function loudness(sound) {
  const parts = [];
  for (let from = 0; from + 588 <= sound.length; from += 588) {
    let peak = 0;
    for (let at = from; at < from + 588; at += 4) peak = Math.max(peak, Math.abs(sound.readInt16LE(at)));
    parts.push(peak);
  }
  return parts;
}

function spawn(command, args, options) {
  const child = childProcess.spawn(command, args, options);
  commands.push(JSON.stringify([command, args, options.env]));
  if (command === "ffmpeg" && args.includes("pipe:4")) {
    const picture = child.stdin.write.bind(child.stdin);
    const voice = child.stdio[4].write.bind(child.stdio[4]);
    let sound = null;
    child.stdio[4].write = (bytes) => {
      sound = bytes;
      return voice(bytes);
    };
    child.stdin.write = (bytes, done) => {
      frames.push({
        at: Date.now(),
        kind: kindOf(bytes),
        clean: isClean(bytes),
        lit: bytes[270 * WIDTH + 480] > 128,
        strip: decodeFrame(bytes) !== null,
        loud: loudness(sound),
        right: bytes.length === FRAME_BYTES && sound.length === SAMPLE_BYTES,
      });
      return picture(bytes, done);
    };
  }
  return child;
}

function table() {
  return fs
    .readdirSync("/proc")
    .filter((name) => /^\d+$/.test(name))
    .flatMap((pid) => {
      try {
        const [, parent] = fs.readFileSync("/proc/" + pid + "/stat", "utf8").split(") ").at(-1).split(" ");
        return [{ pid, parent, args: fs.readFileSync("/proc/" + pid + "/cmdline", "utf8").replaceAll("\0", " ").trim() }];
      } catch (_) {
        return [];
      }
    })
    .filter(({ args }) => args);
}

function family() {
  const all = table();
  const mine = new Set([String(process.pid)]);
  for (let size = 0; size !== mine.size; ) {
    size = mine.size;
    all.forEach(({ pid, parent }) => mine.has(parent) && mine.add(pid));
  }
  return all.filter(({ pid }) => mine.has(pid));
}

function usage() {
  const totals = {};
  family().forEach(({ pid, args }) => {
    try {
      const fields = fs.readFileSync("/proc/" + pid + "/stat", "utf8").split(") ").at(-1).split(" ");
      const type = args.match(/--type=(\S+)/);
      const name = pid === String(process.pid) ? "service+harness" : args.split(" ")[0].split("/").at(-1) + (type ? ":" + type[1] : "");
      totals[pid] = { name: name + (args.includes("x11grab") ? ":capture" : ""), cpu: (Number(fields[11]) + Number(fields[12])) / 100 };
    } catch (_) {}
  });
  return totals;
}

async function until(check, limit = 20000) {
  const deadline = Date.now() + limit;
  while (!(await check())) {
    if (Date.now() > deadline) throw new Error("waited too long for " + check);
    await wait(10);
  }
  return Date.now();
}

function filesWith(directory, needles) {
  const found = [];
  fs.readdirSync(directory, { withFileTypes: true, recursive: true }).forEach((entry) => {
    const file = path.join(entry.parentPath, entry.name);
    if (!entry.isFile()) return;
    let bytes = null;
    try {
      bytes = fs.readFileSync(file);
    } catch (_) {
      return;
    }
    needles.forEach((needle, index) => bytes.includes(needle) && found.push([index, file.slice(directory.length)]));
  });
  return found;
}

function solid(color, file) {
  const hex = "0x" + color.map((value) => value.toString(16).padStart(2, "0")).join("");
  childProcess.execFileSync("ffmpeg", ["-v", "error", "-y", "-f", "lavfi", "-i", "color=" + hex + ":s=1920x1080,format=rgb24", "-frames:v", "1", file]);
}

const last = () => (frames.length ? frames.at(-1).kind : null);
const shows = (kind, limit) => until(() => last() === kind, limit);
const since = (at) => frames.filter((frame) => frame.at >= at);
const runs = (list) => list.reduce((all, { kind }) => (all.at(-1) === kind ? all : all.concat(kind)), []);

async function main() {
  const film = path.join(scratch, "film.webm");
  const site = createFakeRoomSite({ secret: SECRET, film });
  const [gamePort, strayPort] = await site.listen();
  const laravel = createFakeLaravel({ secret: SECRET, key: KEY, page: site.page });
  const port = await laravel.listen();
  const base = "http://localhost:" + port;
  const runtime = path.join(scratch, "runtime");
  const controlPort = process.env.LIVE_CONTROL_PORT || "3501";
  const output = path.join(scratch, "out.flv");
  const waitingDir = path.join(scratch, "waiting");
  fs.mkdirSync(waitingDir, { recursive: true });
  solid(COLORS.card, path.join(scratch, "card.png"));
  if (parts.includes("film")) {
    const coded = ["-c:v", "libvpx", "-b:v", "3M", "-deadline", "realtime", "-cpu-used", "8"];
    childProcess.execFileSync("ffmpeg", ["-v", "error", "-y", "-f", "lavfi", "-i", "testsrc2=s=1280x720:r=30:d=6", ...coded, film]);
  }
  solid(COLORS.waiting, path.join(waitingDir, "uz.png"));
  const supervisor = await startSupervisor({
    env: {
      LIVE_BROADCAST_SECRET: SECRET,
      LIVE_APP_URL: base,
      LIVE_CHROMIUM_PATH: process.env.LIVE_CHROMIUM_PATH,
      LIVE_DISPLAY: process.env.LIVE_DISPLAY || ":94",
      LIVE_STAGE_PORT: process.env.LIVE_STAGE_PORT || "3500",
      LIVE_CONTROL_PORT: controlPort,
      LIVE_GAME_PORT: String(gamePort),
      LIVE_RUNTIME_DIR: runtime,
      LIVE_TEST_OUTPUT: output,
      LIVE_TEST_NO_SANDBOX: process.env.LIVE_TEST_SANDBOX ? "" : "1",
    },
    spawn,
    cardFile: path.join(scratch, "card.png"),
    waitingDir,
    scriptDir: process.env.LIVE_FIXTURE_STRIP || path.join(__dirname, "room"),
    write: (line) => lines.push(line),
  });
  process.on("exit", () => supervisor.kill());
  const control = "http://127.0.0.1:" + controlPort;
  const report = () => laravel.calls.reports.at(-1);
  const stateIs = (state, limit) => until(() => report() && report().room && report().room.state === state, limit);
  const command = async (fields) => {
    const session = laravel.change(fields);
    const at = Date.now();
    const answer = await signedCall(control, { secret: SECRET, method: "POST", path: "/control", body: JSON.stringify({ session }) });
    return { at, status: answer.status, took: Date.now() - at, signed: answer.signed, ...answer.json() };
  };
  const choose = (room, caption = null) => {
    const choice = laravel.session().room.choice + 1;
    return command({ room: { choice, mark: room ? room.mark : null, people: room ? room.people : null, caption } });
  };
  const note = (name, value) => {
    results[name] = value;
    process.stdout.write(name + " " + JSON.stringify(value) + "\n");
  };
  const loss = async (name, harm, { state, repair = () => {}, picture = "A", limit = 30000 }) => {
    await shows(picture, limit);
    await wait(1500);
    const at = Date.now();
    const reported = laravel.calls.reports.length;
    await harm();
    const gone = await until(() => last() === "waiting", 5000);
    const quiet = frames.length;
    const named = () => laravel.calls.reports.slice(reported).some(({ room }) => room && room.state === state);
    await until(() => named() || last() === picture, 8000);
    await repair();
    const back = await shows(picture, limit);
    const between = frames.slice(quiet + 1).filter((frame) => frame.kind === "waiting");
    note(name, {
      lostAfterMs: gone - at,
      state: named() ? state : "healed between two reports",
      backAfterMs: back - at,
      silent: between.every((frame) => Math.max(...frame.loud) === 0),
      kinds: runs(since(at)),
    });
  };
  const renderers = () => family().filter(({ args }) => args.includes("--type=renderer") && !args.includes("--extension-process"));
  const attempt = (...given) => loss(...given).catch((error) => note(given[0], error.message));
  const has = (name) => !parts.length || parts.includes(name);

  note("state", (await signedCall(control, { secret: SECRET, path: "/state" })).json());
  laravel.set({
    id: 12,
    revision: 1,
    desired: "on",
    hidden: false,
    source: "room",
    locale: "uz",
    ends_at: Date.now() + 600000,
    room: { choice: 0, mark: null, people: null, caption: null },
  });
  const onAt = Date.now();
  note("waitingFirst", { afterMs: (await shows("waiting")) - onAt, kinds: runs(frames) });
  await stateIs("empty");
  await wait(3000);
  const rooms = [site.addRoom(), site.addRoom(), site.addRoom()];
  const [a] = rooms;

  const first = await choose(a, "7-A \u2014 7-B");
  note("firstChoice", { answer: first, pictureAfterMs: (await shows("A")) - first.at, kinds: runs(since(first.at)) });
  await stateIs("on_air");
  note("onAirReport", { shown: report().shown, revision: report().revision, room: report().room, version: report().version });

  if (has("sync")) {
    await wait(Number(process.env.LIVE_FIXTURE_SYNC_MS) || 12000);
    note("syncUntil", frames.length);
  }
  if (has("cpu")) {
    if (parts.includes("film")) {
      site.tell({ video: "/fixture/film" });
      await until(() => site.seen.some((row) => row.video));
      await wait(3000);
    }
    const seconds = [];
    for (let index = 0; index < 30; index += 1) {
      const [was, at] = [usage(), Date.now()];
      await wait(1000);
      const spent = Object.entries(usage()).reduce((sum, [pid, row]) => sum + (was[pid] ? row.cpu - was[pid].cpu : 0), 0);
      seconds.push(Number(((spent * 1000) / (Date.now() - at)).toFixed(2)));
    }
    note("cpuSeconds", seconds.sort((left, right) => left - right));
    const before = usage();
    const from = Date.now();
    await wait(10000);
    const after = usage();
    const names = {};
    Object.entries(after).forEach(([pid, row]) => {
      names[row.name] = (names[row.name] || 0) + (row.cpu - (before[pid] ? before[pid].cpu : 0)) / ((Date.now() - from) / 1000);
    });
    Object.keys(names).forEach((name) => (names[name] = Number(names[name].toFixed(3))));
    note("cpu", { ...names, total: Number(Object.values(names).reduce((sum, value) => sum + value, 0).toFixed(3)) });
  }
  if (has("order")) {
    const asked = site.calls.length;
    const hide = await command({ hidden: true });
    await wait(1500);
    const hidden = runs(since(hide.at + 200));
    const show = await command({ hidden: false });
    await shows("A");
    note("hideShow", { hide, hidden, show, backAfterMs: since(show.at).find((frame) => frame.kind === "A").at - show.at });
    const caption = await command({ room: { ...laravel.session().room, caption: "Final" } });
    await until(() => site.seen.some((row) => row.caption === "Final"));
    note("caption", { answer: caption, kinds: runs(since(caption.at)), newTickets: site.calls.length - asked });
    const [, second] = [await choose(rooms[1]), await choose(rooms[2])];
    await shows("C");
    note("rapid", { status: second.status, afterMs: Date.now() - second.at, kinds: runs(since(second.at)), subscribed: site.subscribed(), choice: laravel.session().room.choice });
    const again = await choose(a);
    await shows("A");
    note("another", { afterMs: Date.now() - again.at, kinds: runs(since(again.at)) });
    site.tell({ scene: 2 });
    await wait(1000);
    note("scene2", last());
    site.tell({ scene: 0 });
    await shows("waiting");
    await stateIs("finished");
    const rematch = Date.now();
    site.tell({ scene: 1 });
    await shows("A");
    note("rematch", { afterMs: Date.now() - rematch, reason: report().reason });
  }
  if (parts.includes("slow")) {
    const [one, , three] = rooms;
    const asked = () => site.calls.filter(({ name }) => name === "ticket").length;
    const before = asked();
    site.slow(2500);
    const next = await choose(three);
    await shows("C", 30000);
    note("slowChange", { afterMs: frames.at(-1).at - next.at, tickets: asked() - before, kinds: runs(since(next.at)) });
    site.slow(0);
    await choose(one);
    await shows("A");
  }
  if (parts.includes("crash")) {
    await attempt("rendererCrashed", () => renderers().forEach(({ pid }) => process.kill(Number(pid), "SIGSEGV")), { state: "page_lost" });
  }
  if (has("losses")) {
    await attempt("beatStops", () => site.beat(false), { state: "page_lost", repair: () => site.beat(true) });
    await attempt("peopleChanged", () => {
      site.room(a.mark).people = "f".repeat(32);
      site.end("people_changed");
    }, { state: "people_changed", repair: () => (site.room(a.mark).people = a.people) });
    await attempt("gameServerGone", () => {
      site.break(true);
      site.end("lost");
    }, { state: "game_unreachable", repair: () => site.break(false) });
    await attempt("busyPage", () => site.tell({ busy: 2500 }), { state: "page_lost" });
    await attempt("pageLeaves", () => site.tell({ leave: "/fixture/watch.js" }), { state: "page_lost" });
    await attempt("rendererCrashed", () => renderers().forEach(({ pid }) => process.kill(Number(pid), "SIGSEGV")), { state: "page_lost" });
    await attempt("rendererKilled", () => renderers().forEach(({ pid }) => process.kill(Number(pid), "SIGKILL")), { state: "page_lost" });
    await attempt("browserKilled", () => process.kill(-supervisor.pids().browser, "SIGKILL"), { state: "page_lost" });
    await attempt("captureKilled", () => process.kill(-supervisor.pids().capture, "SIGKILL"), { state: "page_lost" });
    await attempt("recorderKilled", () => process.kill(-supervisor.pids().recorder, "SIGKILL"), { state: "sound_lost" });
    await attempt("pulseKilled", () => process.kill(-supervisor.pids().sound, "SIGKILL"), { state: "sound_lost" });
    await attempt("browserStopped", () => process.kill(-supervisor.pids().browser, "SIGSTOP"), { state: "page_lost" });
    await attempt("recorderStopped", () => process.kill(-supervisor.pids().recorder, "SIGSTOP"), { state: "sound_lost" });
  }
  if (has("walls")) {
    await shows("A", 30000);
    const stray = "http://127.0.0.1:" + strayPort + "/direct";
    const targets = [
      stray,
      "http://localhost:" + strayPort + "/name",
      "http://127.0.0.1:" + controlPort + "/healthz",
      "/fixture/redirect?to=" + encodeURIComponent(stray),
      "http://example.com/",
      "/fixture/watch.js",
    ];
    site.tell({ probe: targets });
    await until(() => site.seen.some((row) => row.probe));
    const { probe } = site.seen.find((row) => row.probe);
    const { storage, ...allowed } = probe;
    note("walls", { ...allowed, strays: site.strays, ticketInStorage: site.tickets.some((ticket) => storage.includes(ticket)) });
    await wait(1000);
    note("pageStillOnAir", last());
  }
  if (has("stall")) {
    await shows("A", 30000);
    await wait(2000);
    note("stallAt", frames.length);
    Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, 1000);
    await wait(8000);
    note("encoderStallAt", frames.length);
    process.kill(-supervisor.pids().encoder, "SIGSTOP");
    await wait(1000);
    process.kill(-supervisor.pids().encoder, "SIGCONT");
    await wait(8000);
    note("stallUntil", frames.length);
  }
  const secrets = [...site.tickets, KEY, SECRET];
  const environments = family().map(({ pid }) => {
    try {
      return pid === String(process.pid) ? "" : fs.readFileSync("/proc/" + pid + "/environ", "utf8");
    } catch (_) {
      return "";
    }
  });
  const places = { log: lines, commands, arguments: family().map(({ args }) => args), environments };
  const kindOfSecret = (secret) => (secret === KEY ? "key" : secret === SECRET ? "secret" : "ticket");
  note("secretSearch", {
    tickets: site.tickets.length,
    inTexts: Object.entries(places).flatMap(([place, texts]) =>
      secrets.filter((secret) => texts.some((text) => text.includes(secret))).map((secret) => place + ":" + kindOfSecret(secret)),
    ),
    inFiles: filesWith(runtime, secrets),
    dumps: fs.readdirSync(runtime, { recursive: true }).filter((name) => name.endsWith(".dmp")),
  });
  const listeners = childProcess.execFileSync("ss", ["-Hltnp"], { encoding: "utf8" });
  const own = new Set(family().map(({ pid }) => pid).filter((pid) => pid !== String(process.pid)));
  note("childListeners", listeners.split("\n").filter((row) => Array.from(row.matchAll(/pid=(\d+)/g)).some(([, pid]) => own.has(pid))));

  const off = await choose(null);
  await shows("waiting");
  await stateIs("empty");
  note("takeOff", { afterMs: since(off.at).find((frame) => frame.kind === "waiting").at - off.at, revoked: site.calls.at(-1).name, kinds: runs(since(off.at)) });
  const back = await choose(a);
  await shows("A");
  note("onAgain", { afterMs: Date.now() - back.at });
  const stop = await command({ desired: "off" });
  await until(() => ["idle"].includes(report().phase) || laravel.session() === null, 20000);
  note("stop", { answer: stop, closedAfterMs: Date.now() - stop.at, writtenForMs: frames.at(-1).at - stop.at, kinds: runs(since(stop.at)), revoked: site.calls.at(-1).name });
  await until(() => family().length === 1, 15000);
  note("leftProcesses", family().length - 1);
  await supervisor.stop();
  laravel.close();
  site.close();
  note("runtime", fs.readdirSync(runtime));
  note("frames", { count: frames.length, right: frames.every((frame) => frame.right), strips: frames.filter((frame) => frame.strip).length, unclean: frames.filter((frame) => !frame.clean).length, other: frames.filter((frame) => frame.kind === "other").length });
  fs.writeFileSync(path.join(scratch, "frames.json"), JSON.stringify({ results, frames, calls: site.calls }));
  fs.writeFileSync(path.join(scratch, "log.txt"), lines.join(""));
  process.exit(0);
}

if (!scratch || !fs.existsSync(scratch) || !process.env.LIVE_CHROMIUM_PATH) {
  process.stderr.write(USAGE);
  process.exit(2);
}

main().catch((error) => {
  fs.writeFileSync(path.join(scratch, "frames.json"), JSON.stringify({ results, frames }));
  process.stderr.write(lines.join("") + error.stack + "\n");
  process.exit(1);
});
