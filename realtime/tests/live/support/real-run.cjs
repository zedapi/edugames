"use strict";

const childProcess = require("node:child_process");
const fs = require("node:fs");
const path = require("node:path");
const { controlToken } = require("../../../live/control-server.cjs");
const { startSupervisor } = require("../../../live/supervisor.cjs");
const { createFakeLaravel } = require("./fake-laravel.cjs");

const SECRET = "fixture-secret-not-real-0123456789";
const TOKEN = controlToken(SECRET);
const KEY = "fixture-key-0000-1111";
const USAGE =
  "Manual tool, not a test: LIVE_CHROMIUM_PATH=/path/to/chrome node real-run.cjs <empty scratch directory> [short]\n";
const scratch = process.argv[2];
const chromium = process.env.LIVE_CHROMIUM_PATH;
const controlPort = process.env.LIVE_CONTROL_PORT || "3401";
const short = process.argv[3] === "short";
const writes = [];
const lines = [];
const commands = [];
const marks = {};
const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

function spawn(command, args, options) {
  const child = childProcess.spawn(command, args, options);
  commands.push(JSON.stringify([command, args, options.env]));
  if (args.includes("pipe:0")) {
    const write = child.stdin.write.bind(child.stdin);
    child.stdin.write = (bytes, done) => {
      writes.push(Date.now());
      return write(bytes, done);
    };
  }
  return child;
}

function usage() {
  const rows = childProcess.execFileSync("ps", ["-eo", "pid=,ppid=,rss=,comm="], { encoding: "utf8" });
  const all = rows
    .trim()
    .split("\n")
    .map((row) => row.trim().split(/\s+/));
  const mine = new Set([String(process.pid)]);
  for (let size = 0; size !== mine.size; ) {
    size = mine.size;
    all.forEach(([pid, parent, , name]) => mine.has(parent) && name !== "ps" && mine.add(pid));
  }
  const totals = {};
  all.forEach(([pid, , , name]) => {
    if (!mine.has(pid)) return;
    try {
      const fields = fs.readFileSync("/proc/" + pid + "/stat", "utf8").split(") ")[1].split(" ");
      const pss = fs.readFileSync("/proc/" + pid + "/smaps_rollup", "utf8").match(/^Pss:\s+(\d+)/m);
      totals[pid] = { name, cpu: (Number(fields[11]) + Number(fields[12])) / 100, mb: Number(pss[1]) / 1024 };
    } catch (_) {
      totals[pid] = totals[pid] || { name, cpu: 0, mb: 0 };
    }
  });
  return totals;
}

async function until(check, limit) {
  const deadline = Date.now() + limit;
  while (!(await check())) {
    if (Date.now() > deadline) throw new Error("waited too long for " + check);
    await wait(20);
  }
  return Date.now();
}

