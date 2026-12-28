"use strict";

const { KEYS, LEVELS, readLibrary } = require("./library.cjs");
const { createProgramme } = require("./programme.cjs");
const { farewellScene } = require("./scenes.cjs");

function wholeNumbers(names, values, title) {
  const chosen = names.map((name) => [name, values?.[name]]);
  if (!chosen.every(([, value]) => Number.isSafeInteger(value) && value >= 0)) throw new Error("the " + title + " are not whole numbers");
  return Object.fromEntries(chosen);
}

function loadShow(directory = __dirname) {
  const { characters, languages } = readLibrary(directory);

  function language(locale) {
    if (!languages.has(locale)) throw new Error("the show has no questions in " + locale);
    return languages.get(locale);
  }

  return {
    locales: () => Array.from(languages.keys()),
    version: (locale) => language(locale).version,
    programme({ seed, points, cursor, locale, left }) {
      const { questions, version } = language(locale);
      if (typeof seed !== "string" || seed === "") throw new Error("the show has no seed");
      if (!Number.isFinite(left)) throw new Error("the time left is not a number");
      return createProgramme({
        version,
        characters,
        questions,
        seed,
        points: wholeNumbers(KEYS, points, "points"),
        cursor: wholeNumbers(LEVELS, cursor, "places in the question file"),
        left,
      });
    },
    farewell: ({ points }) => farewellScene(wholeNumbers(KEYS, points, "points")),
  };
}

module.exports = { loadShow };
