"use strict";

const { LIMITS } = require("./protocol.cjs");

function windowSize(waitedMs) {
  if (waitedMs >= LIMITS.queueWindowOpenMs) return null;
  return LIMITS.queueWindowStart + LIMITS.queueWindowStep * Math.floor(waitedMs / LIMITS.queueWindowStepMs);
}

function windowFor(entry, now) {
  const size = windowSize(Math.max(0, now - entry.joinedAt));
  if (size === null) return null;
  return { min: entry.rating - size, max: entry.rating + size };
}

function blockedEither(a, b) {
  return a.blocked.has(b.pid) || b.blocked.has(a.pid);
}

function allowedGap(a, b, now) {
  const wa = windowSize(Math.max(0, now - a.joinedAt));
  const wb = windowSize(Math.max(0, now - b.joinedAt));
  if (wa === null || wb === null) return true;
  return Math.abs(a.rating - b.rating) <= Math.max(wa, wb);
}

function eligible(a, b, now) {
  return a.uid !== b.uid && !blockedEither(a, b) && allowedGap(a, b, now);
}

function isLast(a, b) {
  return a.lastOpponentUid === b.uid || b.lastOpponentUid === a.uid;
}

function pickWhite(a, b, random) {
  const wa = a.lastWhiteAt || 0;
  const wb = b.lastWhiteAt || 0;
  if (wa < wb) return a;
  if (wb < wa) return b;
  return random() < 0.5 ? a : b;
}

function pairQueue(entries, now, random) {
  const pool = entries.slice().sort((x, y) => x.joinedAt - y.joinedAt || x.uid - y.uid);
  const taken = new Set();
  const pairs = [];

  for (const entry of pool) {
    if (taken.has(entry.uid)) continue;
    const candidates = pool.filter((other) => !taken.has(other.uid) && eligible(entry, other, now));
    const fresh = candidates.filter((other) => !isLast(entry, other));
    let chosen = null;

    if (fresh.length > 0) {
      chosen = closest(entry, fresh);
    } else if (candidates.length > 0) {
      const mutual = candidates.filter((other) => {
        const otherFresh = pool.some(
          (third) => third.uid !== other.uid && !taken.has(third.uid) && eligible(other, third, now) && !isLast(other, third),
        );
        return !otherFresh;
      });
      if (mutual.length > 0) chosen = closest(entry, mutual);
    }

    if (!chosen) continue;
    taken.add(entry.uid);
    taken.add(chosen.uid);
    const white = pickWhite(entry, chosen, random);
    pairs.push({ white, black: white === entry ? chosen : entry });
  }

  return pairs;
}

function closest(entry, list) {
  return list.slice().sort((x, y) => Math.abs(x.rating - entry.rating) - Math.abs(y.rating - entry.rating) || x.joinedAt - y.joinedAt)[0];
}

module.exports = { windowSize, windowFor, eligible, pairQueue, blockedEither, pickWhite };
