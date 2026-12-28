"use strict";

const childProcess = require("node:child_process");
const fs = require("node:fs");
const path = require("node:path");
const { loadShow } = require("../../../live/show/index.cjs");
const { startSupervisor } = require("../../../live/supervisor.cjs");
const { createFakeLaravel } = require("./fake-laravel.cjs");
const { loadEffects } = require("../../../live/tape.cjs");
const { changeNear, codedFrames, flashesAfter, readRecording, soundNear } = require("./show-recording.cjs");
const { signedCall } = require("./signed-call.cjs");

const SECRET = "fixture-secret-not-real-0123456789";
const KEY = "fixture-key-0000-1111";
const USAGE =
  "Manual tool, not a test: LIVE_CHROMIUM_PATH=/path/to/chrome node show-run.cjs <empty scratch directory> [match | end | whole | cpu ...]\n";
const scratch = process.argv[2];
const parts = process.argv.slice(3);
const ORDER = JSON.parse(fs.readFileSync(path.join(__dirname, "show/order.json"), "utf8"));
const QUARTER_HOUR = 900000;
const lines = [];
const writes = [];
const show = loadShow();
const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const note = (name, value) => process.stdout.write(name + " " + JSON.stringify(value) + "\n");

function spawn(command, args, options) {
  const child = childProcess.spawn(command, args, options);
  if (command === "ffmpeg" && args.includes("pipe:4")) {
    const write = child.stdin.write.bind(child.stdin);
    let card = null;
    writes.length = 0;
    child.stdin.write = (bytes, done) => {
      card = card || bytes;
      writes.push({ at: Date.now(), card: bytes === card });
      return write(bytes, done);
    };
  }
  return child;
}

function memory() {
  const kilobytes = Array.from(usage().keys()).map((pid) => {
    try {
      return Number(fs.readFileSync("/proc/" + pid + "/smaps_rollup", "utf8").match(/^Pss:\s+(\d+)/m)[1]);
    } catch (_) {
      return 0;
    }
  });
  return Math.round(kilobytes.reduce((sum, value) => sum + value, 0) / 1024);
}

async function until(check, limit = 30000) {
  const deadline = Date.now() + limit;
  while (!(await check())) {
    if (Date.now() > deadline) throw new Error("waited too long for " + check);
    await wait(10);
  }
}

function usage() {
  const rows = fs
    .readdirSync("/proc")
    .filter((name) => /^\d+$/.test(name))
    .flatMap((pid) => {
      try {
        const fields = fs.readFileSync("/proc/" + pid + "/stat", "utf8").split(") ").at(-1).split(" ");
        const args = fs.readFileSync("/proc/" + pid + "/cmdline", "utf8").replaceAll("\0", " ");
        return [{ pid, parent: fields[1], cpu: (Number(fields[11]) + Number(fields[12])) / 100, args }];
      } catch (_) {
        return [];
      }
    });
  const mine = new Set([String(process.pid)]);
  for (let size = 0; size !== mine.size; ) {
    size = mine.size;
    rows.forEach(({ pid, parent }) => mine.has(parent) && mine.add(pid));
  }
  const nameOf = ({ pid, args }) => {
    if (pid === String(process.pid)) return "service";
    if (args.includes("x11grab")) return "capture";
    if (args.includes("pipe:4")) return "encoder";
    return args.startsWith("Xvfb") ? "display" : args.includes("chrom") ? "browser" : "other";
  };
  return new Map(rows.filter(({ pid }) => mine.has(pid)).map((row) => [row.pid, { name: nameOf(row), cpu: row.cpu }]));
}

async function measureUsage(ms) {
  const [before, from] = [usage(), Date.now()];
  await wait(ms);
  const seconds = (Date.now() - from) / 1000;
  const totals = { total: 0 };
  usage().forEach(({ name, cpu }, pid) => {
    const cores = (cpu - (before.get(pid)?.cpu || 0)) / seconds;
    totals[name] = (totals[name] || 0) + cores;
    totals.total += cores;
  });
  return Object.fromEntries(Object.entries(totals).map(([name, cores]) => [name, Number(cores.toFixed(3))]));
}

function summary(values) {
  const sorted = values.slice().sort((left, right) => left - right);
  const at = (share) => Number(sorted[Math.min(sorted.length - 1, Math.floor(sorted.length * share))].toFixed(2));
  return { least: at(0), middle: at(0.5), p95: at(0.95), most: at(1) };
}

