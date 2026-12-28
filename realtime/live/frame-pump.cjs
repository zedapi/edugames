"use strict";

const { coverStrip, decodeFrame, eraseStrip } = require("./frame-code.cjs");

const { FRAME_BYTES: SOUND_BYTES } = require("./sound-queue.cjs");

const FPS = 30;
const MAX_AGE_MS = 750;
const MAX_OWED = 15;
const MAX_BURST = 4;
const BUSY_WAIT_MS = 5;
const CARD_HOLD_MS = 1000;
const END_SCENE = 4;
const ROOM_AGE_MS = 1000;
const ROOM_DELAY_FRAMES = 2;
const ROOM_SCENES = [1, 2];
const SILENT = { take: () => Buffer.alloc(SOUND_BYTES), skip() {}, fresh: () => false };
const NO_TAPE = { mix() {}, heard: () => null };

function isFresh(code, now, limit = MAX_AGE_MS) {
  return (((now % 2 ** 32) - code.tick) >>> 0) < limit;
}

function isAlive(code, view, now) {
  if (view.source === "room") {
    const mine = view.generation !== null && view.room.mark !== null && code.revision === (view.room.choice & 0xffff);
    return mine && code.generation === (view.generation & 0xffff) && isFresh(code, now, ROOM_AGE_MS);
  }
  return code.generation === (view.generation & 0xffff) && isFresh(code, now);
}

function pictureOf(view) {
  return view.pictureRevision ?? view.revision;
}

function mayShow(code, view, now) {
  if (view.source === "room") return view.mode === "room" && ROOM_SCENES.includes(code.scene) && isAlive(code, view, now);
  if (view.mode === "end" ? code.scene !== END_SCENE : view.mode !== "game") return false;
  if (code.revision !== (pictureOf(view) & 0xffff)) return false;
  return isAlive(code, view, now);
}

