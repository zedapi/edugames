"use strict";

const { TIMING } = require("./protocol.cjs");
const { blockedEither, pickWhite } = require("./matchmaker.cjs");

function status(arena, now) {
  if (arena.cancelled) return "cancelled";
  if (now < arena.startsAt) return "upcoming";
  if (now < arena.endsAt) return "running";
  return "finished";
}

function canJoin(arena, now) {
  if (arena.cancelled || now >= arena.endsAt) return false;
  return now >= arena.startsAt - TIMING.arenaJoinLeadMs;
}

function canPair(arena, now) {
  if (status(arena, now) !== "running") return false;
  return arena.endsAt - now > TIMING.arenaNoPairLastMs;
}

function distance(a, b) {
  if (a.played === 0 && b.played === 0) return Math.abs(a.rating - b.rating);
  const rankA = a.rank === null ? Infinity : a.rank;
  const rankB = b.rank === null ? Infinity : b.rank;
  const byRank = rankA === Infinity && rankB === Infinity ? 0 : Math.abs(rankA - rankB);
  return byRank * 100000 + Math.abs(a.rating - b.rating);
}

function allowed(a, b) {
  return a.uid !== b.uid && !blockedEither(a, b);
}

function pairArena(arena, members, now, random) {
  if (!canPair(arena, now)) return [];
  const free = members
    .filter((member) => member.free)
    .sort((x, y) => x.waitingSince - y.waitingSince || x.uid - y.uid);
  const taken = new Set();
  const pairs = [];

  const lastOk = (a, b) =>
    now - a.waitingSince >= TIMING.arenaLastOpponentWaitMs && now - b.waitingSince >= TIMING.arenaLastOpponentWaitMs;
  const isLast = (a, b) => a.lastOpponentUid === b.uid || b.lastOpponentUid === a.uid;

  for (const member of free) {
    if (taken.has(member.uid)) continue;
    const candidates = free.filter((other) => !taken.has(other.uid) && allowed(member, other));
    const fresh = candidates.filter((other) => !isLast(member, other));
    let chosen = null;
    if (fresh.length > 0) {
      chosen = nearest(member, fresh);
    } else {
      const repeats = candidates.filter(
        (other) =>
          lastOk(member, other) &&
          !free.some((third) => third.uid !== other.uid && !taken.has(third.uid) && allowed(other, third) && !isLast(other, third)),
      );
      if (repeats.length > 0) chosen = nearest(member, repeats);
    }
    if (!chosen) continue;
    taken.add(member.uid);
    taken.add(chosen.uid);
    const white = pickWhite(member, chosen, random);
    pairs.push({ white, black: white === member ? chosen : member });
  }

  return pairs;
}

function nearest(member, list) {
  return list.slice().sort((x, y) => distance(member, x) - distance(member, y) || x.waitingSince - y.waitingSince)[0];
}

module.exports = { status, canJoin, canPair, pairArena, distance };