async function judge({ recording, written }, { cues, endsAt, sceneAt }, start, until = start + endsAt) {
  const clips = await loadEffects({ spawn: childProcess.spawn, directory: path.join(__dirname, "../../../live/sound"), log: { event: note } });
  const frameAt = (ms) => written.findIndex(({ at }) => at >= start + ms);
  const heard = cues
    .filter(({ at }) => start + at < until - 1000)
    .map((cue) => ({ ...cue, frame: frameAt(cue.at) }))
    .filter(({ frame }) => frame > 30 && written.slice(frame - 30, frame + 30).length === 60)
    .filter(({ frame }) => written.slice(frame - 30, frame + 30).every(({ card }) => !card))
    .map(({ at, frame, name }) => {
      const change = changeNear(recording, frame);
      const sound = soundNear(recording, clips[name], recording.pictures[change.frame]);
      return { name, at, pictureAfterMs: written[change.frame].at - start - at, ...sound };
    });
  const effects = {};
  for (const name of Object.keys(clips)) {
    const own = heard.filter((effect) => effect.name === name);
    if (!own.length) continue;
    effects[name] = { count: own.length, soundAfterPictureMs: summary(own.map(({ afterMs }) => afterMs)), leastMatch: summary(own.map(({ match }) => match)).least };
  }
  const scenes = [];
  for (let at = 0; at < endsAt; at += sceneAt(at).length) scenes.push({ at, name: sceneAt(at).scene });
  const changes = scenes
    .filter(({ at }) => start + at < until - 1000)
    .map(({ at, name }) => ({ name, frame: frameAt(at) }))
    .filter(({ frame }) => frame > 1 && written[frame - 1].at < written[frame].at && !written.slice(frame - 1, frame + 27).some(({ card }) => card))
    .map(({ name, frame }) => ({ name, ...changeNear(recording, frame) }));
  return {
    effects,
    pictureAfterMomentMs: heard.length ? summary(heard.map(({ pictureAfterMs }) => pictureAfterMs)) : null,
    scenes: Array.from(new Set(changes.map(({ name }) => name))),
    changes: changes.length,
    smallestChange: Number(Math.min(...changes.map(({ size }) => size)).toFixed(1)),
    oldSceneAgain: changes.reduce((sum, change) => sum + flashesAfter(recording, change), 0),
    framesWithCode: codedFrames(recording),
    frames: [written.length, recording.pictures.length],
    cards: written.reduce((all, { card }, index) => (card && (!index || !written[index - 1].card) ? all.concat([[index, 1]]) : (card && (all.at(-1)[1] += 1), all)), []),
  };
}

