"use strict";

const { controlOf } = require("./protocol.cjs");

function create(control, now) {
  const spec = controlOf(control);
  if (!spec || spec.initial === null) return null;
  return {
    white: spec.initial * 1000,
    black: spec.initial * 1000,
    incrementMs: spec.increment * 1000,
    running: null,
    since: now,
  };
}

function remaining(clock, color, now) {
  if (!clock) return null;
  if (clock.running !== color) return Math.max(0, clock[color]);
  return Math.max(0, clock[color] - Math.max(0, now - clock.since));
}

function settle(clock, now) {
  if (clock.running) {
    clock[clock.running] = remaining(clock, clock.running, now);
  }
  clock.since = now;
}

function start(clock, color, now) {
  if (!clock) return;
  settle(clock, now);
  clock.running = color;
}

function press(clock, color, now, withIncrement) {
  if (!clock) return;
  settle(clock, now);
  if (withIncrement) clock[color] += clock.incrementMs;
  clock.running = color === "white" ? "black" : "white";
}

function pause(clock, now) {
  if (!clock) return null;
  settle(clock, now);
  const was = clock.running;
  clock.running = null;
  return was;
}

function flagged(clock, now) {
  if (!clock || !clock.running) return null;
  return remaining(clock, clock.running, now) <= 0 ? clock.running : null;
}

function snapshot(clock, now) {
  if (!clock) return null;
  return {
    white: Math.round(remaining(clock, "white", now)),
    black: Math.round(remaining(clock, "black", now)),
    running: clock.running,
  };
}

module.exports = { create, remaining, start, press, pause, flagged, snapshot };
