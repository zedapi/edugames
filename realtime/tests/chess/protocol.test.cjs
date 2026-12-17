"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const protocol = require("../../lib/chess/protocol.cjs");
const { contract } = require("./support/contract.cjs");

test("controls equal the shared contract", () => {
  assert.deepEqual(protocol.CONTROLS, contract.controls);
});

test("the constant lists equal the shared contract", () => {
  assert.deepEqual(protocol.QUEUE_CONTROLS, contract.queue_controls);
  assert.deepEqual(protocol.ARENA_CONTROLS, contract.arena_controls);
  assert.deepEqual(protocol.MODES, contract.modes);
  assert.deepEqual(protocol.RATED_MODES, contract.rated_modes);
  assert.deepEqual(protocol.RESULTS, contract.results);
  assert.deepEqual(protocol.REASONS, contract.reasons);
  assert.deepEqual(protocol.PHRASES, contract.phrases);
  assert.equal(protocol.ARENA_MIN_DRAW_PLIES, contract.arena_min_draw_plies);
  assert.equal(protocol.MIN_RATED_PLIES, contract.min_rated_plies);
});

test("the rating class follows the 600 second rule", () => {
  assert.equal(protocol.ratingClassOf("5+3"), "blitz");
  assert.equal(protocol.ratingClassOf("10+0"), "rapid");
  assert.equal(protocol.ratingClassOf("3+2"), "blitz");
  assert.equal(protocol.ratingClassOf("15+10"), "rapid");
  assert.equal(protocol.ratingClassOf("none"), null);
  assert.equal(protocol.ratingClassOf("7+7"), null);
  for (const [name, spec] of Object.entries(contract.controls)) {
    assert.equal(protocol.ratingClassOf(name), spec.class);
  }
});

test("the move pattern accepts a promotion piece and nothing else", () => {
  for (const good of ["e2e4", "a7a8q", "h2h1n", "e1g1"]) assert.equal(protocol.UCI_PATTERN.test(good), true, good);
  for (const bad of ["--", "e2e4k", "e2e9", "i2e4", "E2E4", "e2e4qq", "e2", ""]) assert.equal(protocol.UCI_PATTERN.test(bad), false, bad);
});
