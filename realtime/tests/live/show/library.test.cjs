"use strict";

const test = require("node:test");
const assert = require("node:assert/strict");
const { cpSync, mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } = require("node:fs");
const { tmpdir } = require("node:os");
const path = require("node:path");
const { loadShow } = require("../../../live/show/index.cjs");
const { NO_POINTS, seedOf } = require("./support/measure.cjs");

const REALTIME = path.join(__dirname, "../../..");
const SHOW = path.join(REALTIME, "live/show");

function inCopy(work) {
  const root = mkdtempSync(path.join(tmpdir(), "live-show-"));
  const directory = path.join(root, "live/show");
  try {
    cpSync(SHOW, directory, { recursive: true });
    cpSync(path.join(REALTIME, "lib/math-questions.cjs"), path.join(root, "lib/math-questions.cjs"));
    return work({
      directory,
      root,
      load() {
        Object.keys(require.cache)
          .filter((file) => file.startsWith(root))
          .forEach((file) => delete require.cache[file]);
        return require(path.join(directory, "index.cjs")).loadShow();
      },
      edit(file, change) {
        const target = path.join(root, file);
        writeFileSync(target, change(readFileSync(target, "utf8")));
      },
    });
  } finally {
    rmSync(root, { recursive: true, force: true });
  }
}

const versions = (show) => Object.fromEntries(show.locales().map((locale) => [locale, show.version(locale)]));
const withJson = (change) => (text) => {
  const data = JSON.parse(text);
  change(data);
  return JSON.stringify(data);
};

test("the show has five languages, each with its own version", () => {
  const show = loadShow(SHOW);
  assert.deepEqual(show.locales(), ["uz", "en", "ru", "de", "es"]);
  const all = Object.values(versions(show));
  assert.ok(all.every((version) => /^1-[0-9a-f]{12}$/.test(version)));
  assert.equal(new Set(all).size, 5);
  assert.deepEqual(versions(loadShow()), versions(show));
});

test("the version changes with every source file, the maths, the characters and Node", () => {
  const before = versions(loadShow());
  inCopy(({ load }) => assert.deepEqual(versions(load()), before));
  const sources = readdirSync(SHOW).filter((name) => name.endsWith(".cjs"));
  assert.ok(sources.length >= 10);
  for (const file of [...sources.map((name) => "live/show/" + name), "lib/math-questions.cjs", "live/show/characters.json"]) {
    inCopy(({ load, edit }) => {
      edit(file, (text) => text + "\n");
      const after = versions(load());
      Object.keys(before).forEach((locale) => assert.notEqual(after[locale], before[locale], file));
    });
  }
  const node = Object.getOwnPropertyDescriptor(process, "version");
  try {
    Object.defineProperty(process, "version", { ...node, value: "v0.0.0" });
    assert.notEqual(loadShow().version("uz"), before.uz);
  } finally {
    Object.defineProperty(process, "version", node);
  }
});

test("a question file changes the version of its own language only", () => {
  const before = versions(loadShow());
  inCopy(({ load, edit }) => {
    edit("live/show/questions/uz.json", (text) => text + "\n");
    const { uz, ...others } = versions(load());
    assert.notEqual(uz, before.uz);
    assert.deepEqual(others, Object.fromEntries(Object.entries(before).filter(([locale]) => locale !== "uz")));
  });
});

test("a language without a question file is not offered and refused", () => {
  inCopy(({ directory, load }) => {
    rmSync(path.join(directory, "questions/de.json"));
    const show = load();
    assert.deepEqual(show.locales(), ["uz", "en", "ru", "es"]);
    assert.throws(() => show.version("de"), /no questions in de/);
  });
  assert.throws(() => loadShow().version("struck"), /no questions/);
});

test("a damaged file stops the loading", () => {
  const questions = "live/show/questions/uz.json";
  const characters = "live/show/characters.json";
  [
    [questions, () => "{", /not JSON/],
    [questions, withJson((data) => (data.locale = "en")), /damaged/],
    [questions, withJson((data) => delete data.medium), /damaged/],
    [questions, withJson((data) => (data.easy[0].correct = 4)), /damaged/],
    [questions, withJson((data) => (data.easy[0].text = "x".repeat(81))), /damaged/],
    [questions, withJson((data) => (data.easy[0].options[1] = "x".repeat(25))), /damaged/],
    [questions, withJson((data) => (data.easy[0].options[1] = data.easy[0].options[0])), /damaged/],
    [questions, withJson((data) => data.easy[0].options.splice(1)), /damaged/],
    [questions, withJson((data) => (data.easy[0] = data.medium[0])), /twice/],
    [questions, withJson((data) => data.easy.splice(89)), /too few/],
    [questions, withJson((data) => data.easy.slice(89).forEach((question, index) => (question.text = "1 + " + index + "?"))), /too few/],
    [characters, () => "[]", /damaged/],
    [characters, withJson((data) => data.reverse()), /damaged/],
    [characters, withJson((data) => (data[0].pace = "fast")), /damaged/],
    [characters, withJson((data) => (data[2].seeded = true)), /damaged/],
  ].forEach(([file, change, reason]) =>
    inCopy(({ load, edit }) => {
      edit(file, change);
      assert.throws(load, reason, String(change));
    }),
  );
});

test("a programme is refused without its seed, points, place or time", () => {
  const show = loadShow();
  const input = { seed: seedOf(1), points: NO_POINTS, cursor: { easy: 0, medium: 0 }, locale: "uz", left: 900000 };
  assert.equal(show.programme(input).format, "knockout4");
  const { sage, ...seven } = NO_POINTS;
  assert.equal(sage, 0);
  [
    { seed: "" },
    { seed: undefined },
    { points: seven },
    { points: { ...NO_POINTS, sage: -1 } },
    { cursor: { easy: 1 } },
    { cursor: { easy: 0.5, medium: 0 } },
    { locale: "fr" },
    { left: NaN },
  ].forEach((change) => assert.throws(() => show.programme({ ...input, ...change }), Error, JSON.stringify(change)));
});