function createFramePump(options) {
  const { pool, card, now, mono, view } = options;
  const onWritten = options.onWritten || (() => {});
  const sound = options.sound || SILENT;
  const tape = options.tape || NO_TAPE;
  const waiting = options.waiting || {};
  const onHold = options.onHold || (() => {});
  const effectsAt = options.effectsAt || (() => []);
  let held = null;
  let following = [];
  let output = null;
  let startedAt = 0;
  let accounted = 0;
  let dropped = 0;
  let busy = false;
  let burst = 0;
  let shown = "card";
  let writtenRevision = null;
  let heard = null;
  let freshAt = null;
  let scene = null;
  let waiters = [];
  let gameOrder = null;
  let seenOrder = null;
  let hold = null;
  let steady = null;
  let unreadable = false;
  let missing = null;

  function drop() {
    if (held) pool.release(held.slot);
    following.forEach(({ slot }) => pool.release(slot));
    held = null;
    following = [];
    unreadable = false;
  }

  function accept(slot) {
    const code = decodeFrame(slot.bytes);
    const state = view();
    if (!code || state.source !== "room") drop();
    if (!code) {
      unreadable = true;
      pool.release(slot);
      return;
    }
    if (state.source === "room") {
      coverStrip(slot.bytes);
      following.push({ slot, code });
      if (following.length > ROOM_DELAY_FRAMES) {
        if (held) pool.release(held.slot);
        held = following.shift();
      }
      unreadable = false;
    } else {
      eraseStrip(slot.bytes);
      held = { slot, code };
    }
    if (!isAlive(code, state, now())) return;
    freshAt = mono();
    scene = code.scene;
  }

  function lossCause() {
    if (!held) return unreadable ? "invalid" : "no_frame";
    return isFresh(held.code, now()) ? "invalid" : "stale";
  }

  function isGood(state) {
    if (!held || !isAlive(held.code, state, now())) return false;
    return state.source !== "room" || held.code.scene === 0 || sound.fresh();
  }

  function launches(state) {
    return state.launches ?? state.generation;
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
    const inRoom = state.source === "room";
    const good = isGood(state);
    if (hold && inRoom && hold.choice !== state.room.choice) endHold("replaced");
    if (gameOrder === order && !allowed && !(inRoom && good)) {
      hold = { at: mono(), cause: lossCause(), generation: launches(state), relaunches: 0, restarts: 0, outcome: null };
      if (inRoom) hold.choice = state.room.choice;
      onHold(hold);
      return true;
    }
    if (!hold) return false;
    hold.relaunches = launches(state) - hold.generation;
    if (!allowed && ((seenOrder === order && !inRoom) || !good)) {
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
    const inRoom = state.source === "room";
    const order = state.mode + ":" + (inRoom ? state.room.choice : pictureOf(state));
    const allowed = held !== null && mayShow(held.code, state, now()) && (!inRoom || sound.fresh());
    const kept = keepsCard(state, order, allowed);
    if (allowed) seenOrder = order;
    gameOrder = allowed && !kept ? order : null;
    if (gameOrder || state.mode !== "game") missing = null;
    else missing = { since: missing ? missing.since : mono(), until: mono() };
    if (gameOrder) {
      const end = !inRoom && held.code.scene === END_SCENE;
      const inShow = state.source === "show";
      const voice = { audible: inRoom, music: inShow ? state.sound : null, heard: (inRoom && state.heard) || null };
      const page = { ...voice, tick: inShow && !end ? held.code.tick : null };
      return { ...page, shown: "game", revision: state.revision, end, slot: held.slot, bytes: held.slot.bytes };
    }
    const plain = { revision: state.revision, end: false, audible: false, music: null, heard: null, tick: null, slot: null };
    if (state.mode === "room") {
      return { ...plain, shown: "waiting", music: state.resting ? state.sound : null, bytes: waiting[state.locale] || card };
    }
    return { ...plain, shown: "card", bytes: card };
  }

  function settleWaiters(record) {
    const pending = waiters;
    waiters = [];
    pending.forEach((waiter) => {
      if (record.sequence < waiter.after || (waiter.shown && waiter.shown !== record.shown)) waiters.push(waiter);
      else waiter.resolve({ shown: record.shown, revision: record.revision, at: record.at, sound: record.sound });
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
    const voice = sound.take(choice.audible, Math.max(0, owed()));
    tape.mix(voice, choice.music, choice.shown === "card", choice.tick === null ? [] : effectsAt(choice.tick));
    const audible = choice.music ? tape.heard() : choice.heard;
    const done = (error) => {
      if (choice.slot) pool.release(choice.slot);
      if (output !== target) return;
      busy = false;
      if (error) return;
      shown = choice.shown;
      writtenRevision = choice.revision;
      heard = audible;
      const record = { shown, sound: heard, revision: choice.revision, end: choice.end, at: now(), sequence, bytes: choice.bytes };
      settleWaiters(record);
      onWritten(record);
      advance();
    };
    target.write(choice.bytes, done, voice);
  }

  function advance() {
    if (!output || burst <= 0) return;
    const behind = owed();
    if (behind > MAX_OWED) {
      dropped += behind - MAX_OWED;
      accounted += behind - MAX_OWED;
      sound.skip(behind - MAX_OWED);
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
    writtenRevision = null;
    heard = null;
    const pending = waiters;
    waiters = [];
    pending.forEach((waiter) => waiter.resolve({ shown, revision: view().revision, at: now(), sound: null }));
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
      if (!output) return Promise.resolve({ shown: "card", revision: view().revision, at: now(), sound: null });
      return new Promise((resolve) => {
        waiters.push({ after: accounted + 1, shown: wanted || null, resolve });
      });
    },
    shown: () => shown,
    writtenRevision: () => writtenRevision,
    heard: () => heard,
    dropped: () => dropped,
    freshAt: () => freshAt,
    strip: () => ({ freshAt, scene }),
    holding: () => hold !== null,
    missing: () => missing,
  };
}

module.exports = { CARD_HOLD_MS, FPS, MAX_AGE_MS, MAX_BURST, MAX_OWED, mayShow, createFramePump };
