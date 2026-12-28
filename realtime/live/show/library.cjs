"use strict";

const { createHash } = require("node:crypto");
const { existsSync, readFileSync, readdirSync } = require("node:fs");
const path = require("node:path");
const { sumOf } = require("./calculations.cjs");

const KEYS = ["sage", "counter", "steady", "watcher", "stubborn", "lucky", "swift", "hasty"];
const LOCALES = ["uz", "en", "ru", "de", "es"];
const LEVELS = ["easy", "medium"];
const SPECIALS = ["table", "ready", "easy", "behind", "form"];
const MIN_QUESTIONS = 90;
const MAX_TEXT = 80;
const MAX_OPTION = 24;
const RULES = "1";
const MATHS = path.join(__dirname, "../../lib/math-questions.cjs");

const isText = (value, most) => typeof value === "string" && value.trim() !== "" && Array.from(value).length <= most;
const isWithin = (value, low, high) => Number.isFinite(value) && value >= low && value <= high;

function readData(file) {
  const bytes = readFileSync(file);
  try {
    return { bytes, data: JSON.parse(bytes.toString("utf8")) };
  } catch {
    throw new Error(path.basename(file) + " is not JSON");
  }
}

function isCharacter(character, key) {
  const { rating, special, pace, spread, seeded } = character || {};
  return (
    character?.key === key &&
    isWithin(rating, -1000, 1000) &&
    (special === null || (SPECIALS.includes(special?.when) && isWithin(special.bonus, 0, 1000))) &&
    isWithin(pace, 0.1, 10) &&
    isWithin(spread, 0, 2) &&
    typeof seeded === "boolean"
  );
}

function isQuestion(question) {
  const { id, text, options, correct } = question || {};
  return (
    /^[0-9a-f]{12}$/.test(id) &&
    isText(text, MAX_TEXT) &&
    Array.isArray(options) &&
    [3, 4].includes(options.length) &&
    options.every((option) => isText(option, MAX_OPTION)) &&
    new Set(options).size === options.length &&
    Number.isInteger(correct) &&
    correct in options
  );
}

function readCharacters(directory) {
  const { bytes, data } = readData(path.join(directory, "characters.json"));
  const sound = Array.isArray(data) && data.length === KEYS.length && data.every((item, index) => isCharacter(item, KEYS[index]));
  if (!sound || data.filter(({ seeded }) => seeded).length !== 2) throw new Error("characters.json is damaged");
  return { bytes, data };
}

function readQuestions(directory, locale) {
  const name = "questions/" + locale + ".json";
  const { bytes, data } = readData(path.join(directory, name));
  const lists = LEVELS.map((level) => data?.[level]);
  if (data?.locale !== locale || !lists.every((list) => Array.isArray(list) && list.every(isQuestion))) {
    throw new Error(name + " is damaged");
  }
  const lasting = lists.map((list) => list.filter(({ text }) => sumOf(text) === null).length);
  if (!lasting.every((amount) => amount >= MIN_QUESTIONS)) throw new Error(name + " has too few questions");
  const ids = lists.flat().map(({ id }) => id);
  if (new Set(ids).size !== ids.length) throw new Error(name + " has a question twice");
  return { bytes, data };
}

function versionOf(parts) {
  const hash = createHash("sha256");
  parts.forEach((part) => hash.update(createHash("sha256").update(part).digest()));
  return RULES + "-" + hash.digest("hex").slice(0, 12);
}

function readLibrary(directory) {
  const sources = readdirSync(__dirname)
    .filter((name) => name.endsWith(".cjs"))
    .sort()
    .flatMap((name) => [name, readFileSync(path.join(__dirname, name))]);
  const rules = [process.version, ...sources, readFileSync(MATHS)];
  const characters = readCharacters(directory);
  const languages = new Map(
    LOCALES.filter((locale) => existsSync(path.join(directory, "questions", locale + ".json"))).map((locale) => {
      const { bytes, data } = readQuestions(directory, locale);
      const questions = { easy: data.easy, medium: data.medium };
      return [locale, { questions, version: versionOf([...rules, characters.bytes, bytes]) }];
    }),
  );
  return { characters: characters.data, languages };
}

module.exports = { KEYS, LEVELS, readLibrary };
