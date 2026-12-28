"use strict";

const { LATE_ANSWER_MS } = require("./rules.cjs");

function endsAtFor(now, leftMs) {
  return leftMs === null ? null : now + leftMs;
}

function leftAt(endsAt, now) {
  return endsAt === null ? null : Math.max(0, endsAt - now);
}

function secondsOf(leftMs) {
  return leftMs === null ? 0 : Math.max(0, Math.ceil(leftMs / 1000));
}

function remainingSec(endsAt, now) {
  return secondsOf(leftAt(endsAt, now));
}

function isInTime(endsAt, now) {
  return endsAt === null || now <= endsAt + LATE_ANSWER_MS;
}

module.exports = { endsAtFor, leftAt, secondsOf, remainingSec, isInTime };
