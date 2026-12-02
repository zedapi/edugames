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

// Deals the full bank to each side, shuffled independently: the two queues hold
// the same questions in different orders.
function splitQuestionQueues(questionBank, shuffle) {
  var bank = Array.isArray(questionBank) ? questionBank : [];
  var run = typeof shuffle === "function" ? shuffle : defaultShuffle;

  var hostQueue = bank.slice();
  var guestQueue = bank.slice();

  run(hostQueue);
  run(guestQueue);

  return {
    hostQueue: hostQueue,
    guestQueue: guestQueue,
  };
}

module.exports = {
  splitQuestionQueues,
};