async function main() {
  const laravel = createFakeLaravel({ secret: SECRET, key: KEY });
  const port = await laravel.listen();
  const env = {
    LIVE_BROADCAST_SECRET: SECRET,
    LIVE_APP_URL: "http://127.0.0.1:" + port,
    LIVE_CHROMIUM_PATH: chromium,
    LIVE_DISPLAY: process.env.LIVE_DISPLAY,
    LIVE_STAGE_PORT: process.env.LIVE_STAGE_PORT,
    LIVE_CONTROL_PORT: controlPort,
    LIVE_RUNTIME_DIR: path.join(scratch, "runtime"),
    LIVE_TEST_OUTPUT: process.env.LIVE_TEST_OUTPUT || path.join(scratch, "out.flv"),
    LIVE_TEST_NO_SANDBOX: "1",
  };
  const ca = process.env.LIVE_FIXTURE_CA ? fs.readFileSync(process.env.LIVE_FIXTURE_CA) : undefined;
  const supervisor = await startSupervisor({
    env,
    ca,
    spawn,
    stageDir: process.env.LIVE_FIXTURE_STAGE || path.join(__dirname, "stage"),
    write: (line) => lines.push(line),
  });
  const kill = () => supervisor.kill();
  process.on("exit", kill);
  const control = "http://127.0.0.1:" + controlPort;
  const health = async () => (await fetch(control + "/healthz")).json();
  const shows = (value) => until(async () => (await health()).shown === value, 20000);
  const command = async (fields) => {
    const { id, revision, desired, hidden } = laravel.change(fields);
    const sentAt = Date.now();
    const answer = await fetch(control + "/control", {
      method: "POST",
      headers: { "X-Live-Control": TOKEN, "Content-Type": "application/json" },
      body: JSON.stringify({ session_id: id, revision, desired, hidden }),
    });
    return { sentAt, status: answer.status, body: await answer.json(), answeredAt: Date.now() };
  };

  laravel.set({
    id: 12,
    revision: 1,
    desired: "on",
    hidden: false,
    source: "demo",
    locale: "uz",
    ends_at: Date.now() + 120000,
  });
  marks.onAt = Date.now();
  await shows("game");
  marks.firstGameAt = Date.now();
  marks.pids = supervisor.pids();
  if (!short) {
    await wait(3000);
    const before = usage();
    const from = Date.now();
    await wait(10000);
    const after = usage();
    const seconds = (Date.now() - from) / 1000;
    marks.usage = Object.entries(after).map(([pid, row]) => ({
      name: row.name,
      cores: Number(((row.cpu - (before[pid] ? before[pid].cpu : 0)) / seconds).toFixed(3)),
      mb: Math.round(row.mb),
    }));
    const picture = await fetch(control + "/preview.jpg", { headers: { "X-Live-Control": TOKEN } });
    fs.writeFileSync(path.join(scratch, "preview.jpg"), Buffer.from(await picture.arrayBuffer()));
    marks.hide = await command({ hidden: true });
    await wait(3000);
    marks.show = await command({ hidden: false });
    await wait(3000);
    marks.killedAt = Date.now();
    process.kill(-supervisor.pids().browser, "SIGKILL");
    await shows("card");
    await shows("game");
    marks.browserBackAt = Date.now();
    marks.pidsAfterKill = supervisor.pids();
    await wait(3000);
    marks.frozenAt = Date.now();
    process.kill(-supervisor.pids().browser, "SIGSTOP");
    await shows("card");
    process.kill(-supervisor.pids().browser, "SIGCONT");
    await shows("game");
    await wait(2000);
    laravel.silence(true);
    marks.silentAt = Date.now();
    await shows("card");
    await wait(1000);
    laravel.silence(false);
    await shows("game");
  }
  await wait(3000);
  marks.off = await command({ desired: "off" });
  marks.closedAt = await until(async () => (await health()).phase === "idle", 20000);
  marks.reports = laravel.calls.reports.filter((row, index, all) => !index || row.phase !== all[index - 1].phase);
  marks.live = laravel.calls.reports.filter((row) => row.phase === "live").pop();
  marks.calls = { desired: laravel.calls.desired, output: laravel.calls.output };
  await wait(1500);
  marks.leftPids = supervisor.pids();
  await supervisor.stop();
  laravel.close();
  marks.leaks = [KEY, SECRET, TOKEN].map((value) => lines.concat(commands).some((text) => text.includes(value)));
  marks.runtime = fs.readdirSync(env.LIVE_RUNTIME_DIR);
  fs.writeFileSync(path.join(scratch, "marks.json"), JSON.stringify({ marks, writes }, null, 1));
  process.stdout.write(lines.join("") + JSON.stringify(marks, null, 1) + "\n");
  process.exit(0);
}

if (!scratch || !fs.existsSync(scratch) || !chromium || !["short", undefined].includes(process.argv[3])) {
  process.stderr.write(USAGE);
  process.exit(2);
}

main().catch((error) => {
  process.stderr.write(lines.join("") + error.stack + "\n");
  process.exit(1);
});
