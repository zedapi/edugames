"use strict";

const fs = require("fs");
const path = require("path");

const DEFAULT_PATH = path.resolve(__dirname, "../../resources/data/bad_words.json");

function normalizeForFilter(value) {
  const spaced = String(value == null ? "" : value)
    .toLowerCase()
    .replace(/[^\p{L}\p{N}]+/gu, " ")
    .replace(/\s+/g, " ")
    .trim();

  return {
    spaced,
    compact: spaced.replace(/ /g, ""),
    tokens: spaced ? spaced.split(" ") : [],
  };
}

function extractBadWords(payload) {
  if (!Array.isArray(payload)) return [];
  return payload
    .map((item) => (item && typeof item === "object" ? String(item.word || "") : String(item || "")))
    .map((word) => word.trim())
    .filter(Boolean);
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

function containsBadWord(name, words) {
  if (!Array.isArray(words) || words.length === 0) return false;

  const normalized = normalizeForFilter(name);
  if (!normalized.compact) return false;

  return words.some((word) => {
    const bad = normalizeForFilter(word);
    if (!bad.compact) return false;
    if (bad.compact.length <= 2) return normalized.tokens.includes(bad.compact);
    return normalized.compact.includes(bad.compact) || (bad.spaced !== "" && normalized.spaced.includes(bad.spaced));
  });
}

module.exports = { DEFAULT_PATH, loadBadWords, cachedBadWords, containsBadWord };
