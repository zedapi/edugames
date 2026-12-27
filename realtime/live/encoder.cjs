"use strict";

const path = require("node:path");
const { childEnv, encoderArgs, signalGroup } = require("./processes.cjs");

const STALL_MS = 15000;
const FINISH_MS = 5000;
const IDLE_STATS = { fps: 0, speed: 0, dropped: 0, kbps: 0 };

function createLineReader(onLine) {
  let rest = "";
  return (chunk) => {
    const lines = (rest + chunk).split("\n");
    rest = lines.pop().slice(-4096);
    lines.forEach((line) => onLine(line.trim()));
  };
}

function numberOf(text) {
  const value = Number.parseFloat(text);
  return Number.isFinite(value) ? value : 0;
}

function createEncoder(options) {
  const { target, key, runtimeDir, fs, spawn, mono, log, createRelay, onLive, onExit } = options;
  const signal = options.signal || signalGroup;
  const presetFile = path.join(runtimeDir, "encoder-" + options.token + ".ffpreset");
  let child = null;
  let relay = null;
  let stats = { ...IDLE_STATS };
  let progress = {};
  let frames = 0;
  let movedAt = mono();
  let finishAt = null;
  let reason = null;
  let left = false;
  let exited = false;
  let drain = true;

  function forgetPreset() {
    fs.rmSync(presetFile, { force: true });
  }

  function exit() {
    if (exited) return;
    exited = true;
    forgetPreset();
    if (relay) relay.cut();
    onExit(reason || "encoder_exit");
  }

  function leave() {
    left = true;
    forgetPreset();
    if (finishAt === null || !drain || !relay || relay.closed()) exit();
  }

  function kill(why) {
    reason = reason || why;
    if (child && !left) signal(child, "SIGKILL");
    if (relay) relay.cut();
    if (!child || left) exit();
  }

  function onProgress(line) {
    const at = line.indexOf("=");
    if (at < 1) return;
    progress[line.slice(0, at)] = line.slice(at + 1).trim();
    if (!line.startsWith("progress=")) return;
    const total = numberOf(progress.frame);
    stats = {
      fps: Math.round(numberOf(progress.fps)),
      speed: Math.round(numberOf(progress.speed) * 100) / 100,
      dropped: numberOf(progress.drop_frames),
      kbps: Math.round(numberOf(progress.bitrate)),
    };
    progress = {};
    if (total <= frames) return;
    const first = frames === 0;
    frames = total;
    movedAt = mono();
    if (first) {
      forgetPreset();
      onLive();
    }
  }

  return {
    async start() {
      const wiring = { file: target.path };
      if (target.kind === "relay") {
        relay = createRelay({
          target,
          ca: options.ca,
          onAccepted: forgetPreset,
          onClosed: (why) => {
            if (left) exit();
            else if (why !== "cut" && why !== "encoder_closed") kill(why);
          },
        });
        const port = await relay.listen();
        if (exited || reason) return;
        fs.writeFileSync(presetFile, "rtmp_playpath=" + key + "\n", { mode: 0o600, flag: "wx" });
        Object.assign(wiring, { port, app: target.app, tcUrl: target.tcUrl, presetFile });
      }
      child = spawn("ffmpeg", encoderArgs(wiring), {
        env: childEnv(),
        stdio: ["pipe", "ignore", "pipe", "pipe", "pipe"],
        detached: true,
      });
      child.stdin.on("error", () => {});
      child.stdio[4].on("error", () => {});
      child.stderr.on("data", createLineReader((line) => line && log.event("encoder_message", { line })));
      child.stdio[3].on("data", createLineReader(onProgress));
      child.on("error", () => {
        reason = reason || "encoder_missing";
        exit();
      });
      child.on("exit", leave);
      movedAt = mono();
    },
    write(bytes, done, sound) {
      child.stdio[4].write(sound);
      child.stdin.write(bytes, done);
    },
    step() {
      if (exited) return;
      if (finishAt !== null && mono() - finishAt >= FINISH_MS) kill("finish_timeout");
      else if (mono() - movedAt >= STALL_MS) kill("encoder_stalled");
    },
    finish(wish) {
      drain = drain && wish.drain;
      if (left && !drain) exit();
      if (exited || finishAt !== null) return;
      finishAt = mono();
      if (relay) relay.dropAnswers();
      if (child) {
        child.stdio[4].end();
        child.stdin.end();
      } else kill("finish");
    },
    kill,
    pid: () => (child && !left ? child.pid : null),
    stats: () => stats,
  };
}

module.exports = { IDLE_STATS, STALL_MS, FINISH_MS, createEncoder };
