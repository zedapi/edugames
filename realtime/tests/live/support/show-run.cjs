"use strict";

const childProcess = require("node:child_process");
const fs = require("node:fs");
const path = require("node:path");
const { loadShow } = require("../../../live/show/index.cjs");
const { startSupervisor } = require("../../../live/supervisor.cjs");
const { createFakeLaravel } = require("./fake-laravel.cjs");
const { signedCall } = require("./signed-call.cjs");

const SECRET = "fixture-secret-not-real-0123456789";
const KEY = "fixture-key-0000-1111";
const USAGE =
  "Manual tool, not a test: LIVE_CHROMIUM_PATH=/path/to/chrome node show-run.cjs <empty scratch directory> [match | end | cpu ...]\n";
const scratch = process.argv[2];
const parts = process.argv.slice(3);
const ORDER = JSON.parse(fs.readFileSync(path.join(__dirname, "show/order.json"), "utf8"));
const GRAYS = { opening: 80, pair: 100, question: 60, answer: 220, result: 160, table: 130, closing: 190 };
const SCENES_OF_EFFECTS = { start: "question", right: "answer", wrong: "answer", winner: "result" };
const RATE = 44100;
const SILENT = 60;
const QUARTER_HOUR = 900000;
const lines = [];
const show = loadShow();
const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const note = (name, value) => process.stdout.write(name + " " + JSON.stringify(value) + "\n");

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

function readRecording(file) {
  const run = (command, args) => childProcess.execFileSync(command, args, { maxBuffer: 2 ** 30 });
  const probe = (stream) => {
    const args = ["-v", "error", "-select_streams", stream, "-show_entries", "packet=pts_time", "-of", "csv=p=0", file];
    return run("ffprobe", args).toString().trim().split("\n").map(Number.parseFloat).sort((left, right) => left - right);
  };
  const lumas = run("ffmpeg", ["-v", "error", "-i", file, "-map", "0:v", "-vf", "crop=16:16:1672:292,scale=1:1,format=gray", "-vsync", "passthrough", "-f", "rawvideo", "pipe:1"]);
  const sound = run("ffmpeg", ["-v", "error", "-i", file, "-map", "0:a", "-ac", "2", "-f", "s16le", "pipe:1"]);
  const [pictures, voices] = [probe("v"), probe("a")];
  const sceneOf = (luma) => Object.keys(GRAYS).find((name) => Math.abs(GRAYS[name] - luma) < 5) || "card";
  return { scenes: Array.from(lumas, sceneOf), pictures, sound, voicesFrom: voices[0] };
}

function onsets({ sound, voicesFrom }) {
  const found = [];
  let quiet = 0;
  for (let at = 0; at + 3 < sound.length; at += 4) {
    const loud = Math.max(Math.abs(sound.readInt16LE(at)), Math.abs(sound.readInt16LE(at + 2))) > SILENT;
    if (loud && quiet > RATE / 5) found.push(voicesFrom + at / 4 / RATE);
    quiet = loud ? 0 : quiet + 1;
  }
  return found;
}

function changesOf({ scenes, pictures }) {
  return scenes.flatMap((name, index) => (index && scenes[index - 1] !== name ? [{ name, at: pictures[index] }] : []));
}

function compare(recording, cues, start, openedAt) {
  const changes = changesOf(recording).filter(({ name }) => name !== "card");
  const heard = onsets(recording);
  return cues.flatMap(({ at, name }) => {
    const about = (start + at - openedAt) / 1000;
    const picture = changes.find((change) => change.name === SCENES_OF_EFFECTS[name] && Math.abs(change.at - about) < 1);
    if (!picture) return [];
    const sound = heard.find((moment) => Math.abs(moment - picture.at) < 0.4);
    return [{ name, pictureS: Number(picture.at.toFixed(2)), soundAfterMs: sound === undefined ? null : Math.round((sound - picture.at) * 1000) }];
  });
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
    return { reason: own.at(-1).reason, first: own.find((row) => row.first_frame_at).first_frame_at, own, recording: readRecording(kept) };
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
    await command({ desired: "off", picture_revision: 4 });
    const { reason, recording, own } = await finish("match");
    const opened = start + result - 1000 * changesOf(recording).find(({ name }) => name === "result").at;
    const scenes = changesOf(recording).map(({ name }) => name);
    note("effects", compare(recording, programme.cues, start, opened));
    note("match", {
      reason,
      scenes,
      cardsBeforeStop: scenes.slice(0, scenes.lastIndexOf("question")).includes("card"),
      music: [music.status, music.shown],
      quiet: [quiet.status, quiet.shown],
      switched,
      longestPlan: Math.max(...own.map((row) => JSON.stringify(row.show).length)),
    });
  }
  if (has("end")) {
    const ends = Date.now() + 16000;
    await begin({ ends_at: ends, sound: { music: true, effects: true }, show: { ...ORDER.show, first_frame_at: null, plan: null } });
    const { reason, first, own, recording } = await finish("end");
    const { scenes } = recording;
    note("end", {
      reason,
      scenes: changesOf(recording).map(({ name }) => name),
      lastPicture: scenes.at(-1),
      closedAfterEndMs: Math.round(first - ends + (recording.pictures.at(-1) - recording.pictures[0]) * 1000),
      plan: own.find((row) => row.show.plan).show.plan,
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
