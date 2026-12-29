"use strict";

const fs = require("fs");
const path = require("path");

const DEFAULT_PATH = path.resolve(__dirname, "../../resources/data/bad_words.json");

const INVISIBLE = /[\p{C}\u2800\u3164\uFFA0\u115F\u1160\u034F\u17B4\u17B5]+/gu;
const VARIATION = /[\uFE00-\uFE0F\u180B-\u180F\u{E0100}-\u{E01EF}]+/gu;

function cleanName(value) {
  return String(value == null ? "" : value)
    .replace(/[\t\n\v\f\r]+/g, " ")
    .split("\u00B4")
    .map((part) => part.normalize("NFKC"))
    .join("\u00B4")
    .replace(INVISIBLE, "");
}

function normalizeForFilter(value) {
  const spaced = cleanName(value)
    .replace(VARIATION, "")
    .toLowerCase()
    .replace(/[^\p{L}\p{N}]+/gu, " ")
    .replace(/\s+/g, " ")
    .trim();

  return { spaced, compact: spaced.replace(/ /g, "") };
}

function extractBadWords(payload) {
  if (!Array.isArray(payload)) return [];
  return payload
    .map((item) => {
      const entry = item && typeof item === "object" ? item : { word: item };
      return { word: String(entry.word || "").trim(), inside: entry.inside === true };
    })
    .filter((entry) => entry.word !== "");
}

function loadBadWords(file = DEFAULT_PATH) {
  try {
    return extractBadWords(JSON.parse(fs.readFileSync(file, "utf8")));
  } catch (_) {
    return [];
  }
}

let cache = null;

function cachedBadWords() {
  if (cache === null) {
    cache = loadBadWords();
    if (cache.length === 0) {
      console.warn("[online-game] bad word list is empty or unreadable: " + DEFAULT_PATH);
    }
  }
  return cache;
}

function containsBadWord(name, entries) {
  if (!Array.isArray(entries) || entries.length === 0) return false;

  const normalized = normalizeForFilter(name);
  if (!normalized.compact) return false;

  return entries.some((entry) => {
    const listed = entry && typeof entry === "object" ? entry : { word: entry };
    const bad = normalizeForFilter(listed.word);
    if (!bad.compact) return false;
    if (listed.inside === true) return normalized.compact.includes(bad.compact);
    return (" " + normalized.spaced + " ").includes(" " + bad.spaced + " ");
  });
}

module.exports = { DEFAULT_PATH, loadBadWords, cachedBadWords, cleanName, containsBadWord };
