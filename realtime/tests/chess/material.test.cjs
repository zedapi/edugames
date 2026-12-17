"use strict";

const assert = require("node:assert/strict");
const test = require("node:test");
const { Chess } = require("chess.js");
const { canMate } = require("../../lib/chess/material.cjs");

function mates(fen, color) {
  return canMate(new Chess(fen).board(), color);
}

test("a pawn, a rook or a queen can mate", () => {
  assert.equal(mates("4k3/8/8/8/8/8/4P3/4K3 w - - 0 1", "white"), true);
  assert.equal(mates("4k3/8/8/8/8/8/8/R3K3 w - - 0 1", "white"), true);
  assert.equal(mates("4k3/8/8/8/8/8/8/Q3K3 w - - 0 1", "white"), true);
});

test("a lone king cannot mate", () => {
  assert.equal(mates("4k3/8/8/8/8/8/8/R3K3 w - - 0 1", "black"), false);
  assert.equal(mates("4k3/pppppppp/8/8/8/8/8/4K3 w - - 0 1", "white"), false);
});

test("a single knight mates only against a defender with material", () => {
  assert.equal(mates("4k3/8/8/8/8/8/8/N3K3 w - - 0 1", "white"), false);
  assert.equal(mates("4kn2/8/8/8/8/8/8/N3K3 w - - 0 1", "white"), true);
  assert.equal(mates("4kb2/8/8/8/8/8/8/N3K3 w - - 0 1", "white"), true);
  assert.equal(mates("4kr2/8/8/8/8/8/8/N3K3 w - - 0 1", "white"), true);
  assert.equal(mates("4k3/5p2/8/8/8/8/8/N3K3 w - - 0 1", "white"), true);
  assert.equal(mates("3qk3/8/8/8/8/8/8/N3K3 w - - 0 1", "white"), false);
});

test("bishops on one colour mate only against a pawn, a knight or the other colour", () => {
  assert.equal(mates("4k3/8/8/8/8/8/8/2B1K3 w - - 0 1", "white"), false);
  assert.equal(mates("4kb2/8/8/8/8/8/8/2B1K3 w - - 0 1", "white"), false);
  assert.equal(mates("2b1k3/8/8/8/8/8/8/2B1K3 w - - 0 1", "white"), true);
  assert.equal(mates("4kn2/8/8/8/8/8/8/2B1K3 w - - 0 1", "white"), true);
  assert.equal(mates("4k3/5p2/8/8/8/8/8/2B1K3 w - - 0 1", "white"), true);
  assert.equal(mates("3qk3/8/8/8/8/8/8/2B1K3 w - - 0 1", "white"), false);
  assert.equal(mates("r3k3/8/8/8/8/8/8/2B1K3 w - - 0 1", "white"), false);
});

test("bishops on both colours, two knights and a knight with a bishop can mate", () => {
  assert.equal(mates("4k3/8/8/8/8/8/8/2BBK3 w - - 0 1", "white"), true);
  assert.equal(mates("4k3/8/8/8/8/8/8/1NN1K3 w - - 0 1", "white"), true);
  assert.equal(mates("4k3/8/8/8/8/8/8/1NB1K3 w - - 0 1", "white"), true);
});

test("two bishops on the same colour cannot mate a bare king", () => {
  assert.equal(mates("4k3/8/8/8/8/8/8/B1B1K3 w - - 0 1", "white"), false);
});
