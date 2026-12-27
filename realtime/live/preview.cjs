"use strict";

const { FRAME_BYTES } = require("./frame-code.cjs");
const { childEnv, previewArgs, signalGroup } = require("./processes.cjs");

const PREVIEW_MS = 2000;
const PREVIEW_LIMIT_MS = 5000;

function createPreview(options) {
  const { file, fs, log, mono, spawn } = options;
  const signal = options.signal || signalGroup;
  const picture = Buffer.alloc(FRAME_BYTES);
  let child = null;
  let dueAt = 0;
  let unwanted = false;
  let failing = false;

  function forgetFile() {
    fs.rmSync(file, { force: true });
  }

  function launch() {
    const mine = spawn("ffmpeg", previewArgs(file), {
      env: childEnv(),
      stdio: ["pipe", "ignore", "ignore"],
      detached: true,
    });
    child = mine;
    unwanted = false;
    const limit = setTimeout(() => signal(mine, "SIGKILL"), PREVIEW_LIMIT_MS);
    limit.unref();
    const down = (code) => {
      if (child !== mine) return;
      child = null;
      clearTimeout(limit);
      if (unwanted) {
        forgetFile();
        return;
      }
      if (code !== 0 && !failing) log.event("preview_failed", {});
      failing = code !== 0;
    };
    mine.on("error", down);
    mine.on("exit", down);
    mine.stdin.on("error", () => {});
    mine.stdin.end(picture);
  }

  return {
    take(bytes) {
      if (child || mono() < dueAt) return;
      dueAt = mono() + PREVIEW_MS;
      bytes.copy(picture);
      try {
        launch();
      } catch (_) {
        if (!failing) log.event("preview_failed", {});
        failing = true;
      }
    },
    forget() {
      dueAt = 0;
      unwanted = true;
      if (child) signal(child, "SIGKILL");
      forgetFile();
    },
  };
}

module.exports = { PREVIEW_MS, PREVIEW_LIMIT_MS, createPreview };
