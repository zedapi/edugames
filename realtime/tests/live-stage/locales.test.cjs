"use strict";

const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const test = require("node:test");

const FOLDER = path.join(__dirname, "../../live/stage/locales");
const load = () => import("../../live/stage/state.js");
const read = (locale) => JSON.parse(fs.readFileSync(path.join(FOLDER, `${locale}.json`), "utf8"));

const flatten = (value, prefix = "") =>
  Object.entries(value).flatMap(([key, entry]) =>
    typeof entry === "string" ? [[prefix + key, entry]] : flatten(entry, `${prefix}${key}.`),
  );
const placeholders = (text) => (text.match(/:[a-z]+/g) || []).sort();

test("there is one file for each supported locale and no other", async () => {
  const { LOCALES } = await load();
  assert.deepEqual(fs.readdirSync(FOLDER).sort(), LOCALES.map((locale) => `${locale}.json`).sort());
});

test("all locales have the same keys, no empty text and the same placeholders", async () => {
  const { LOCALES } = await load();
  const english = flatten(read("en"));
  for (const locale of LOCALES) {
    const entries = flatten(read(locale));
    assert.deepEqual(entries.map(([key]) => key), english.map(([key]) => key), locale);
    entries.forEach(([key, text], index) => {
      assert.equal(text, text.trim(), `${locale} ${key}`);
      assert.notEqual(text, "", `${locale} ${key}`);
      assert.deepEqual(placeholders(text), placeholders(english[index][1]), `${locale} ${key}`);
    });
  }
  assert.deepEqual(placeholders(read("en").nickname), [":animal", ":number"]);
});

test("all 24 animals have their own name in every locale", async () => {
  const { ANIMALS, LOCALES } = await load();
  assert.equal(ANIMALS.length, 24);
  for (const locale of LOCALES) {
    const { animals } = read(locale);
    assert.deepEqual(Object.keys(animals), [...ANIMALS], locale);
    assert.equal(new Set(Object.values(animals)).size, 24, locale);
  }
});

test("every operation and level has a name in every locale", async () => {
  const { LOCALES, OPERATIONS } = await load();
  for (const locale of LOCALES) {
    const words = read(locale);
    assert.deepEqual(Object.keys(words.operations), [...OPERATIONS], locale);
    assert.deepEqual(Object.keys(words.levels), ["1", "2", "3"], locale);
  }
});

test("the shared terms are the ones the site already uses", () => {
  const terms = {
    correct: ["To'g'ri", "online-game"],
    incorrect: ["Noto'g'ri", "true_false"],
    draw: ["Durang", "online-game"],
    winner: ["G'olib", "tug_of_war"],
    bot: ["Bot", "online-game"],
  };
  const words = read("uz");
  for (const [key, [term, file]] of Object.entries(terms)) {
    const site = fs.readFileSync(path.join(__dirname, `../../../lang/uz/${file}.php`), "utf8").replaceAll("\\'", "'");
    assert.ok([`'${term}'`, `"${term}"`].some((written) => site.includes(written)), term);
    assert.equal(words[key], term, key);
  }
});

test("uzbek uses the plain apostrophe only", () => {
  const text = fs.readFileSync(path.join(FOLDER, "uz.json"), "utf8");
  assert.doesNotMatch(text, /[\u2018\u2019\u02bb\u02bc`]/);
});
