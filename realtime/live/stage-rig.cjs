"use strict";

const { chromiumArgs } = require("./processes.cjs");
const { CAPTURE_SILENT_MS, RETRY_DELAYS_MS, createRigUnits } = require("./rig-units.cjs");

const PAGE_SILENT_MS = 15000;

function createStageRig(options) {
  const { config, spawn, freshAt, missing } = options;
  const counter = options.counter || { generation: 0 };
  let wanted = false;
  let page = "/";
  const rig = createRigUnits({
    ...options,
    isWanted: () => wanted,
    onDisplayLost() {
      units.browser.stop("SIGKILL");
      units.capture.stop("SIGKILL");
    },
  });
  const { units } = rig;

  rig.add("browser", () => {
    counter.generation += 1;
    const profile = rig.profile(counter.generation);
    const child = spawn(
      config.chromiumPath,
      chromiumArgs({ stagePort: config.stagePort, page, profileDir: profile.directory, noSandbox: config.noSandbox }),
      { env: rig.xEnv(), stdio: "ignore", detached: true },
    );
    child.on("exit", profile.forget);
    return child;
  });

  function pictureMissing() {
    const gap = missing();
    return gap !== null && gap.until - Math.max(gap.since, units.browser.upAt) >= PAGE_SILENT_MS;
  }

  return {
    want(value, wantedPage = "/") {
      if (value && !wanted) rig.forgive();
      wanted = value;
      if (!value || page === wantedPage) return;
      page = wantedPage;
      if (!units.browser.child) return;
      counter.generation += 1;
      units.browser.stop("SIGTERM");
    },
    step() {
      if (!wanted) {
        units.capture.stop("SIGTERM");
        units.browser.stop("SIGTERM");
        if (!units.capture.child && !units.browser.child) units.display.stop("SIGTERM");
        return;
      }
      units.display.ensure();
      if (!rig.displayReady()) return;
      units.browser.ensure();
      units.capture.ensure();
      const pageSilent = rig.silentSince(freshAt(), units.browser.upAt, PAGE_SILENT_MS);
      if (units.browser.child && (pageSilent || pictureMissing())) units.browser.stop("SIGKILL");
      rig.checkCapture();
    },
    kill() {
      wanted = false;
      rig.killAll();
    },
    idle: rig.idle,
    generation: () => counter.generation,
    pids: rig.pids,
  };
}

module.exports = { PAGE_SILENT_MS, CAPTURE_SILENT_MS, RETRY_DELAYS_MS, createStageRig };
