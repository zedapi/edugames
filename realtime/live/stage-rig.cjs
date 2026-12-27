"use strict";

const crypto = require("node:crypto");
const path = require("node:path");
const { captureArgs, childEnv, chromiumArgs, signalGroup, xauthority, xvfbArgs } = require("./processes.cjs");

const RETRY_DELAYS_MS = [1000, 2000, 4000, 8000, 15000];
const STEADY_MS = 60000;
const PAGE_SILENT_MS = 15000;
const CAPTURE_SILENT_MS = 5000;
const KILL_MS = 2000;
const MAX_DISPLAY_ANSWER = 16;

function createStageRig(options) {
  const { config, fs, spawn, mono, log, assembler, freshAt, missing, onCaptureLost } = options;
  const kill = options.signal || signalGroup;
  const units = {};
  let wanted = false;
  let generation = 0;
  let displayReady = false;
  let capturedAt = null;

  function createUnit(name, launch, onDown) {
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
        unit.retryAt = mono() + RETRY_DELAYS_MS[Math.min(unit.failures, RETRY_DELAYS_MS.length) - 1];
        if (wanted) log.event("process_down", { name });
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
  }

  function xEnv() {
    return childEnv({
      DISPLAY: config.display,
      XAUTHORITY: path.join(config.runtimeDir, "xauthority"),
      HOME: path.join(config.runtimeDir, "home"),
    });
  }

  createUnit(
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
      units.browser.stop("SIGKILL");
      units.capture.stop("SIGKILL");
    },
  );

  createUnit(
    "browser",
    () => {
      generation += 1;
      const profileDir = path.join(config.runtimeDir, "profile-" + generation);
      fs.rmSync(profileDir, { recursive: true, force: true });
      fs.mkdirSync(profileDir, { recursive: true, mode: 0o700 });
      const child = spawn(
        config.chromiumPath,
        chromiumArgs({ stagePort: config.stagePort, profileDir, noSandbox: config.noSandbox }),
        { env: xEnv(), stdio: "ignore", detached: true },
      );
      child.on("exit", () => fs.rm(profileDir, { recursive: true, force: true, maxRetries: 5 }, () => {}));
      return child;
    },
    () => {},
  );

  createUnit(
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

  function silentSince(moment, start, limit) {
    return mono() - Math.max(moment === null ? start : moment, start) >= limit;
  }

  function pictureMissing() {
    const gap = missing();
    return gap !== null && gap.until - Math.max(gap.since, units.browser.upAt) >= PAGE_SILENT_MS;
  }

  return {
    want(value) {
      if (value && !wanted) Object.values(units).forEach((unit) => unit.forgive());
      wanted = value;
    },
    step() {
      if (!wanted) {
        units.capture.stop("SIGTERM");
        units.browser.stop("SIGTERM");
        if (!units.capture.child && !units.browser.child) units.display.stop("SIGTERM");
        return;
      }
      units.display.ensure();
      if (!displayReady) return;
      units.browser.ensure();
      units.capture.ensure();
      const pageSilent = silentSince(freshAt(), units.browser.upAt, PAGE_SILENT_MS);
      if (units.browser.child && (pageSilent || pictureMissing())) units.browser.stop("SIGKILL");
      if (units.capture.child && silentSince(capturedAt, units.capture.upAt, CAPTURE_SILENT_MS)) units.capture.stop("SIGKILL");
    },
    kill() {
      wanted = false;
      Object.values(units).forEach((unit) => unit.stop("SIGKILL"));
    },
    idle: () => Object.values(units).every((unit) => !unit.child),
    generation: () => generation,
    pids: () => Object.fromEntries(Object.entries(units).map(([name, unit]) => [name, unit.child ? unit.child.pid : null])),
  };
}

module.exports = { PAGE_SILENT_MS, CAPTURE_SILENT_MS, RETRY_DELAYS_MS, createStageRig };
