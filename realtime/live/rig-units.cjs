"use strict";

const crypto = require("node:crypto");
const path = require("node:path");
const { captureArgs, childEnv, signalGroup, xauthority, xvfbArgs } = require("./processes.cjs");

const RETRY_DELAYS_MS = [1000, 2000, 4000, 8000, 15000];
const STEADY_MS = 60000;
const KILL_MS = 2000;
const CAPTURE_SILENT_MS = 5000;
const MAX_DISPLAY_ANSWER = 16;

function retryDelay(failures) {
  return RETRY_DELAYS_MS[Math.min(failures, RETRY_DELAYS_MS.length) - 1];
}

function createRigUnits(options) {
  const { config, fs, spawn, mono, log, assembler, isWanted, onCaptureLost, onDisplayLost } = options;
  const kill = options.signal || signalGroup;
  const units = {};
  let displayReady = false;
  let capturedAt = null;

  function add(name, launch, onDown = () => {}) {
    const unit = { child: null, upAt: 0, retryAt: 0, failures: 0, stopping: false };
    unit.ensure = () => {
      if (unit.child || mono() < unit.retryAt) return;
      unit.upAt = mono();
      unit.stopping = false;
      const child = launch();
      unit.child = child;
      let gone = false;
      const down = () => {
        if (gone) return;
        gone = true;
        unit.child = null;
        const steady = mono() - unit.upAt >= STEADY_MS;
        unit.failures = steady ? 1 : unit.failures + 1;
        unit.retryAt = mono() + retryDelay(unit.failures);
        if (isWanted()) log.event("process_down", { name });
        onDown();
      };
      child.on("error", down);
      child.on("exit", down);
    };
    unit.stop = (signal) => {
      if (!unit.child) return;
      const child = unit.child;
      if (signal === "SIGKILL") {
        kill(child, signal);
        return;
      }
      if (unit.stopping) return;
      unit.stopping = true;
      kill(child, signal);
      setTimeout(() => kill(child, "SIGKILL"), KILL_MS).unref();
    };
    unit.forgive = () => {
      unit.failures = 0;
      unit.retryAt = 0;
    };
    units[name] = unit;
    return unit;
  }

  function xEnv(extra) {
    return childEnv({
      DISPLAY: config.display,
      XAUTHORITY: path.join(config.runtimeDir, "xauthority"),
      HOME: path.join(config.runtimeDir, "home"),
      ...extra,
    });
  }

  function silentSince(moment, start, limit) {
    return mono() - Math.max(moment === null ? start : moment, start) >= limit;
  }

  add(
    "display",
    () => {
      const authFile = path.join(config.runtimeDir, "xauthority");
      fs.rmSync(authFile, { force: true });
      fs.writeFileSync(authFile, xauthority(config.display, crypto.randomBytes(16)), { mode: 0o600, flag: "wx" });
      const child = spawn("Xvfb", xvfbArgs({ display: config.display, authFile }), {
        env: childEnv(),
        stdio: ["ignore", "ignore", "ignore", "pipe"],
        detached: true,
      });
      let answer = "";
      child.stdio[3].on("data", (chunk) => {
        if (displayReady) return;
        answer += chunk;
        if (answer === config.display.slice(1) + "\n") displayReady = true;
        else if (answer.includes("\n") || answer.length > MAX_DISPLAY_ANSWER) kill(child, "SIGKILL");
      });
      return child;
    },
    () => {
      displayReady = false;
      onDisplayLost();
    },
  );

  add(
    "capture",
    () => {
      assembler.reset();
      capturedAt = mono();
      const child = spawn("ffmpeg", captureArgs({ display: config.display }), {
        env: xEnv(),
        stdio: ["ignore", "pipe", "ignore"],
        detached: true,
      });
      child.stdout.on("data", (chunk) => {
        if (units.capture.child !== child) return;
        capturedAt = mono();
        assembler.push(chunk);
      });
      return child;
    },
    onCaptureLost,
  );

  function profile(number) {
    const directory = path.join(config.runtimeDir, "profile-" + number);
    fs.rmSync(directory, { recursive: true, force: true });
    fs.mkdirSync(directory, { recursive: true, mode: 0o700 });
    return { directory, forget: () => fs.rm(directory, { recursive: true, force: true, maxRetries: 5 }, () => {}) };
  }

  return {
    units,
    add,
    profile,
    xEnv,
    silentSince,
    displayReady: () => displayReady,
    checkCapture() {
      if (units.capture.child && silentSince(capturedAt, units.capture.upAt, CAPTURE_SILENT_MS)) units.capture.stop("SIGKILL");
    },
    forgive: () => Object.values(units).forEach((unit) => unit.forgive()),
    killAll: () => Object.values(units).forEach((unit) => unit.stop("SIGKILL")),
    idle: () => Object.values(units).every((unit) => !unit.child),
    pids: () => Object.fromEntries(Object.entries(units).map(([name, unit]) => [name, unit.child ? unit.child.pid : null])),
  };
}

module.exports = { CAPTURE_SILENT_MS, RETRY_DELAYS_MS, STEADY_MS, retryDelay, createRigUnits };