async function main() {
  const laravel = createFakeLaravel({ secret: SECRET, key: KEY });
  const output = path.join(scratch, "out.flv");
  const stageDir = path.join(scratch, "stage");
  const controlPort = process.env.LIVE_CONTROL_PORT || "3521";
  fs.cpSync(path.join(__dirname, "../../../live/stage"), stageDir, { recursive: true });
  fs.cpSync(process.env.LIVE_FIXTURE_SHOW || path.join(__dirname, "show/stage"), path.join(stageDir, "show"), { recursive: true });
  const supervisor = await startSupervisor({
    env: {
      LIVE_BROADCAST_SECRET: SECRET,
      LIVE_APP_URL: "http://127.0.0.1:" + (await laravel.listen()),
      LIVE_CHROMIUM_PATH: process.env.LIVE_CHROMIUM_PATH,
      LIVE_DISPLAY: process.env.LIVE_DISPLAY || ":93",
      LIVE_STAGE_PORT: process.env.LIVE_STAGE_PORT || "3520",
      LIVE_CONTROL_PORT: controlPort,
      LIVE_RUNTIME_DIR: path.join(scratch, "runtime"),
      LIVE_TEST_OUTPUT: output,
      LIVE_TEST_NO_SANDBOX: "1",
    },
    stageDir,
    spawn,
    write: (line) => lines.push(line),
  });
  process.on("exit", () => supervisor.kill());
  const control = "http://127.0.0.1:" + controlPort;
  const reports = laravel.calls.reports;
  const has = (name) => !parts.length || parts.includes(name);
  let session = 0;

  const command = async (fields) => {
    const wanted = laravel.change(fields);
    const answer = await signedCall(control, { secret: SECRET, method: "POST", path: "/control", body: JSON.stringify({ session: wanted }) });
    return { status: answer.status, ...answer.json() };
  };
  const begin = async (fields) => {
    session += 1;
    laravel.set({ ...ORDER, id: session, revision: 1, picture_revision: 1, ...fields });
    await until(() => reports.some((row) => row.session_id === session && row.shown === "game"));
  };
  const finish = async (name) => {
    await until(() => laravel.session() === null);
    const own = reports.filter((row) => row.session_id === session);
    const kept = path.join(scratch, name + ".flv");
    fs.copyFileSync(output, kept);
    return { reason: own.at(-1).reason, first: own.find((row) => row.first_frame_at).first_frame_at, own, recording: readRecording(kept), written: writes.slice() };
  };
  const stateOf = async () => (await signedCall(control, { secret: SECRET, path: "/state" })).json();

  note("state", await stateOf());
  if (has("match")) {
    const { seed, points, cursor } = ORDER.show;
    const programme = show.programme({ seed, points, cursor, locale: "uz", left: QUARTER_HOUR });
    const result = programme.cues.find(({ name }) => name === "winner").at;
    const start = Math.floor((Date.now() + 14000 - result) / 1000) * 1000;
    const showNow = { seed, points, cursor, first_frame_at: start, plan: show.version("uz") };
    await begin({ ends_at: start + QUARTER_HOUR, sound: { music: false, effects: true }, show: showNow });
    const next = programme.cues.find(({ at, name }) => name === "start" && at > result).at;
    await wait(start + next + 1500 - Date.now());
    const music = await command({ sound: { music: true, effects: true } });
    await wait(1000);
    const quiet = await command({ sound: { music: false, effects: false } });
    await wait(3000);
    const switched = reports.at(-1).sound;
    const hidden = await command({ hidden: true, picture_revision: 4 });
    await wait(4000);
    const shown = await command({ hidden: false, picture_revision: 5 });
    await wait(3000);
    const stoppedAt = Date.now();
    await command({ desired: "off", picture_revision: 6 });
    const run = await finish("match");
    note("match", {
      reason: run.reason,
      ...(await judge(run, programme, start, stoppedAt)),
      music: [music.status, music.shown],
      quiet: [quiet.status, quiet.shown],
      switched,
      hidden: [hidden.status, hidden.shown, hidden.sound],
      shown: [shown.status, shown.shown],
      stopAtFrame: run.written.findIndex(({ at }) => at >= stoppedAt),
    });
  }
  if (has("end")) {
    const ends = Date.now() + 16000;
    await begin({ ends_at: ends, sound: { music: true, effects: true }, show: { ...ORDER.show, first_frame_at: null, plan: null } });
    const run = await finish("end");
    note("end", {
      reason: run.reason,
      frames: [run.written.length, run.recording.pictures.length],
      cardsAfterStart: run.written.slice(run.written.findIndex(({ card }) => !card)).filter(({ card }) => card).length,
      framesWithCode: codedFrames(run.recording),
      closedAfterEndMs: run.written.at(-1).at - ends,
      plan: run.own.find((row) => row.show.plan).show.plan,
    });
  }
  if (parts.includes("whole")) {
    const { seed, points, cursor } = ORDER.show;
    await begin({ ends_at: Date.now() + QUARTER_HOUR, sound: { music: true, effects: true }, show: { seed, points, cursor, first_frame_at: null, plan: null } });
    const start = Math.floor(reports.find((row) => row.session_id === session && row.first_frame_at).first_frame_at / 1000) * 1000;
    const { ends_at: ends } = laravel.session();
    laravel.set({ ...laravel.session(), show: { ...laravel.session().show, first_frame_at: start, plan: show.version("uz") } });
    const programme = show.programme({ seed, points, cursor, locale: "uz", left: ends - start });
    note("programme", { start, endsAt: programme.endsAt, plan: programme.plan });
    const [cores, megabytes] = [[], []];
    while (laravel.session() !== null) {
      cores.push((await measureUsage(1000)).total);
      if (cores.length % 10 === 0) megabytes.push(memory());
    }
    const run = await finish("whole");
    const live = run.own.filter((row) => row.phase === "live").slice(3);
    note("whole", {
      reason: run.reason,
      ...(await judge(run, programme, start)),
      cores: summary(cores),
      megabytes: summary(megabytes),
      dropped: Math.max(...live.map((row) => row.encoder.dropped)),
      speed: summary(live.map((row) => row.encoder.speed)),
      fps: summary(live.map((row) => row.encoder.fps)),
      restarts: run.own.at(-1).restarts,
      closedAfterEndMs: run.written.at(-1).at - start - programme.endsAt,
    });
  }
  if (has("cpu")) {
    for (const source of ["demo", "show", "demo", "show"]) {
      const { seed, points, cursor } = ORDER.show;
      const start = Math.floor(Date.now() / 1000) * 1000 - 100000;
      const own = { sound: { music: true, effects: true }, show: { seed, points, cursor, first_frame_at: start, plan: show.version("uz") } };
      await begin({ source, ends_at: start + QUARTER_HOUR, ...(source === "show" ? own : { show: undefined, sound: undefined }) });
      await wait(3000);
      note("cpu " + source, await measureUsage(12000));
      laravel.change({ desired: "off" });
      await until(() => laravel.session() === null);
      await wait(2000);
    }
  }
  await supervisor.stop();
  laravel.close();
  fs.writeFileSync(path.join(scratch, "log.txt"), lines.join(""));
  process.exit(0);
}

if (!scratch || !fs.existsSync(scratch) || !process.env.LIVE_CHROMIUM_PATH) {
  process.stderr.write(USAGE);
  process.exit(2);
}

main().catch((error) => {
  process.stderr.write(lines.join("") + error.stack + "\n");
  process.exit(1);
});
