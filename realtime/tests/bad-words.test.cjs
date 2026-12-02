"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const test = require("node:test");
const { DEFAULT_PATH, loadBadWords, cachedBadWords, containsBadWord } = require("../lib/bad-words.cjs");

test("the server reads the word list the application ships", () => {
  assert.ok(fs.existsSync(DEFAULT_PATH), DEFAULT_PATH);
  assert.ok(loadBadWords().length > 0);
});

test("a listed word in a room name is refused and a clean name passes", () => {
  const words = loadBadWords();

  assert.equal(containsBadWord("Ahmoq xona", words), true);
  assert.equal(containsBadWord("Matematika 5-sinf", words), false);
});

test("a short word only matches as a whole token", () => {
  assert.equal(containsBadWord("am", ["Am"]), true);
  assert.equal(containsBadWord("Amaliyot", ["Am"]), false);
});

test("an unreadable list refuses nothing", () => {
  assert.deepEqual(loadBadWords("/nonexistent/bad_words.json"), []);
});

test("the server filters names through the shared list and passes no path of its own", () => {
  const server = fs.readFileSync(path.resolve(__dirname, "../online-game-server.cjs"), "utf8");

  assert.match(server, /containsBadWordIn\(name, cachedBadWords\(\)\)/);
  assert.doesNotMatch(server, /loadBadWords|bad_words\.json|DEFAULT_PATH/);
  assert.deepEqual(cachedBadWords(), loadBadWords(DEFAULT_PATH));
  assert.ok(cachedBadWords().length > 0);
});
