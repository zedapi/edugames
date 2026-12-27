"use strict";

const HOLD_LOG_MS = 60000;

function createHoldLog(options) {
  const { log, mono } = options;
  let announced = null;
  let announcedAt = null;
  let skipped = 0;

  return (hold) => {
    const heldMs = Math.round(mono() - hold.at);
    if (hold.outcome) {
      if (announced !== hold) {
        skipped += 1;
        return;
      }
      const { cause, outcome, restarts, relaunches } = hold;
      log.event("hold_ended", { cause, outcome, held_ms: heldMs, restarts, relaunches });
      return;
    }
    if (announced === hold || (announcedAt !== null && mono() - announcedAt < HOLD_LOG_MS)) return;
    log.event("hold_started", { cause: hold.cause, held_ms: heldMs, skipped });
    announced = hold;
    announcedAt = mono();
    skipped = 0;
  };
}

module.exports = { HOLD_LOG_MS, createHoldLog };
