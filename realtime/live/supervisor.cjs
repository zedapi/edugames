"use strict";

const childProcess = require("node:child_process");
const crypto = require("node:crypto");
const fs = require("node:fs");
const path = require("node:path");
const { performance } = require("node:perf_hooks");
const { createBroadcast } = require("./broadcast.cjs");
const { buildCard } = require("./card.cjs");
const { loadConfig } = require("./config.cjs");
const { controlToken, createControlServer } = require("./control-server.cjs");
const { createDemoMatch } = require("./demo-source.cjs");
const { createDirector } = require("./director.cjs");
const { createEncoder } = require("./encoder.cjs");
const { createFrameAssembler, createFramePool } = require("./frame-assembler.cjs");
const { createFramePump } = require("./frame-pump.cjs");
const { createHoldLog } = require("./hold-log.cjs");
const { createLaravelClient } = require("./laravel-client.cjs");
const { createLog } = require("./log.cjs");
const { createNotify } = require("./notify.cjs");
const { createRelay } = require("./rtmps-relay.cjs");
const { createSessionControl } = require("./session-control.cjs");
const { createStageRig } = require("./stage-rig.cjs");
const { createStateServer } = require("./state-server.cjs");

const LOOPBACK = "127.0.0.1";
const POOL_FRAMES = 5;
const STEP_MS = 50;
const SHUTDOWN_MS = 8000;
const LEFTOVER = /^(encoder-.*\.ffpreset|preview\.jpg.*|profile-\d+|xauthority)$/;

function prepareRuntime(directory) {
  fs.mkdirSync(path.join(directory, "home"), { recursive: true, mode: 0o700 });
  fs.chmodSync(directory, 0o700);
  fs.readdirSync(directory)
    .filter((name) => LEFTOVER.test(name))
    .forEach((name) => fs.rmSync(path.join(directory, name), { recursive: true, force: true }));
}

function listen(server, port) {
  return new Promise((resolve, reject) => {
    server.once("error", reject);
    server.listen(port, LOOPBACK, () => resolve(server.address().port));
  });
}

function outputFile(target, attempt) {
  return target.kind === "file" && attempt > 1 ? { ...target, path: target.path + "." + attempt } : target;
}

async function startSupervisor(options) {
  const config = loadConfig(options.env);
  const now = () => Date.now();
  const mono = () => performance.now();
  const spawn = options.spawn || childProcess.spawn;
  const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
  const log = createLog({ now, write: options.write || ((line) => process.stdout.write(line)) });
  const previewFile = path.join(config.runtimeDir, "preview.jpg");
  const notify = createNotify({ spawn, mono, socket: options.env.NOTIFY_SOCKET });
  log.hide(config.secret);
  log.hide(controlToken(config.secret));
  prepareRuntime(config.runtimeDir);

  const card = await buildCard({ spawn, source: options.cardFile || path.join(__dirname, "card.png") }).catch((error) => {
    log.event("card_failed", { reason: error.message });
    return null;
  });
  const control = createSessionControl({ now, mono });
  const pool = createFramePool(POOL_FRAMES);
  let broadcast = null;
  const pump = createFramePump({
    pool,
    card,
    now,
    mono,
    view: () => broadcast.view(),
    onHold: createHoldLog({ log, mono }),
    onWritten: (record) => broadcast.noteWritten(record),
  });
  const assembler = createFrameAssembler({ pool, onFrame: pump.accept });
  const stage = createStateServer({
    stageDir: options.stageDir || path.join(__dirname, "stage"),
    state: () => broadcast.stageState(),
  });
  const commands = createControlServer({
    secret: config.secret,
    control: (command) => broadcast.control(command),
    health: () => broadcast.health(),
    preview: () => (broadcast.encoder() ? fs.promises.readFile(previewFile).catch(() => null) : null),
  });
  const rig = createStageRig({
    config,
    fs,
    spawn,
    mono,
    log,
    assembler,
    freshAt: pump.freshAt,
    missing: pump.missing,
    onCaptureLost: pump.drop,
  });
  broadcast = createBroadcast({
    client: createLaravelClient({ appUrl: config.appUrl, secret: config.secret }),
    config,
    control,
    director: createDirector({ mono, createMatch: createDemoMatch }),
    hasCard: card !== null,
    log,
    mono,
    now,
    pump,
    rig,
    wait,
    forgetPreview: () => fs.rmSync(previewFile, { force: true }),
    startEncoder: ({ target, key, ticket, onLive, onExit }) =>
      createEncoder({
        target: outputFile(target, ticket.attempt),
        key,
        token: crypto.randomBytes(8).toString("hex"),
        runtimeDir: config.runtimeDir,
        ca: options.ca,
        createRelay,
        fs,
        log,
        mono,
        onExit,
        onLive,
        spawn,
      }),
  });

  await listen(stage, config.stagePort);
  await listen(commands, config.controlPort);
  notify.ready();
  log.event("started", { card: card !== null });

  let stopped = false;
  const stepper = setInterval(() => {
    broadcast.step();
    notify.beat();
  }, STEP_MS);
  const beat = () => {
    if (stopped) return;
    pump.step();
    setTimeout(beat, pump.untilNext());
  };
  beat();

  function kill() {
    if (broadcast.encoder()) broadcast.encoder().kill("shutdown");
    rig.kill();
  }

  return {
    kill,
    log,
    pids: () => ({ ...rig.pids(), encoder: broadcast.encoder() ? broadcast.encoder().pid() : null }),
    async stop() {
      if (stopped) return;
      stopped = true;
      clearInterval(stepper);
      notify.stopping();
      const deadline = mono() + SHUTDOWN_MS;
      while (!broadcast.idle() && mono() < deadline) {
        broadcast.shutdown();
        await wait(STEP_MS);
      }
      kill();
      stage.close();
      commands.close();
      stage.closeAllConnections();
      commands.closeAllConnections();
      log.event("stopped", {});
    },
  };
}

module.exports = { startSupervisor };
