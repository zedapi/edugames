"use strict";

const { decodeFrame, eraseStrip } = require("./frame-code.cjs");

const FPS = 30;
const MAX_AGE_MS = 750;
const MAX_OWED = 15;
const MAX_BURST = 4;
const BUSY_WAIT_MS = 5;
const CARD_HOLD_MS = 1000;
const END_SCENE = 4;

function isFresh(code, now) {
  return (((now % 2 ** 32) - code.tick) >>> 0) < MAX_AGE_MS;
}

function isAlive(code, view, now) {
  return code.generation === (view.generation & 0xffff) && isFresh(code, now);
}

function mayShow(code, view, now) {
  if (view.mode === "end" ? code.scene !== END_SCENE : view.mode !== "game") return false;
  if (code.revision !== (view.revision & 0xffff)) return false;
  return isAlive(code, view, now);
}

function createFramePump(options) {
  const { pool, card, now, mono, view } = options;
  const onWritten = options.onWritten || (() => {});
  const onHold = options.onHold || (() => {});
  let held = null;
  let output = null;
  let startedAt = 0;
  let accounted = 0;
  let dropped = 0;
  let busy = false;
  let burst = 0;
  let shown = "card";
  let freshAt = null;
  let waiters = [];
  let gameOrder = null;
  let seenOrder = null;
  let hold = null;
  let steady = null;
  let unreadable = false;
  let missing = null;

  function drop() {
    if (held) pool.release(held.slot);
    held = null;
    unreadable = false;
  }

  function accept(slot) {
    drop();
    const code = decodeFrame(slot.bytes);
    if (!code) {
      unreadable = true;
      pool.release(slot);
      return;
    }
    eraseStrip(slot.bytes);
    held = { slot, code };
    if (isAlive(code, view(), now())) freshAt = mono();
  }

  function lossCause() {
    if (!held) return unreadable ? "invalid" : "no_frame";
    return isFresh(held.code, now()) ? "invalid" : "stale";
  }

  function endHold(outcome) {
    if (!hold) return;
    const ended = hold;
    hold = null;
    steady = null;
    ended.outcome = outcome;
    onHold(ended);
  }

  function keepsCard(state, order, allowed) {
    if (gameOrder === order && !allowed) {
      hold = { at: mono(), cause: lossCause(), generation: state.generation, relaunches: 0, restarts: 0, outcome: null };
      onHold(hold);
      return true;
    }
    if (!hold) return false;
    hold.relaunches = state.generation - hold.generation;
    if (!allowed && (seenOrder === order || !held || !isAlive(held.code, state, now()))) {
      if (steady) hold.restarts += 1;
      steady = null;
    } else {
      steady = steady || { since: mono(), frames: 0 };
      if (mono() - steady.since >= CARD_HOLD_MS && steady.frames >= FPS) {
        endHold("recovered");
        return false;
      }
      steady.frames += 1;
    }
    onHold(hold);
    return true;
  }

  function choose() {
    const state = view();
    const order = state.mode + ":" + state.revision;
    const allowed = held !== null && mayShow(held.code, state, now());
    const kept = keepsCard(state, order, allowed);
    if (allowed) seenOrder = order;
    gameOrder = allowed && !kept ? order : null;
    if (gameOrder || state.mode !== "game") missing = null;
    else missing = { since: missing ? missing.since : mono(), until: mono() };
    if (gameOrder) {
      return { shown: "game", end: held.code.scene === END_SCENE, slot: held.slot, bytes: held.slot.bytes };
    }
    return { shown: "card", end: false, slot: null, bytes: card };
  }

  function settleWaiters(record) {
    const pending = waiters;
    waiters = [];
    pending.forEach((waiter) => {
      if (record.sequence < waiter.after || (waiter.shown && waiter.shown !== record.shown)) waiters.push(waiter);
      else waiter.resolve({ shown: record.shown, at: record.at });
    });
  }

  function owed() {
    return Math.floor(((mono() - startedAt) * FPS) / 1000) + 1 - accounted;
  }

  function write() {
    const target = output;
    const choice = choose();
    if (choice.slot) pool.hold(choice.slot);
    accounted += 1;
    burst -= 1;
    const sequence = accounted;
    busy = true;
    target.write(choice.bytes, (error) => {
      if (choice.slot) pool.release(choice.slot);
      if (output !== target) return;
      busy = false;
      if (error) return;
      shown = choice.shown;
      const record = { shown, end: choice.end, at: now(), sequence };
      settleWaiters(record);
      onWritten(record);
      advance();
    });
  }

  function advance() {
    if (!output || burst <= 0) return;
    const behind = owed();
    if (behind > MAX_OWED) {
      dropped += behind - MAX_OWED;
      accounted += behind - MAX_OWED;
    }
    if (behind > 0 && !busy) write();
  }

  function step() {
    burst = MAX_BURST;
    advance();
  }

  function detach() {
    endHold("closed");
    gameOrder = null;
    missing = null;
    output = null;
    busy = false;
    shown = "card";
    const pending = waiters;
    waiters = [];
    pending.forEach((waiter) => waiter.resolve({ shown, at: now() }));
  }

  return {
    accept,
    drop,
    step,
    detach,
    attach(target) {
      detach();
      output = target;
      startedAt = mono();
      accounted = 0;
      dropped = 0;
    },
    untilNext() {
      if (!output) return 1000 / FPS;
      return Math.max(busy ? BUSY_WAIT_MS : 1, startedAt + (accounted * 1000) / FPS - mono());
    },
    settled(wanted) {
      if (!output) return Promise.resolve({ shown: "card", at: now() });
      return new Promise((resolve) => {
        waiters.push({ after: accounted + 1, shown: wanted || null, resolve });
      });
    },
    shown: () => shown,
    dropped: () => dropped,
    freshAt: () => freshAt,
    holding: () => hold !== null,
    missing: () => missing,
  };
}

module.exports = { CARD_HOLD_MS, FPS, MAX_AGE_MS, MAX_BURST, MAX_OWED, mayShow, createFramePump };
