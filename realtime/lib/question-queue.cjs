"use strict";

// Question dealing for the online tug-of-war match. Extracted from the
// authoritative realtime server so the shared-bank contract can be unit-tested
// (mirrors the winner.cjs / spectator-mask.cjs / bot.cjs pattern; the server
// itself opens a DB pool and listens on require, so it cannot be imported by a
// test).
//
// SHARED-BANK CONTRACT (product decision)
// Both sides play the SAME question bank: every question of the bank appears on
// both panels, only the order differs (each queue is shuffled independently).
// No question is repeated and none is recycled — a side walks its queue once and
// is exhausted at the end of it, which is what ends the match with
// reason="questions" when BOTH sides are exhausted.
//
// ANSWER SECRECY
// Because the bank is shared, a spectator can see a question the watcher may
// still face. Answer secrecy is therefore enforced by the live spectator mask in
// lib/spectator-mask.cjs (no option indices while the match runs), which is the
// PRIMARY defense — not by keeping the two sides on different questions.

const crypto = require("crypto");
const { REPEAT_DISTANCE } = require("./online-match/rules.cjs");

function defaultShuffle(array) {
  var i;
  for (i = array.length - 1; i > 0; i -= 1) {
    var j = crypto.randomInt(i + 1);
    var t = array[i];
    array[i] = array[j];
    array[j] = t;
  }
  return array;
}

function questionKey(question) {
  return String(question.text) + "\n" + String(question.imageUrl || "");
}

function widestPossible(keys) {
  var counts = new Map();
  keys.forEach(function (key) {
    counts.set(key, (counts.get(key) || 0) + 1);
  });
  var most = Math.max.apply(null, Array.from(counts.values()));
  if (most < 2) return REPEAT_DISTANCE;
  var tied = Array.from(counts.values()).filter(function (count) {
    return count === most;
  }).length;
  return Math.min(REPEAT_DISTANCE, Math.floor((keys.length - tied) / (most - 1)) - 1);
}

function spaceOut(items, keys, history, distance, mostFrequentFirst) {
  var left = items.map(function (item, index) {
    return { item: item, key: keys[index] };
  });
  var counts = new Map();
  keys.forEach(function (key) {
    counts.set(key, (counts.get(key) || 0) + 1);
  });
  var dealt = history.slice();
  var out = [];

  while (left.length) {
    var blocked = new Set(distance > 0 ? dealt.slice(-distance) : []);
    var choice = -1;
    var i;
    for (i = 0; i < left.length; i += 1) {
      if (blocked.has(left[i].key)) continue;
      if (choice < 0 || counts.get(left[i].key) > counts.get(left[choice].key)) choice = i;
      if (!mostFrequentFirst) break;
    }
    if (choice < 0) return null;
    var taken = left.splice(choice, 1)[0];
    counts.set(taken.key, counts.get(taken.key) - 1);
    dealt.push(taken.key);
    out.push(taken.item);
  }

  return out;
}

function arrangeQueue(items, shuffle, recent) {
  var run = typeof shuffle === "function" ? shuffle : defaultShuffle;
  var queue = items.slice();
  run(queue);
  if (!queue.length) return queue;

  var keys = queue.map(questionKey);
  var history = (Array.isArray(recent) ? recent : []).slice(-REPEAT_DISTANCE).map(questionKey);
  var distance;
  for (distance = widestPossible(keys); distance > 0; distance -= 1) {
    var spaced =
      spaceOut(queue, keys, history, distance, false) ||
      spaceOut(queue, keys, history, distance, true);
    if (spaced) return spaced;
  }
  return queue;
}

// Deals the full bank to each side, shuffled independently: the two queues hold
// the same questions in different orders.
function splitQuestionQueues(questionBank, shuffle) {
  var bank = Array.isArray(questionBank) ? questionBank : [];

  return {
    hostQueue: arrangeQueue(bank, shuffle),
    guestQueue: arrangeQueue(bank, shuffle),
  };
}

module.exports = {
  questionKey,
  arrangeQueue,
  splitQuestionQueues,
};
