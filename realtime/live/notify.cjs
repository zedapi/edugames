"use strict";

const NOTIFY = "/usr/bin/systemd-notify";
const WATCHDOG_EVERY_MS = 3000;
const MAX_STEP_GAP_MS = 2000;

function createNotify(options) {
  const { spawn, mono, socket } = options;
  let lastStep = null;
  let lastSent = null;

  function send(state) {
    if (!socket) return;
    const child = spawn(NOTIFY, [state], { env: { NOTIFY_SOCKET: socket }, stdio: "ignore" });
    child.on("error", () => {});
  }

  return {
    ready: () => send("READY=1"),
    stopping: () => send("STOPPING=1"),
    beat() {
      const at = mono();
      const steady = lastStep !== null && at - lastStep <= MAX_STEP_GAP_MS;
      lastStep = at;
      if (!steady || (lastSent !== null && at - lastSent < WATCHDOG_EVERY_MS)) return;
      lastSent = at;
      send("WATCHDOG=1");
    },
  };
}

module.exports = { WATCHDOG_EVERY_MS, createNotify };
