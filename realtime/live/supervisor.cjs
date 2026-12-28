"use strict";

const childProcess = require("node:child_process");
const crypto = require("node:crypto");
const fs = require("node:fs");
const path = require("node:path");
const { performance } = require("node:perf_hooks");
const { createBroadcast } = require("./broadcast.cjs");
const { buildCard, buildWaiting } = require("./card.cjs");
const { loadConfig } = require("./config.cjs");
const { createControlServer } = require("./control-server.cjs");
const { createDemoMatch } = require("./demo-source.cjs");
const { createDirector } = require("./director.cjs");
const { createEncoder } = require("./encoder.cjs");
const { createFrameAssembler, createFramePool } = require("./frame-assembler.cjs");
const { createFramePump } = require("./frame-pump.cjs");
const { createHoldLog } = require("./hold-log.cjs");
const { createGameClient } = require("./game-client.cjs");
const { LOCALES, createLaravelClient } = require("./laravel-client.cjs");
const { createLog } = require("./log.cjs");
const { createNotify } = require("./notify.cjs");
const { createPreview } = require("./preview.cjs");
const { createRelay } = require("./rtmps-relay.cjs");
const { createRoomRig } = require("./room-rig.cjs");
const { createSessionControl } = require("./session-control.cjs");
const { createSoundQueue } = require("./sound-queue.cjs");
const { createShowPlayer } = require("./show-player.cjs");
const { loadShow } = require("./show/index.cjs");
const { createStageRig } = require("./stage-rig.cjs");
const { createStateServer } = require("./state-server.cjs");
const { createTape, loadEffects, loadTrack } = require("./tape.cjs");

const LOOPBACK = "127.0.0.1";
const POOL_FRAMES = 6;
const STEP_MS = 50;
const SHUTDOWN_MS = 8000;
const TOOL_DIRECTORIES = ["/usr/local/bin", "/usr/bin", "/bin"];
const SOUND_TOOLS = ["pulseaudio", "parec"];
const LEFTOVER = /^(encoder-.*\.ffpreset|preview\.jpg.*|profile-\d+|pulse|xauthority)$/;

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

function hasTool(name) {
  return TOOL_DIRECTORIES.some((directory) => {
    try {
      fs.accessSync(path.join(directory, name), fs.constants.X_OK);
      return true;
    } catch (_) {
      return false;
    }
  });
}

function readScript(directory, name) {
  const file = path.join(directory, name);
  return fs.existsSync(file) ? fs.readFileSync(file, "utf8") : "";
}

function openShow({ directory, stageDir, log }) {
  try {
    if (!fs.existsSync(path.join(stageDir, "show", "index.html"))) throw new Error("the show has no page");
    const show = loadShow(directory);
    if (!show.locales().length) throw new Error("the show has no questions");
    return show;
  } catch (error) {
    log.event("show_unavailable", { reason: error.message });
    return null;
  }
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
  prepareRuntime(config.runtimeDir);

  const card = await buildCard({ spawn, source: options.cardFile || path.join(__dirname, "card.png") }).catch((error) => {
    log.event("card_failed", { reason: error.message });
    return null;
  });
  const waiting = await buildWaiting({
    fs,
    directory: options.waitingDir || path.join(__dirname, "waiting"),
    locales: LOCALES,
    log,
    spawn,
  });
  const track = await loadTrack({ spawn, source: options.soundFile || path.join(__dirname, "sound", "audio.mp3") }).catch((error) => {
    log.event("tape_failed", { reason: error.message });
    return null;
  });
  const stageDir = options.stageDir || path.join(__dirname, "stage");
  const show = openShow({ directory: options.showDir, stageDir, log });
  const showLocales = show ? show.locales() : [];
  let clips = {};
  if (show) {
    loadEffects({ spawn, directory: options.effectsDir || path.join(__dirname, "sound"), log }).then((loaded) => (clips = loaded));
  }
  const sound = createSoundQueue({ mono });
  const counter = { generation: 0 };
  const game = createGameClient({ now, port: config.gamePort, secret: config.secret });
  const preview = createPreview({ file: previewFile, fs, log, mono, spawn });
  const control = createSessionControl({ now, mono, offersShow: (locale) => showLocales.includes(locale) });
  const pool = createFramePool(POOL_FRAMES);
  let broadcast = null;
  const pump = createFramePump({
    pool,
    card,
    waiting,
    sound,
    tape: createTape({ track }),
    now,
    mono,
    view: () => broadcast.view(),
    effectsAt: (tick) => broadcast.effectsAt(tick).flatMap((name) => clips[name] || []),
    onHold: createHoldLog({ log, mono }),
    onWritten: (record) => {
      broadcast.noteWritten(record);
      preview.take(record.bytes);
    },
  });
  const assembler = createFrameAssembler({ pool, onFrame: pump.accept });
  const stage = createStateServer({
    stageDir,
    state: () => broadcast.stageState(),
  });
  const commands = createControlServer({
    now,
    secret: config.secret,
    state: async () => ({ sound: SOUND_TOOLS.every(hasTool), game: await game.answers(), sound_switches: true, show: showLocales }),
    control: (command) => broadcast.control(command),
    health: () => broadcast.health(),
    preview: () => (broadcast.encoder() ? fs.promises.readFile(previewFile).catch(() => null) : null),
  });
  const shared = { config, fs, spawn, mono, log, assembler, counter, onCaptureLost: pump.drop };
  const rig = createStageRig({
    ...shared,
    freshAt: pump.freshAt,
    missing: pump.missing,
  });
  const room = createRoomRig({
    ...shared,
    game,
    sound,
    holding: pump.holding,
    scripts: {
      frameCode: readScript(path.join(__dirname, "stage"), "frame-code.js"),
      roomStrip: readScript(options.scriptDir || path.join(__dirname, "stage"), "room-strip.js"),
    },
    strip: pump.strip,
  });
  broadcast = createBroadcast({
    client: createLaravelClient({ appUrl: config.appUrl, secret: config.secret }),
    config,
    control,
    director: createDirector({ mono, createMatch: createDemoMatch }),
    player: show ? createShowPlayer({ show, now, log }) : null,
    hasCard: card !== null,
    log,
    mono,
    now,
    pump,
    rig,
    room,
    launches: () => counter.generation,
    wait,
    forgetPreview: preview.forget,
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
    setTimeout(() => setImmediate(beat), pump.untilNext());
  };
  beat();

  function kill() {
    if (broadcast.encoder()) broadcast.encoder().kill("shutdown");
    rig.kill();
    room.kill();
    preview.forget();
  }

  return {
    kill,
    log,
    pids: () => ({ ...(room.idle() ? rig.pids() : room.pids()), encoder: broadcast.encoder() ? broadcast.encoder().pid() : null }),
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
